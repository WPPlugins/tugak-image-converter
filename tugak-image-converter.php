<?php
/**
 * Plugin Name: Tugak Image Converter
 * Description: Safe bulk JPG/PNG to WebP converter with database link replacement, backup of originals and rollback.
 * Version: 2.8.2
 * Author: Amarantine
 * Author URI: https://amarantine.dev
 * Requires at least: 6.4
 * Requires PHP: 8.1
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tugak-image-converter
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bulk maintenance of media links runs one bounded step per request on custom queries; results must be current, so caching does not apply.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.rename_rename, WordPress.WP.AlternativeFunctions.unlink_unlink -- large backup and ZIP files are written and moved in small resumable steps inside the plugin's own folder in uploads; WP_Filesystem cannot stream, append or move atomically.

/**
 * Zásady:
 *  1. Nič sa nemaže, kým nie je všetko overené (konverzia -> výmena URL -> overovací prechod -> až potom presun/zmazanie).
 *  2. Stav je na serveri (option tugaimco_job + meta _tugaimco_bk2/_tugaimco_state), nie v prehliadači. Všetko je opakovateľné.
 *  3. Dávky s časovým rozpočtom, zrieďovanie záťaže, zámky, kontrola miesta a pamäte.
 *  4. Každý súbor na presun/zmazanie musí prejsť safe_file().
 */
// Jednorazové premenovanie dát zo starého prefixu (pozri includes/migrate.php); beží aj na verejnej časti, aby sa nestratili presmerovania.
// Ak je už načítaná iná kópia pluginu (iný priečinok), nič sa z tejto nenačíta: inak by PHP spadlo na re-deklarácii.
$tugaimco_other_copy = function_exists( 'tugaimco_migrate_data' ) || class_exists( 'TUGAIMCO_Converter', false );
if ( ! $tugaimco_other_copy ) {
    require_once __DIR__ . '/includes/migrate.php';
    if ( '2' !== get_option( 'tugaimco_migrated' ) ) {
        tugaimco_migrate_data();
    }
    // An image can be deleted outside the admin too (REST, cron, WP-CLI), so this one hook is always registered.
    // The code is loaded only when the deleted image was converted by this plugin.
    add_action( 'delete_attachment', function ( $id ) {
        if ( metadata_exists( 'post', (int) $id, '_tugaimco_bk2' ) ) {
            require_once __DIR__ . '/includes/cleanup.php';
            tugaimco_delete_originals( (int) $id );
        }
    } );
}
// Verejná časť webu plugin nepotrebuje: mimo administrácie (a admin-ajax) sa nič nenačíta ani neparsuje.
if ( ! is_admin() ) {
    // Verejná časť webu plugin nepotrebuje. Jediná výnimka: plugin odstránil staré súbory z uploads – vtedy sa načíta malý
    // obslužný kód, ktorý ich staré adresy presmeruje (301) na WebP (zachová SEO a odkazy zvonku).
    if ( ! $tugaimco_other_copy && '1' === get_option( 'tugaimco_redirects' ) ) {
        require_once __DIR__ . '/includes/redirects.php';
    }
    return;
}

if ( $tugaimco_other_copy ) {
    // Iná kópia pluginu (napr. stará 1.0.0 v inom priečinku) je už načítaná – nespadnúť, len upozorniť.
    add_action( 'admin_notices', function () {
        echo '<div class="notice notice-error"><p><strong>Tugak Image Converter:</strong> ' . esc_html( __( 'Another copy of the plugin is already loaded (an old version?). Deactivate and delete it, then activate this one.', 'tugak-image-converter' ) ) . '</p></div>';
    } );
} else {

require_once __DIR__ . '/includes/i18n.php';
require_once __DIR__ . '/includes/cleanup.php';
require_once __DIR__ . '/includes/class-tgi-zip.php';
require_once __DIR__ . '/includes/class-tgi-backup.php';
require_once __DIR__ . '/includes/trait-tgi-dups.php';
require_once __DIR__ . '/includes/Suite/suite.php';

/** Exception messages are passed through esc_html() when thrown (they are only ever returned as JSON text); this restores the plain text. */
function tugaimco_exc_msg( $e ) {
    return wp_specialchars_decode( (string) $e->getMessage(), ENT_QUOTES );
}

class TUGAIMCO_Converter {
    use TUGAIMCO_Dups_Trait;


    const VER = '2.8.2';
    const META       = '_tugaimco_bk2';      // detailný záznam o prílohe (pole)
    const REDIR_META = '_tugaimco_redirects'; // staré -> nové relatívne cesty (zostáva aj po zmazaní záloh)
    const OPT_REDIR  = 'tugaimco_redirects';  // '1' = existujú presmerovania (verejná časť načíta obslužný kód)
    const STATE      = '_tugaimco_state';    // converting | converted | kept (originály ostali na mieste) | cleaned (originály v zálohe) | restored
    const OPT_JOB    = 'tugaimco_job';
    const OPT_MAP    = 'tugaimco_urlmap';
    const OPT_BDIR   = 'tugaimco_backup_dir';
    /** Folder inside uploads (named with the plugin slug) that holds all non-media data written by the plugin. */
    const DATA_DIR   = 'tugak-image-converter';
    /** Backup folder name: new location, or the pre-2.6.2 one that is still honoured until it is moved. */
    const BDIR_RE    = '~^(?:tugak-image-converter/backups|tgi-backups)-[a-z0-9]{8,64}$~';
    const LOCK_STEP  = 'tugaimco_lock_step';
    const LOCK_START = 'tugaimco_lock_start';
    const BUDGET     = 3.0;             // sekundy práce na jeden krok
    const BATCH_ROWS = 40;

    private $base_real = null;
    private $rx        = null;
    private $hosts     = [];
    private $map       = [];
    private $needle    = 'uploads';
    private $like      = '%uploads%';
    private $odd       = []; // files of $map with a space, a bracket and so on in the name
    private $found     = []; // files the last has_residual() found links to; null = the text could not be checked

    public function __construct() {
        add_action( 'init', [ $this, 'register_suite' ], 20 );
        add_filter( 'tugak_overview_cards', [ $this, 'register_suite_card' ], 20 );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_scripts' ] );
        add_action( 'admin_init', [ $this, 'sync_redirect_flag' ] );
        add_action( 'admin_notices', [ $this, 'duplicate_notice' ] );
        add_filter( 'upgrader_source_selection', [ $this, 'fix_package_folder' ], 10, 4 );
        add_filter( 'plugin_row_meta', [ $this, 'plugin_row_meta' ], 10, 2 );
        foreach ( [ 'preflight', 'analyze', 'start', 'step', 'cancel', 'save_settings', 'dup_report' ] as $a ) {
            add_action( 'wp_ajax_tugaimco_' . $a, [ $this, 'ajax_' . $a ] );
        }
    }

    /* ------------------------------------------------------------------ */
    /* Admin UI                                                            */
    /* ------------------------------------------------------------------ */

    /** Menu, overview of the family and its card: the shared Suite (includes/Suite, never edited here). */
    public function register_suite() {
        tugak_suite_register( [
            'slug'             => 'tugak-image-converter',
            'name'             => 'Tugak Image Converter',
            'render'           => [ $this, 'render_admin_page' ],
            'card_description' => $this->card_description(),
        ] );
    }

    /** The card on the family overview: the shared catalogue has only a general description. */
    public function register_suite_card( $cards ) {
        $cards   = is_array( $cards ) ? $cards : [];
        $cards[] = [
            'name'        => 'Tugak Image Converter',
            'description' => $this->card_description(),
            'url'         => admin_url( 'admin.php?page=tugak-image-converter' ),
        ];
        return $cards;
    }

    private function card_description() {
        return __( 'Safe bulk JPG/PNG to WebP converter with database link replacement, backup of originals and rollback.', 'tugak-image-converter' );
    }

    /** The shared top item opens this plugin's screen only while no other Tugak plugin is active. */
    private function is_own_screen( $hook ) {
        if ( 'toplevel_page_tugak' !== $hook ) {
            return false !== strpos( (string) $hook, 'tugak-image-converter' );
        }
        $items = array_filter( (array) ( $GLOBALS['submenu']['tugak'] ?? [] ), function ( $i ) {
            return isset( $i[2] ) && 'tugak' !== $i[2];
        } );
        return count( $items ) < 2;
    }

    public function enqueue_scripts( $hook ) {
        if ( ! $this->is_own_screen( $hook ) ) {
            return;
        }
        $st = tugaimco_settings();
        // verzia = číslo verzie + čas zmeny súboru: po každej aktualizácii prehliadač/cache nikdy nepoužije starý JS/CSS
        $vcss = self::VER . '.' . (int) @filemtime( __DIR__ . '/admin-style.css' );
        $vjs  = self::VER . '.' . (int) @filemtime( __DIR__ . '/admin-script.js' );
        wp_enqueue_style( 'tugaimco-admin-css', plugin_dir_url( __FILE__ ) . 'admin-style.css', [], $vcss );
        wp_enqueue_script( 'tugaimco-admin-js', plugin_dir_url( __FILE__ ) . 'admin-script.js', [ 'jquery' ], $vjs, true );
        wp_localize_script( 'tugaimco-admin-js', 'tugaimcoData', [
            'ajax_url' => admin_url( 'admin-ajax.php' ),
            'nonce'    => wp_create_nonce( 'tugaimco_nonce' ),
            'lang'     => $st['lang'],
            'theme'    => $st['theme'],
            'i18n'     => tugaimco_ui_strings(),
        ] );
    }

    /**
     * Iné nainštalované kópie tohto pluginu (iný priečinok, napr. stará verzia alebo rozbalený zip z GitHubu).
     * Vracia zoznam ich priečinkov. Číta sa len na obrazovke Pluginy a na stránke pluginu.
     */
    public function other_copies() {
        if ( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $me  = plugin_basename( __FILE__ );
        $out = [];
        foreach ( get_plugins() as $base => $data ) {
            if ( $base !== $me && isset( $data['Name'] ) && 'Tugak Image Converter' === $data['Name'] ) {
                $out[] = dirname( $base ) === '.' ? $base : dirname( $base );
            }
        }
        return $out;
    }

    /** HTML upozornenia na druhú kópiu (prázdne, ak žiadna nie je). */
    public function duplicate_box() {
        $copies = $this->other_copies();
        if ( ! $copies ) {
            return '';
        }
        return '<div class="notice notice-warning inline"><p><strong>Tugak Image Converter:</strong> ' . esc_html( sprintf( $this->s( 'dup_notice' ), implode( ', ', $copies ) ) ) . '</p></div>';
    }

    public function duplicate_notice() {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( $screen && in_array( $screen->id, [ 'plugins', 'plugins-network', 'update-core' ], true ) && current_user_can( 'activate_plugins' ) ) {
            echo $this->duplicate_box(); // phpcs:ignore WordPress.Security.EscapeOutput -- už escapované v duplicate_box()
        }
    }

    /**
     * Pri inštalácii/aktualizácii z ZIPu premenuje rozbalený priečinok balíka na priečinok, v ktorom plugin práve beží.
     * Vďaka tomu WordPress vždy NAHRADÍ staršiu verziu, namiesto aby vedľa nej vznikla druhá kópia.
     */
    public function fix_package_folder( $source, $remote_source = '', $upgrader = null, $hook_extra = [] ) {
        if ( ! is_string( $source ) || ( is_array( $hook_extra ) && isset( $hook_extra['type'] ) && 'plugin' !== $hook_extra['type'] ) ) {
            return $source;
        }
        $src_dir = untrailingslashit( $source );
        $main    = $src_dir . '/tugak-image-converter.php';
        if ( ! is_file( $main ) ) {
            return $source;
        }
        $head = get_file_data( $main, [ 'Name' => 'Plugin Name' ] );
        if ( 'Tugak Image Converter' !== $head['Name'] ) {
            return $source;
        }
        $want = basename( __DIR__ );
        if ( basename( $src_dir ) === $want ) {
            return $source;
        }
        $parent = $remote_source ? untrailingslashit( $remote_source ) : dirname( $src_dir );
        $dest   = $parent . '/' . $want;
        global $wp_filesystem;
        if ( ! $wp_filesystem || $wp_filesystem->exists( $dest ) || ! $wp_filesystem->move( $src_dir, $dest ) ) {
            return $source;
        }
        return trailingslashit( $dest );
    }

    /** Podpora vývoja: odkaz na Ko-fi vo vlastnom tlačidle (žiadny obrázok ani skript tretích strán, plugin nič nenačítava). */
    public function kofi_html() {
        $url = 'https://ko-fi.com/E5E82AYNUK';
        ob_start();
        ?>
        <div class="tgi-card tgi-kofi">
            <h2><?php echo esc_html( $this->s( 'kofi_title' ) ); ?></h2>
            <p><?php echo esc_html( $this->s( 'kofi_text' ) ); ?></p>
            <a class="tgi-kofi-btn" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $this->s( 'kofi_btn' ) ); ?></a>
            <p class="tgi-muted"><?php echo esc_html( $this->s( 'kofi_note' ) ); ?></p>
        </div>
        <?php
        return ob_get_clean();
    }

    /** Odkaz na hlásenie chýb: mailto s predvyplnenými verziami (nič sa neodosiela, otvorí sa e-mailový program). */
    public function bug_mailto() {
        global $wp_version;
        $subject = $this->s( 'bug_subject' ) . ' – Tugak Image Converter ' . self::VER;
        $body    = $this->s( 'bug_body_intro' ) . "\n\n\n" . $this->s( 'bug_body_env' ) . "\n"
            . 'Tugak Image Converter: ' . self::VER . "\n"
            . 'WordPress: ' . ( isset( $wp_version ) ? $wp_version : get_bloginfo( 'version' ) ) . "\n"
            . 'PHP: ' . PHP_VERSION . "\n";
        return 'mailto:bichos@amarantine.dev?subject=' . rawurlencode( $subject ) . '&body=' . rawurlencode( $body );
    }

    /** Odkaz na podporu v riadku pluginu na stránke Pluginy. */
    public function plugin_row_meta( $links, $file ) {
        if ( plugin_basename( __FILE__ ) === $file ) {
            $links[] = '<a href="' . esc_url( 'https://ko-fi.com/E5E82AYNUK' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $this->s( 'kofi_link' ) ) . '</a>';
        }
        return $links;
    }

    private function s( $key ) {
        $all = tugaimco_ui_strings();
        return isset( $all[ $key ] ) ? $all[ $key ] : $key;
    }

    private function e( $key ) {
        echo esc_html( $this->s( $key ) );
    }

    public function render_admin_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $st    = tugaimco_settings();
        $upl   = wp_upload_dir( null, false );
        $bname = get_option( self::OPT_BDIR );
        $bpath = $upl['basedir'] . '/' . ( $bname ? $bname : self::DATA_DIR . '/backups-…' );
        ?>
<div class="wrap tgi-wrap">
<hr class="wp-header-end">
<?php echo $this->duplicate_box(); // phpcs:ignore WordPress.Security.EscapeOutput -- už escapované ?>
<div class="tgi-app" id="tugaimco_app" data-theme="<?php echo esc_attr( $st['theme'] ); ?>">

    <header class="tgi-hero">
<pre class="tgi-ascii" aria-label="Tugak Image Converter"> _______ _     _  ______ _______ _     _      _____ _______ _______  ______ _______
    |    |     | |  ____ |_____| |____/         |   |  |  | |_____| |  ____ |______
    |    |_____| |_____| |     | |    \_      __|__ |  |  | |     | |_____| |______

 _______  _____  __   _ _    _ _______  ______ _______ _______  ______
 |       |     | | \  |  \  /  |______ |_____/    |    |______ |_____/
 |_____  |_____| |  \_|   \/   |______ |    \_    |    |______ |    \_</pre>
        <p class="tgi-tagline"><?php $this->e( 'tagline' ); ?></p>
        <span class="tgi-ver">v<?php echo esc_html( self::VER ); ?></span>
    </header>

    <nav class="tgi-tabs" role="tablist">
        <button type="button" class="tgi-tab is-active" data-tab="convert"><?php $this->e( 'tab_convert' ); ?></button>
        <button type="button" class="tgi-tab tgi-tab-dups" data-tab="dups"><?php $this->e( 'tab_dups' ); ?></button>
        <button type="button" class="tgi-tab" data-tab="backup"><?php $this->e( 'tab_backup' ); ?></button>
        <button type="button" class="tgi-tab" data-tab="settings"><?php $this->e( 'tab_settings' ); ?></button>
        <div class="tgi-tabs-right">
            <button type="button" class="tgi-tab tgi-tab-about" data-tab="about"><?php $this->e( 'tab_about' ); ?></button>
        </div>
    </nav>

    <!-- ============ CONVERSION ============ -->
    <section class="tgi-panel is-active" data-panel="convert">
        <div class="tgi-alert warn"><?php $this->e( 'warn_backup' ); ?></div>
        <div id="tugaimco_status_box" class="tgi-status"><em><?php $this->e( 'loading' ); ?></em></div>

        <div class="tgi-card">
            <h2><?php $this->e( 'card_settings' ); ?></h2>
            <div class="tgi-grid">
                <div class="tgi-field">
                    <label for="tugaimco_max_width"><?php $this->e( 'f_width' ); ?></label>
                    <input type="number" id="tugaimco_max_width" value="1920" min="0" max="10000" step="10">
                    <small><?php $this->e( 'f_width_d' ); ?></small>
                </div>
                <div class="tgi-field">
                    <label for="tugaimco_max_height"><?php $this->e( 'f_height' ); ?></label>
                    <input type="number" id="tugaimco_max_height" value="0" min="0" max="10000" step="10">
                    <small><?php $this->e( 'f_height_d' ); ?></small>
                </div>
                <div class="tgi-field">
                    <label for="tugaimco_quality"><?php $this->e( 'f_quality' ); ?></label>
                    <input type="number" id="tugaimco_quality" value="82" min="10" max="100">
                </div>
            </div>
            <div class="tgi-field tgi-wide">
                <label><?php $this->e( 'f_scope' ); ?></label>
                <label class="tgi-check"><input type="checkbox" id="tugaimco_only_attached"> <span><?php $this->e( 'f_scope_l' ); ?></span></label>
                <small><?php $this->e( 'f_scope_d' ); ?></small>
            </div>
            <div class="tgi-field tgi-wide">
                <label><?php $this->e( 'f_force' ); ?></label>
                <label class="tgi-check"><input type="checkbox" id="tugaimco_force_webp"> <span><?php $this->e( 'f_force_l' ); ?></span></label>
                <small><?php $this->e( 'f_force_d' ); ?></small>
            </div>
            <div class="tgi-field tgi-wide">
                <label><?php $this->e( 'f_orig' ); ?></label>
                <div class="tgi-radios">
                    <label class="tgi-radio"><input type="radio" name="tugaimco_cleanup_mode" value="keep" checked> <span><?php $this->e( 'm_keep' ); ?></span></label>
                    <label class="tgi-radio"><input type="radio" name="tugaimco_cleanup_mode" value="backup"> <span><?php $this->e( 'm_backup' ); ?></span></label>
                    <label class="tgi-radio danger"><input type="radio" name="tugaimco_cleanup_mode" value="delete"> <span><?php $this->e( 'm_delete' ); ?></span></label>
                </div>
            </div>
        </div>

        <div class="tgi-card tgi-info">
            <h2><?php $this->e( 'where_backup' ); ?></h2>
            <p><?php $this->e( 'where_backup_d' ); ?></p>
            <?php if ( ! $bname ) : ?><p class="tgi-muted"><?php $this->e( 'where_none' ); ?></p><?php endif; ?>
            <code class="tgi-path" id="tugaimco_backup_path"><?php echo esc_html( $bpath ); ?></code>
        </div>

        <div class="tgi-actions">
            <button id="tugaimco_start_btn" class="tgi-btn primary"><?php $this->e( 'btn_start' ); ?></button>
            <button id="tugaimco_analyze_btn" class="tgi-btn"><?php $this->e( 'btn_analyze' ); ?></button>
            <button id="tugaimco_resume_btn" class="tgi-btn primary" style="display:none"><?php $this->e( 'btn_resume' ); ?></button>
            <button id="tugaimco_cancel_btn" class="tgi-btn" style="display:none"><?php $this->e( 'btn_cancel' ); ?></button>
            <button id="tugaimco_cancel_job_btn" class="tgi-btn" style="display:none"><?php $this->e( 'btn_cancel_job' ); ?></button>
            <button id="tugaimco_finalize_btn" class="tgi-btn primary" style="display:none"><?php $this->e( 'btn_finalize' ); ?></button>
            <button id="tugaimco_rollback_btn" class="tgi-btn" style="display:none"><?php $this->e( 'btn_rollback' ); ?></button>
            <button id="tugaimco_purge_btn" class="tgi-btn danger" style="display:none"><?php $this->e( 'btn_purge' ); ?></button>
        </div>

        <div id="tugaimco_progress_wrap" class="tgi-card" style="display:none">
            <h2><?php $this->e( 'card_progress' ); ?></h2>
            <div class="tgi-bar"><div id="tugaimco_progress_bar"></div></div>
            <p id="tugaimco_status_text" class="tgi-statustext"></p>
            <div id="tugaimco_log" class="tgi-log"></div>
            <p><button type="button" id="tugaimco_savelog" class="tgi-btn small"><?php $this->e( 'log_save' ); ?></button></p>
        </div>
    </section>

    <!-- ============ DUPLICATES ============ -->
    <section class="tgi-panel" data-panel="dups">
        <div class="tgi-card">
            <h2><?php $this->e( 'dup_title' ); ?></h2>
            <p><?php $this->e( 'dup_desc' ); ?></p>
            <div class="tgi-alert warn"><?php $this->e( 'dup_warn' ); ?></div>
            <div class="tgi-actions">
                <button id="tugaimco_dup_scan_btn" class="tgi-btn primary"><?php $this->e( 'dup_btn_scan' ); ?></button>
                <button id="tugaimco_dup_merge_btn" class="tgi-btn primary" disabled><?php $this->e( 'dup_btn_merge' ); ?></button>
                <button id="tugaimco_dup_resume" class="tgi-btn primary" style="display:none"><?php $this->e( 'btn_resume' ); ?></button>
                <button id="tugaimco_dup_stop" class="tgi-btn" style="display:none"><?php $this->e( 'btn_cancel' ); ?></button>
                <button id="tugaimco_dup_cancel_job" class="tgi-btn" style="display:none"><?php $this->e( 'btn_cancel_job' ); ?></button>
                <button id="tugaimco_dup_undo_btn" class="tgi-btn" style="display:none"><?php $this->e( 'dup_btn_undo' ); ?></button>
                <button id="tugaimco_dup_purge_btn" class="tgi-btn danger" style="display:none"><?php $this->e( 'dup_btn_purge' ); ?></button>
            </div>
        </div>
        <div id="tugaimco_dup_progress" class="tgi-card" style="display:none">
            <h2><?php $this->e( 'card_progress' ); ?></h2>
            <div class="tgi-bar"><div id="tugaimco_dup_bar"></div></div>
            <p id="tugaimco_dup_status" class="tgi-statustext"></p>
            <div id="tugaimco_dup_log" class="tgi-log small"></div>
            <p><button type="button" id="tugaimco_dup_savelog" class="tgi-btn small"><?php $this->e( 'log_save' ); ?></button></p>
        </div>
        <div class="tgi-card">
            <h2><?php $this->e( 'dup_list' ); ?></h2>
            <p id="tugaimco_dup_info" class="tgi-muted"></p>
            <div id="tugaimco_dup_list"><em><?php $this->e( 'dup_empty' ); ?></em></div>
        </div>
    </section>

    <!-- ============ BACKUPS ============ -->
    <section class="tgi-panel" data-panel="backup">
        <div class="tgi-card">
            <h2><?php $this->e( 'bk_title' ); ?></h2>
            <p><?php $this->e( 'bk_desc' ); ?></p>
            <div class="tgi-alert warn"><?php $this->e( 'bk_warn' ); ?></div>
            <h3><?php $this->e( 'bk_where' ); ?></h3>
            <p class="tgi-muted"><?php $this->e( 'bk_where_d' ); ?></p>
            <code class="tgi-path" id="tugaimco_bk_dir">…</code>
            <p><button type="button" id="tugaimco_bk_rename" class="tgi-btn small"><?php $this->e( 'bk_name_change' ); ?></button> <span id="tugaimco_bk_name_msg" class="tgi-muted"></span></p>
            <div class="tgi-actions">
                <button id="tugaimco_bk_btn" class="tgi-btn primary"><?php $this->e( 'bk_btn' ); ?></button>
                <button id="tugaimco_bk_db_btn" class="tgi-btn"><?php $this->e( 'bk_db_btn' ); ?></button>
                <button id="tugaimco_bk_resume" class="tgi-btn primary" style="display:none"><?php $this->e( 'btn_resume' ); ?></button>
                <button id="tugaimco_bk_cancel" class="tgi-btn" style="display:none"><?php $this->e( 'bk_cancel' ); ?></button>
            </div>
            <div id="tugaimco_bk_progress" style="display:none">
                <div class="tgi-bar"><div id="tugaimco_bk_bar"></div></div>
                <p id="tugaimco_bk_text" class="tgi-statustext"></p>
                <div id="tugaimco_bk_log" class="tgi-log small"></div>
                <p><button type="button" id="tugaimco_bk_savelog" class="tgi-btn small"><?php $this->e( 'log_save' ); ?></button></p>
            </div>
        </div>
        <div class="tgi-card">
            <h2><?php $this->e( 'bk_list' ); ?></h2>
            <div id="tugaimco_bk_list"><em><?php $this->e( 'loading' ); ?></em></div>
        </div>
    </section>

    <!-- ============ SETTINGS ============ -->
    <section class="tgi-panel" data-panel="settings">
        <div class="tgi-card">
            <h2><?php $this->e( 's_title' ); ?></h2>
            <div class="tgi-grid">
                <div class="tgi-field">
                    <label for="tugaimco_set_lang"><?php $this->e( 's_lang' ); ?></label>
                    <select id="tugaimco_set_lang">
                        <option value="auto" <?php selected( $st['lang'], 'auto' ); ?>><?php $this->e( 'lang_auto' ); ?></option>
                        <?php foreach ( tugaimco_languages() as $code => $label ) : ?>
                            <option value="<?php echo esc_attr( $code ); ?>" <?php selected( $st['lang'], $code ); ?>><?php echo esc_html( $label ); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="tgi-field">
                    <label for="tugaimco_set_theme"><?php $this->e( 's_theme' ); ?></label>
                    <select id="tugaimco_set_theme">
                        <option value="light" <?php selected( $st['theme'], 'light' ); ?>><?php $this->e( 's_theme_light' ); ?></option>
                        <option value="rose" <?php selected( $st['theme'], 'rose' ); ?>><?php $this->e( 's_theme_rose' ); ?></option>
                        <option value="dark" <?php selected( $st['theme'], 'dark' ); ?>><?php $this->e( 's_theme_dark' ); ?></option>
                        <option value="auto" <?php selected( $st['theme'], 'auto' ); ?>><?php $this->e( 's_theme_auto' ); ?></option>
                    </select>
                </div>
                <div class="tgi-field">
                    <label for="tugaimco_set_int"><?php $this->e( 's_int' ); ?></label>
                    <select id="tugaimco_set_int">
                        <option value="gentle" <?php selected( $st['intensity'], 'gentle' ); ?>><?php $this->e( 's_int_gentle' ); ?></option>
                        <option value="standard" <?php selected( $st['intensity'], 'standard' ); ?>><?php $this->e( 's_int_standard' ); ?></option>
                        <option value="fast" <?php selected( $st['intensity'], 'fast' ); ?>><?php $this->e( 's_int_fast' ); ?></option>
                    </select>
                    <small><?php $this->e( 's_int_d' ); ?></small>
                </div>
                <div class="tgi-field">
                    <label for="tugaimco_set_part"><?php $this->e( 's_part' ); ?></label>
                    <select id="tugaimco_set_part">
                        <?php foreach ( [ 100, 250, 500, 1000, 2000 ] as $mb ) : ?>
                            <option value="<?php echo (int) $mb; ?>" <?php selected( $st['part_mb'], $mb ); ?>><?php echo esc_html( $mb >= 1000 ? ( $mb / 1000 ) . ' GB' : $mb . ' MB' ); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small><?php $this->e( 's_part_d' ); ?></small>
                </div>
            </div>
            <div class="tgi-actions">
                <button id="tugaimco_set_save" class="tgi-btn primary"><?php $this->e( 's_save' ); ?></button>
                <span id="tugaimco_set_msg" class="tgi-muted"></span>
            </div>
        </div>
        <div class="tgi-card">
            <h2><?php $this->e( 's_data' ); ?></h2>
            <div class="tgi-field tgi-wide">
                <label class="tgi-check"><input type="checkbox" id="tugaimco_set_purge" aria-describedby="tugaimco_purge_help" <?php checked( $st['purge'], 1 ); ?>> <?php $this->e( 's_purge' ); ?></label>
                <small id="tugaimco_purge_help"><?php $this->e( 's_purge_d' ); ?></small>
            </div>
            <p class="tgi-muted"><?php $this->e( 's_data_stays' ); ?> <?php $this->e( 's_data_absent' ); ?></p>
            <p class="tgi-muted"><?php $this->e( 's_data_personal' ); ?></p>
            <div class="tgi-actions">
                <button id="tugaimco_data_save" class="tgi-btn primary"><?php $this->e( 's_save' ); ?></button>
                <span class="tgi-muted"></span>
            </div>
        </div>
    </section>

    <!-- ============ ABOUT ============ -->
    <section class="tgi-panel" data-panel="about">
        <div class="tgi-card">
            <h2><?php $this->e( 'a_title' ); ?></h2>
            <p><?php $this->e( 'a_desc' ); ?></p>
            <dl class="tgi-dl">
                <dt><?php $this->e( 'a_author' ); ?></dt><dd>Amarantine</dd>
                <dt><?php $this->e( 'a_web' ); ?></dt><dd><a href="https://amarantine.dev" target="_blank" rel="noopener noreferrer">amarantine.dev</a></dd>
                <dt><?php $this->e( 'a_bug' ); ?></dt><dd><a href="<?php echo esc_url( $this->bug_mailto(), [ 'mailto' ] ); ?>">bichos@amarantine.dev</a></dd>
                <dt><?php $this->e( 'a_version' ); ?></dt><dd><?php echo esc_html( self::VER ); ?></dd>
            </dl>
        </div>
        <?php echo wp_kses_post( $this->kofi_html() ); ?>
    </section>

</div>
</div>
        <?php
    }

    /* ------------------------------------------------------------------ */
    /* Pomocné: autorizácia, vstupy, cesty                                  */
    /* ------------------------------------------------------------------ */

    private function auth() {
        check_ajax_referer( 'tugaimco_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'msg' => __( 'Insufficient permissions.', 'tugak-image-converter' ) ], 403 );
        }
        tugaimco_load_textdomain(); // messages are produced in the language chosen in the settings (or the WordPress locale)
    }

    public function ajax_save_settings() {
        $this->auth();
        $lang  = $this->in_str( 'lang' );
        $theme = $this->in_str( 'theme' );
        $cur   = tugaimco_settings();
        $int   = $this->in_str( 'intensity', $cur['intensity'] );
        $pm    = (int) $this->in_str( 'part_mb', (string) $cur['part_mb'] );
        $pm    = in_array( $pm, [ 100, 250, 500, 1000, 2000 ], true ) ? $pm : $cur['part_mb'];
        $purge = '' !== $this->in_str( 'purge' ) ? ( '1' === $this->in_str( 'purge' ) ? 1 : 0 ) : $cur['purge'];
        if ( ( 'auto' !== $lang && ! isset( tugaimco_languages()[ $lang ] ) ) || ! in_array( $theme, [ 'light', 'rose', 'dark', 'auto' ], true ) || ! in_array( $int, [ 'gentle', 'standard', 'fast' ], true ) ) {
            wp_send_json_error( [ 'msg' => __( 'Settings could not be saved.', 'tugak-image-converter' ) ] );
        }
        update_option( 'tugaimco_settings', [ 'lang' => $lang, 'theme' => $theme, 'intensity' => $int, 'purge' => $purge, 'part_mb' => $pm ], 'no' );
        wp_send_json_success( [ 'lang' => $lang, 'theme' => $theme, 'intensity' => $int, 'purge' => $purge, 'part_mb' => $pm ] );
    }

    /** Reads a POST value. Every AJAX handler calls auth() (check_ajax_referer + capability) before it reads input. */
    private function in_str( $key, $default = '' ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is verified in auth() at the start of every handler.
        return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) ) : $default;
    }

    private function in_int( $key, $min, $max, $default ) {
        $v = $this->in_str( $key, '' );
        if ( '' === $v || ! is_numeric( $v ) ) {
            return $default;
        }
        return max( $min, min( $max, (int) $v ) );
    }

    private function base_real() {
        if ( null === $this->base_real ) {
            $u   = wp_upload_dir( null, false );
            $rp  = realpath( $u['basedir'] );
            $this->base_real = $rp ? rtrim( wp_normalize_path( $rp ), '/' ) : '';
        }
        return $this->base_real;
    }

    private function backup_root( $create = false ) {
        $name = get_option( self::OPT_BDIR );
        if ( $name && ! preg_match( self::BDIR_RE, (string) $name ) ) {
            $name = ''; // poškodená/podvrhnutá hodnota nikdy nepoužijeme ako cestu
            if ( $create ) {
                delete_option( self::OPT_BDIR );
            }
        }
        if ( ! $name ) {
            if ( ! $create ) {
                return $this->base_real() . '/' . self::DATA_DIR . '/backups-none';
            }
            add_option( self::OPT_BDIR, self::DATA_DIR . '/backups-' . strtolower( wp_generate_password( 16, false, false ) ), '', 'no' );
            wp_cache_delete( self::OPT_BDIR, 'options' );
            $name = get_option( self::OPT_BDIR );
        }
        $path = $this->base_real() . '/' . $name;
        if ( $create ) {
            if ( ! is_dir( $path ) ) {
                wp_mkdir_p( $path );
            }
            tugaimco_protect_dir( $this->base_real() . '/' . self::DATA_DIR, false );
            tugaimco_protect_dir( $path );
        }
        return $path;
    }

    /** Names of the folders holding backups and exports (random names, so matching by name is safe): never scanned as media. */
    private function own_dir_names() {
        $out = [];
        foreach ( [ (string) get_option( self::OPT_BDIR ), (string) get_option( 'tugaimco_export_dir' ) ] as $v ) {
            if ( '' !== $v ) {
                $out[] = basename( $v );
            }
        }
        return array_values( array_unique( $out ) );
    }

    /**
     * Folder for generated WebP files: uploads/tugak-image-converter/webp/<folder of the original>.
     * Nothing is ever written beside the original image. Returns false when the folder cannot be created.
     */
    private function output_dir( $dirrel ) {
        $rel = $this->output_rel( $dirrel );
        if ( ! $this->base_real() || ! $this->rel_ok( $rel ) || ! wp_mkdir_p( $this->base_real() . '/' . $rel ) ) {
            return false;
        }
        $path = $this->base_real();
        foreach ( explode( '/', $rel ) as $segment ) {
            $path .= '/' . $segment;
            tugaimco_protect_dir( $path, false );
        }
        return $path;
    }

    private function output_rel( $dirrel ) {
        return self::DATA_DIR . '/webp' . ( '.' === $dirrel || '' === $dirrel ? '' : '/' . $dirrel );
    }

    /** Relatívna cesta musí byť čistá (žiadne .., absolútne cesty, NUL, spätné lomky, URL). */
    private function rel_ok( $rel ) {
        return is_string( $rel ) && '' !== $rel && '/' !== $rel[0] && false === strpos( $rel, '..' )
            && false === strpos( $rel, "\0" ) && false === strpos( $rel, '\\' ) && false === strpos( $rel, '://' );
    }

    private function abs_from_rel( $rel ) {
        return $this->rel_ok( $rel ) && $this->base_real() ? $this->base_real() . '/' . $rel : false;
    }

    /** Vráti kanonickú cestu, ak je to bežný súbor (nie symlink) v uploads (mimo zálohy) s príponou obrázka. */
    private function safe_file( $abs ) {
        if ( ! is_string( $abs ) || '' === $abs || ! $this->base_real() ) {
            return false;
        }
        $abs = wp_normalize_path( $abs );
        if ( is_link( $abs ) || ! is_file( $abs ) ) {
            return false;
        }
        $real = realpath( $abs );
        if ( ! $real ) {
            return false;
        }
        $real = wp_normalize_path( $real );
        if ( 0 !== strpos( $real, $this->base_real() . '/' ) || 0 === strpos( $real, $this->backup_root() . '/' ) ) {
            return false;
        }
        if ( ! preg_match( '~\.(jpe?g|png|webp|gif|tiff?)$~i', $real ) ) {
            return false;
        }
        return $real;
    }

    private function rel_of( $real ) {
        return ltrim( substr( $real, strlen( $this->base_real() ) ), '/' );
    }

    private function del_file( $abs ) {
        $real = $this->safe_file( $abs );
        return $real ? @unlink( $real ) : false;
    }

    /** Moves a file and never overwrites an existing target (a backup must not be destroyed by a later move). */
    private function move_file( $from, $to ) {
        if ( file_exists( $to ) ) {
            // Leftover of an interrupted move: identical content at the target means only the source has to go.
            if ( is_file( $from ) && is_file( $to ) && filesize( $from ) === filesize( $to ) && md5_file( $from ) === md5_file( $to ) ) {
                return @unlink( $from );
            }
            return false;
        }
        wp_mkdir_p( dirname( $to ) );
        if ( @rename( $from, $to ) ) {
            return true;
        }
        $size = filesize( $from );
        if ( @copy( $from, $to ) && filesize( $to ) === $size ) {
            return @unlink( $from );
        }
        @unlink( $to );
        return false;
    }

    /* ------------------------------------------------------------------ */
    /* Zámky, job, option helpery                                           */
    /* ------------------------------------------------------------------ */

    private function lock( $name, $ttl ) {
        global $wpdb;
        $opt = $name . '.lock';
        $r   = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `{$wpdb->options}` (`option_name`,`option_value`,`autoload`) VALUES (%s,%s,'no')", $opt, (string) time() ) );
        if ( $r ) {
            return true;
        }
        $cur = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s", $opt ) );
        if ( $cur && $cur > time() - $ttl ) {
            return false;
        }
        // zastaraný zámok: atomické prevzatie
        return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE `{$wpdb->options}` SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) time(), $opt, (string) $cur ) );
    }

    private function unlock( $name ) {
        global $wpdb;
        $wpdb->query( $wpdb->prepare( "DELETE FROM `{$wpdb->options}` WHERE option_name = %s", $name . '.lock' ) );
    }

    private function opt_get( $name ) {
        global $wpdb;
        $v = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s", $name ) );
        return null === $v ? null : maybe_unserialize( $v );
    }

    private function opt_set( $name, $value ) {
        wp_cache_delete( $name, 'options' );
        if ( null === $this->opt_get( $name ) ) {
            add_option( $name, $value, '', 'no' );
        } else {
            update_option( $name, $value, false );
        }
        wp_cache_delete( $name, 'options' );
    }

    private function opt_del( $name ) {
        delete_option( $name );
        wp_cache_delete( $name, 'options' );
    }

    private function job() {
        $j = $this->opt_get( self::OPT_JOB );
        return is_array( $j ) ? $j : null;
    }

    /**
     * Uloží úlohu. Zrušená úloha sa nikdy nevráti: krok, ktorý dobehne po zrušení, ju už neuloží (vráti false).
     * Nová úloha sa zakladá s $create = true.
     */
    private function save_job( $job, $create = false ) {
        if ( ! $create ) {
            $cur = $this->opt_get( self::OPT_JOB );
            if ( ! is_array( $cur ) || (string) ( $cur['id'] ?? '' ) !== (string) ( $job['id'] ?? '' ) ) {
                return false;
            }
        }
        $job['updated'] = time();
        $this->opt_set( self::OPT_JOB, $job );
        return true;
    }

    private function count_state( $state ) {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", self::STATE, $state ) );
    }

    private function next_with_state( $state, $cursor ) {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s AND post_id > %d ORDER BY post_id ASC LIMIT 1", self::STATE, $state, $cursor ) );
    }

    private function cand_where( $only_attached ) {
        global $wpdb;
        $w = "p.post_type = 'attachment' AND p.post_mime_type IN ('image/jpeg','image/png') AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '" . self::STATE . "')";
        if ( $only_attached ) {
            $w .= " AND p.post_parent IN (SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('post','page') AND post_status <> 'trash')";
        }
        return $w;
    }

    private function set_bk( $id, $bk, $state ) {
        $bk['state'] = $state;
        update_post_meta( $id, self::META, wp_slash( $bk ) );
        update_post_meta( $id, self::STATE, $state );
    }

    /** Raz: ak už pred touto verziou boli staré súbory presunuté do zálohy, zapni aj ich presmerovania (čítajú sa zo záznamu zálohy). */
    public function sync_redirect_flag() {
        global $wpdb;
        if ( false !== get_option( self::OPT_REDIR ) ) {
            return;
        }
        $has = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1", self::STATE, 'cleaned' ) );
        update_option( self::OPT_REDIR, $has ? '1' : '0', true );
    }

    /** Zapamätá si staré -> nové cesty súborov, aby sa staré adresy dali presmerovať, keď súbory zmiznú z uploads. */
    private function keep_redirects( $id, $bk ) {
        $out = [];
        foreach ( ( isset( $bk['map'] ) && is_array( $bk['map'] ) ? $bk['map'] : [] ) as $o => $n ) {
            if ( is_string( $o ) && is_string( $n ) && $o !== $n && $this->rel_ok( $o ) && $this->rel_ok( $n ) ) {
                $out[ $o ] = $n;
            }
        }
        if ( $out ) {
            update_post_meta( $id, self::REDIR_META, wp_slash( $out ) );
            update_option( self::OPT_REDIR, '1', true );
        }
    }

    private function drop_bk( $id ) {
        delete_post_meta( $id, self::META );
        delete_post_meta( $id, self::STATE );
    }

    private function mem_available() {
        $lim = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
        if ( $lim <= 0 ) {
            return PHP_INT_MAX;
        }
        return $lim - memory_get_usage( true );
    }

    /* ------------------------------------------------------------------ */
    /* AJAX: preflight / start / cancel                                     */
    /* ------------------------------------------------------------------ */

    private function summary() {
        global $wpdb;
        $upl  = wp_upload_dir( null, false );
        $free = function_exists( 'disk_free_space' ) ? @disk_free_space( $upl['basedir'] ) : false;
        $job  = $this->job();
        return [
            'webp'      => (bool) wp_image_editor_supports( [ 'mime_type' => 'image/webp' ] ),
            'free'      => $free ? (int) $free : null,
            'converted' => $this->count_state( 'converted' ),
            'cleaned'   => $this->count_state( 'cleaned' ),
            'kept'      => $this->count_state( 'kept' ),
            'converting'=> $this->count_state( 'converting' ),
            'paths'     => [
                'uploads' => $upl['basedir'],
                'backup'  => get_option( self::OPT_BDIR ) ? $upl['basedir'] . '/' . get_option( self::OPT_BDIR ) : null,
            ],
            'legacy'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_tugaimco_backup'" ),
            'job'       => $job ? [ 'id' => $job['id'], 'type' => $job['type'], 'phase' => $job['phase'], 'updated' => $job['updated'], 'age' => time() - (int) $job['updated'] ] : null,
        ];
    }

    public function ajax_preflight() {
        $this->auth();
        global $wpdb;
        $s   = $this->summary();
        $only = 'true' === $this->in_str( 'only_attached' );
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- identifiers and SQL fragments are built from $wpdb table names, schema introspection and constants; every value goes through prepare().
        $s['candidates'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE " . $this->cand_where( $only ) );
        wp_send_json_success( $s );
    }

    /** Skutočná analýza bez zmeny čohokoľvek: počty, veľkosť, chýbajúce súbory a odhad úspory zo vzorky. */
    /**
     * Prehľad VŠETKÝCH súborov v priečinku médií (uploads) podľa prípony. Len číta, nič nemení.
     * Symlinky sa nenasledujú; vlastné priečinky pluginu (záloha originálov, exporty) sa nepočítajú.
     * Časový rozpočet: pri prekročení vráti čiastočný výsledok (partial), nikdy chybu.
     */
    private function inventory( $budget ) {
        $u    = wp_upload_dir( null, false );
        $base = wp_normalize_path( $u['basedir'] );
        $skip = $this->own_dir_names();
        $out  = [ 'ext' => [], 'total' => 0, 'none' => 0, 'thumbs' => 0, 'bytes' => 0, 'partial' => false ];
        $t0   = microtime( true );
        $dirs = [ $base ];
        while ( $dirs ) {
            if ( microtime( true ) - $t0 > $budget ) {
                $out['partial'] = true;
                break;
            }
            $d = array_pop( $dirs );
            if ( is_link( $d ) || ! is_dir( $d ) ) {
                continue;
            }
            foreach ( (array) @scandir( $d ) as $n ) {
                if ( '.' === $n || '..' === $n ) {
                    continue;
                }
                $p = $d . '/' . $n;
                if ( is_link( $p ) ) {
                    continue;
                }
                if ( is_dir( $p ) ) {
                    if ( ! in_array( $n, $skip, true ) ) {
                        $dirs[] = $p;
                    }
                    continue;
                }
                if ( ! is_file( $p ) ) {
                    continue;
                }
                $out['total']++;
                $out['bytes'] += (int) @filesize( $p );
                $e = strtolower( (string) pathinfo( $n, PATHINFO_EXTENSION ) );
                if ( '' === $e ) {
                    $out['none']++;
                    continue;
                }
                $out['ext'][ $e ] = ( $out['ext'][ $e ] ?? 0 ) + 1;
                if ( preg_match( '~-\d+x\d+\.[a-z0-9]+$~i', $n ) ) {
                    $out['thumbs']++;
                }
            }
        }
        return $out;
    }

    /** Správy pre analýzu: počty súborov podľa prípony (najviac najprv), spolu, bez prípony, náhľady. */
    private function inventory_msgs() {
        $inv = $this->inventory( (float) apply_filters( 'tugaimco_inventory_budget', 6.0 ) );
        $msgs = [];
        $ext  = $inv['ext'];
        uksort( $ext, function ( $a, $b ) use ( $ext ) {
            return $ext[ $b ] <=> $ext[ $a ] ?: strcmp( $a, $b );
        } );
        $parts = [];
        foreach ( array_slice( $ext, 0, 25, true ) as $e => $c ) {
            $parts[] = $c . ' ' . $e;
        }
        if ( $parts ) {
            /* translators: 1: text value after "folder", 2: number of files, 3: text value after "files". */
            $msgs[] = [ sprintf( __( 'Files in the media folder: %1$s (total %2$d files, %3$s).', 'tugak-image-converter' ), implode( ', ', $parts ), $inv['total'], size_format( $inv['bytes'] ) ), 'ok' ];
        } elseif ( $inv['total'] ) {
            /* translators: 1: number of files, 2: text value after "files". */
            $msgs[] = [ sprintf( __( 'Files in the media folder: none with an extension (total %1$d files, %2$s).', 'tugak-image-converter' ), $inv['total'], size_format( $inv['bytes'] ) ), 'ok' ];
        }
        if ( count( $ext ) > 25 ) {
            /* translators: %d is the number (shown). */
            $msgs[] = [ sprintf( __( 'Other file types (not shown): %d.', 'tugak-image-converter' ), count( $ext ) - 25 ), 'ok' ];
        }
        if ( $inv['none'] && $parts ) {
            /* translators: %d is the number (extension). */
            $msgs[] = [ sprintf( __( 'Files without an extension: %d.', 'tugak-image-converter' ), $inv['none'] ), 'ok' ];
        }
        if ( $inv['thumbs'] ) {
            /* translators: %d is the number (WxH). */
            $msgs[] = [ sprintf( __( 'Of these, thumbnail sizes (name ends in -WxH): %d.', 'tugak-image-converter' ), $inv['thumbs'] ), 'ok' ];
        }
        if ( $inv['partial'] ) {
            $msgs[] = [ __( 'Counting the files on disk is partial (time limit), the real number is higher.', 'tugak-image-converter' ), 'warn' ];
        }
        return $msgs;
    }

    public function ajax_analyze() {
        $this->auth();
        global $wpdb;
        $only  = 'true' === $this->in_str( 'only_attached' );
        $q     = $this->in_int( 'quality', 10, 100, 82 );
        $maxw  = $this->in_int( 'max_width', 0, 10000, 1920 );
        $maxh  = $this->in_int( 'max_height', 0, 10000, 0 );
        $t0    = microtime( true );
        $last  = 0;
        $n     = 0;
        $bytes = 0;
        $miss  = 0;
        $cands = [];
        $part  = false;
        do {
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- identifiers and SQL fragments are built from $wpdb table names, schema introspection and constants; every value goes through prepare().
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID AS id, m.meta_value AS rel FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attached_file' WHERE " . $this->cand_where( $only ) . ' AND p.ID > %d ORDER BY p.ID ASC LIMIT 500', $last ) );
            foreach ( (array) $rows as $r ) {
                $last = (int) $r->id;
                $n++;
                $f = $this->rel_ok( (string) $r->rel ) ? $this->safe_file( $this->abs_from_rel( (string) $r->rel ) ) : false;
                if ( ! $f ) {
                    $miss++;
                    continue;
                }
                $sz     = (int) filesize( $f );
                $bytes += $sz;
                if ( $sz > 0 && $sz <= 8 * MB_IN_BYTES ) {
                    $cands[] = [ $f, $sz ];
                }
            }
            if ( microtime( true ) - $t0 > 4 ) {
                $part = count( (array) $rows ) === 500;
                break;
            }
        } while ( $rows && count( $rows ) === 500 );
        $msgs   = [];
        /* translators: 1: number of total, 2: text value after "total". */
        $msgs[] = [ sprintf( __( 'Analysis: images found (JPG/PNG): %1$d, total %2$s.', 'tugak-image-converter' ), $n, size_format( $bytes ) ), 'ok' ];
        if ( $part ) {
            $msgs[] = [ __( 'The analysis is partial (time limit); the real number is higher.', 'tugak-image-converter' ), 'warn' ];
        }
        if ( $miss ) {
            /* translators: %d is the number (skipped). */
            $msgs[] = [ sprintf( __( 'Files missing on disk (will be skipped): %d.', 'tugak-image-converter' ), $miss ), 'warn' ];
        }
        foreach ( $this->inventory_msgs() as $im ) {
            $msgs[] = $im;
        }
        // odhad úspory zo vzorky
        $sample = [];
        $c      = count( $cands );
        if ( $c ) {
            $take = min( 8, $c );
            for ( $i = 0; $i < $take; $i++ ) {
                $sample[] = $cands[ (int) floor( $i * $c / $take ) ];
            }
        }
        $so = 0;
        $sn = 0;
        $k  = 0;
        $bigger = 0;
        if ( $sample && wp_image_editor_supports( [ 'mime_type' => 'image/webp' ] ) ) {
            $ts = microtime( true );
            foreach ( $sample as $sm ) {
                if ( microtime( true ) - $ts > 5 ) {
                    break;
                }
                $info = @getimagesize( $sm[0] );
                if ( ! $info || empty( $info[0] ) || $info[0] * $info[1] * 5 + 24 * MB_IN_BYTES > $this->mem_available() ) {
                    continue;
                }
                $ed = wp_get_image_editor( $sm[0] );
                if ( is_wp_error( $ed ) ) {
                    continue;
                }
                $cur = $ed->get_size();
                $tw  = ( $maxw > 0 && $cur['width'] > $maxw ) ? $maxw : null;
                $th  = ( $maxh > 0 && $cur['height'] > $maxh ) ? $maxh : null;
                if ( ( $tw || $th ) && is_wp_error( $ed->resize( $tw, $th, false ) ) ) {
                    continue;
                }
                $ed->set_quality( $q );
                $tmp = wp_tempnam( 'tgi-sample' );
                $res = $ed->save( $tmp . '.webp', 'image/webp' );
                @unlink( $tmp );
                if ( is_wp_error( $res ) || empty( $res['path'] ) ) {
                    continue;
                }
                $w = (int) @filesize( $res['path'] );
                @unlink( $res['path'] );
                if ( $w <= 0 ) {
                    continue;
                }
                $k++;
                $so += $sm[1];
                $sn += $w;
                if ( $w >= $sm[1] ) {
                    $bigger++;
                }
            }
        }
        if ( $k && $so > 0 ) {
            $pct = max( 0, round( 100 * ( 1 - $sn / $so ) ) );
            /* translators: 1: number of images, 2: number of estimated, 3: text value after "about". */
            $msgs[] = [ sprintf( __( 'Sample of %1$d images: average saving of about %2$d %%, estimated total saving about %3$s (the actual result may differ).', 'tugak-image-converter' ), $k, $pct, size_format( (int) ( $bytes * max( 0, 1 - $sn / $so ) ) ) ), 'ok' ];
            if ( $bigger ) {
                /* translators: 1: number (For), 2: number of sample. */
                $msgs[] = [ sprintf( __( 'For %1$d of %2$d sample images the WebP would not be smaller than the original (they would be skipped unless you choose to convert anyway).', 'tugak-image-converter' ), $bigger, $k ), 'warn' ];
            }
        } elseif ( $n ) {
            $msgs[] = [ __( 'The saving could not be estimated (the sample could not be processed).', 'tugak-image-converter' ), 'warn' ];
        }
        wp_send_json_success( [ 'msgs' => $msgs ] );
    }

    public function ajax_start() {
        $this->auth();
        global $wpdb;

        $type = $this->in_str( 'type' );
        if ( ! in_array( $type, [ 'convert', 'rollback', 'purge', 'finalize', 'dscan', 'merge', 'unmerge', 'mpurge' ], true ) ) {
            wp_send_json_error( [ 'msg' => __( 'Invalid job type.', 'tugak-image-converter' ) ] );
        }
        if ( ! $this->base_real() ) {
            wp_send_json_error( [ 'msg' => __( 'The uploads folder is not available.', 'tugak-image-converter' ) ] );
        }
        if ( in_array( $type, [ 'convert', 'rollback', 'purge', 'finalize' ], true ) && ! wp_image_editor_supports( [ 'mime_type' => 'image/webp' ] ) ) {
            wp_send_json_error( [ 'msg' => __( 'The server does not support WebP (GD or Imagick with WebP).', 'tugak-image-converter' ) ] );
        }
        if ( in_array( $type, [ 'convert', 'rollback', 'finalize', 'merge' ], true ) && ! $this->uploads_segments() ) {
            wp_send_json_error( [ 'msg' => __( 'Could not determine the uploads path from the URL.', 'tugak-image-converter' ) . ' ' . __( 'Nothing was changed.', 'tugak-image-converter' ) ] );
        }
        $bkj = get_option( 'tugaimco_bkjob' );
        if ( is_array( $bkj ) && time() - (int) ( $bkj['updated'] ?? 0 ) < 600 ) {
            wp_send_json_error( [ 'msg' => __( 'A database/image backup is running. Start the conversion when it finishes.', 'tugak-image-converter' ) ] );
        }
        if ( ! $this->lock( self::LOCK_START, 30 ) ) {
            wp_send_json_error( [ 'msg' => __( 'Another job is starting right now. Try again in a moment.', 'tugak-image-converter' ) ] );
        }
        try {
            $job = $this->job();
            if ( $job && time() - (int) $job['updated'] < 600 ) {
                throw new Exception( esc_html( __( 'Another job is running or unfinished. You can resume it, or cancel it and start a new one.', 'tugak-image-converter' ) ), 409 );
            }
            // Predvolený režim je 'keep': originály ostanú na mieste, kým majiteľ nepotvrdí "Dokončiť čistenie" (rozbitý odkaz či stará cache tak zobrazí pôvodný obrázok, nie 404).
            $mode = $this->in_str( 'mode', 'keep' );
            if ( ! in_array( $mode, [ 'backup', 'keep', 'delete' ], true ) ) {
                $mode = 'keep';
            }
            if ( 'delete' === $mode && 'yes' !== $this->in_str( 'confirm_delete' ) ) {
                $mode = 'backup';
            }
            if ( 'finalize' === $type ) {
                $mode = 'backup'; // dokončenie čistenia vždy iba presúva do zálohy (rollback ostáva možný)
            }
            $settings = [
                'max_w'         => $this->in_int( 'max_width', 0, 10000, 1920 ),
                'max_h'         => $this->in_int( 'max_height', 0, 10000, 0 ),
                'quality'       => $this->in_int( 'quality', 10, 100, 82 ),
                'only_attached' => 'true' === $this->in_str( 'only_attached' ),
                'force_webp'    => 'true' === $this->in_str( 'force_webp' ),
                'mode'          => $mode,
            ];
            $stats = [ 'total' => 0, 'ok' => 0, 'skipped' => 0, 'failed' => 0, 'saved' => 0, 'old' => 0, 'rows_changed' => 0, 'rows_skipped' => 0, 'done' => 0 ];

            if ( 'convert' === $type ) {
                if ( $this->count_state( 'restored' ) ) {
                    throw new Exception( esc_html( __( 'A rollback is unfinished. Finish it first (Roll back button) before starting a new conversion.', 'tugak-image-converter' ) ));
                }
                // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- identifiers and SQL fragments are built from $wpdb table names, schema introspection and constants; every value goes through prepare().
                $stats['total'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE " . $this->cand_where( $settings['only_attached'] ) );
                $free = function_exists( 'disk_free_space' ) ? @disk_free_space( wp_upload_dir( null, false )['basedir'] ) : false;
                if ( false !== $free && $free < $this->min_free() ) {
                    throw new Exception( esc_html( __( 'Not enough free disk space.', 'tugak-image-converter' ) ));
                }
                $phase = 'heal';
            } elseif ( 'rollback' === $type ) {
                $stats['total'] = $this->count_state( 'converting' ) + $this->count_state( 'converted' ) + $this->count_state( 'kept' ) + $this->count_state( 'cleaned' ) + $this->count_state( 'restored' );
                if ( ! $stats['total'] ) {
                    throw new Exception( esc_html( __( 'There is nothing to roll back.', 'tugak-image-converter' ) ));
                }
                $phase = 'restore';
            } elseif ( 'finalize' === $type ) {
                $stats['total'] = $this->count_state( 'kept' );
                if ( ! $stats['total'] ) {
                    throw new Exception( esc_html( __( 'There are no originals waiting for the cleanup to be finished.', 'tugak-image-converter' ) ));
                }
                if ( $this->count_state( 'converting' ) || $this->count_state( 'converted' ) || $this->count_state( 'restored' ) ) {
                    throw new Exception( esc_html( __( 'The cleanup cannot be finished while a conversion or rollback is unfinished. Finish it or roll it back.', 'tugak-image-converter' ) ));
                }
                $phase = 'fmap';
            } elseif ( 'dscan' === $type ) {
                // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- identifiers and SQL fragments are built from $wpdb table names, schema introspection and constants; every value goes through prepare().
                $stats['total'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE " . $this->dup_mime_sql() );
                $phase          = 'dscan';
            } elseif ( 'merge' === $type ) {
                if ( $this->count_state( 'converting' ) || $this->count_state( 'converted' ) || $this->count_state( 'restored' ) ) {
                    throw new Exception( esc_html( __( 'Finish or roll back the unfinished conversion first, then merge duplicates.', 'tugak-image-converter' ) ));
                }
                $sel            = $this->dup_select_groups();
                $stats['total'] = count( $sel );
                $phase          = 'dplan';
            } elseif ( 'unmerge' === $type || 'mpurge' === $type ) {
                $stats['total'] = count( $this->dup_mg_index() );
                if ( ! $stats['total'] ) {
                    throw new Exception( esc_html( __( 'There are no merged duplicates.', 'tugak-image-converter' ) ));
                }
                $phase = 'unmerge' === $type ? 'dundo' : 'dpurge';
            } else {
                $stats['total'] = $this->count_state( 'cleaned' );
                if ( ! $stats['total'] ) {
                    throw new Exception( esc_html( __( 'There are no backups to delete.', 'tugak-image-converter' ) ));
                }
                if ( $this->count_state( 'converting' ) || $this->count_state( 'converted' ) ) {
                    throw new Exception( esc_html( __( 'Finish the unfinished conversion first (or roll it back), then delete the backups.', 'tugak-image-converter' ) ));
                }
                $phase = 'purge';
            }

            $job = [
                'id'       => wp_generate_password( 24, false, false ),
                'type'     => $type,
                'phase'    => $phase,
                'settings' => $settings,
                'cursor'   => 0,
                'scan'     => [ 't' => 0, 'pk' => 0, 'pass' => 1, 'changes' => 0, 'conflicts' => 0, 'max' => 0, 'resid' => 0 ],
                'stats'    => $stats,
                'started'  => time(),
                'replace_ok' => false,
            ];
            if ( 'merge' === $type ) {
                $job['sel']  = $sel;
                $job['plan'] = [];
                $job['dmap'] = [];
                $this->opt_set( self::OPT_MAP, [ 'm' => [] ] );
            }
            if ( 'rollback' === $type ) {
                $this->opt_set( self::OPT_MAP, [ 'm' => [] ] ); // spätná mapa sa vždy znova zostaví zo záznamov (build_reverse_map)
            }
            $this->save_job( $job, true );
        } catch ( Exception $e ) {
            $this->unlock( self::LOCK_START );
            wp_send_json_error( 409 === $e->getCode() ? [ 'msg' => tugaimco_exc_msg( $e ), 'job' => true ] : [ 'msg' => tugaimco_exc_msg( $e ) ] );
        }
        $this->unlock( self::LOCK_START );
        wp_send_json_success( [ 'job_id' => $job['id'], 'type' => $type, 'phase' => $job['phase'], 'total' => $job['stats']['total'] ] );
    }

    public function ajax_cancel() {
        $this->auth();
        // Krátko počkáme, kým skončí práve bežiaci krok. Ak sa nepodarí, zrušíme aj tak: krok po zrušení už úlohu neuloží
        // (save_job), takže sa nič nevráti a používateľ nikdy nezostane zaseknutý.
        $wait = max( 0, (int) apply_filters( 'tugaimco_cancel_wait_s', 3 ) );
        $have = false;
        for ( $i = 0; $i <= $wait; $i++ ) {
            if ( $this->lock( self::LOCK_STEP, 300 ) ) {
                $have = true;
                break;
            }
            if ( $i < $wait ) {
                sleep( 1 );
            }
        }
        $this->opt_del( self::OPT_JOB );
        $this->opt_del( self::OPT_MAP );
        if ( $have ) {
            $this->unlock( self::LOCK_STEP );
        }
        wp_send_json_success( [ 'msg' => __( 'The job was cancelled. Images that were already converted stay and can be rolled back.', 'tugak-image-converter' ) ] );
    }

    private function min_free() {
        return (int) apply_filters( 'tugaimco_min_free_bytes', 100 * MB_IN_BYTES );
    }

    /* ------------------------------------------------------------------ */
    /* AJAX: step (jediný „motor“)                                          */
    /* ------------------------------------------------------------------ */

    public function ajax_step() {
        $this->auth();
        $job = $this->job();
        if ( ! $job || ! hash_equals( (string) $job['id'], $this->in_str( 'job_id' ) ) ) {
            wp_send_json_error( [ 'msg' => __( 'The job does not exist or was cancelled.', 'tugak-image-converter' ), 'gone' => true ] );
        }
        $bkj = get_option( 'tugaimco_bkjob' );
        if ( is_array( $bkj ) && time() - (int) ( $bkj['updated'] ?? 0 ) < 600 ) {
            wp_send_json_error( [ 'msg' => __( 'A database/image backup is running. Start the conversion when it finishes.', 'tugak-image-converter' ) ] );
        }
        @ignore_user_abort( true );
        if ( function_exists( 'set_time_limit' ) ) {
            // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a long-running, resumable step needs a longer time limit than the default.
            @set_time_limit( 90 );
        }
        if ( ! $this->lock( self::LOCK_STEP, 300 ) ) {
            wp_send_json_success( [ 'busy' => true, 'delay_ms' => 2000, 'msgs' => [], 'pct' => $this->pct( $job ), 'phase' => $job['phase'], 'stats' => $job['stats'] ] );
        }
        $t0   = microtime( true );
        $msgs = [];
        // Záťaž servera plugin nikdy nezastaví (na zdieľanom hostingu je to záťaž celého stroja): len predĺži pauzu medzi krokmi.
        $slow = $this->load_pause_ms();
        if ( $slow > 0 && empty( $job['slow_note'] ) ) {
            $job['slow_note'] = true;
            $msgs[]           = [ __( 'The server is busy, so the plugin is running slower to avoid overloading it. The run continues.', 'tugak-image-converter' ), 'warn' ];
        }
        try {
            $free = function_exists( 'disk_free_space' ) ? @disk_free_space( wp_upload_dir( null, false )['basedir'] ) : false;
            if ( false !== $free && $free < $this->min_free() / 2 && in_array( $job['phase'], [ 'convert' ], true ) ) {
                throw new Exception( esc_html( __( 'Running out of disk space, the run is paused (nothing was lost).', 'tugak-image-converter' ) ));
            }
            wp_raise_memory_limit( 'image' );
            if ( 'convert' === $job['type'] && ! empty( $job['attempting'] ) ) {
                // predchádzajúci krok spadol počas konverzie tohto obrázka -> neskúšať ho donekonečna
                $bad = (int) $job['attempting'];
                unset( $job['attempting'] );
                $job['crashes'][ $bad ] = (int) ( $job['crashes'][ $bad ] ?? 0 ) + 1;
                if ( $job['crashes'][ $bad ] >= 2 ) {
                    $job['skipids'][] = $bad;
                    $job['stats']['failed']++;
                    /* translators: %d is the number of the. */
                    $msgs[] = [ sprintf( __( 'ID %d: the server crashed during conversion twice (memory/time/library). The image is skipped and stays original.', 'tugak-image-converter' ), $bad ), 'err' ];
                } else {
                    /* translators: %d is the number of the. */
                    $msgs[] = [ sprintf( __( 'ID %d: the server crashed during conversion, trying once more.', 'tugak-image-converter' ), $bad ), 'warn' ];
                }
            }
            if ( 'convert' === $job['type'] && 'heal' !== $job['phase'] ) {
                $this->heal_converting( $job, $msgs );
            }
            $done = false;
            switch ( $job['phase'] ) {
                case 'heal':       $this->ph_heal( $job, $msgs ); break;
                case 'convert':    $this->ph_convert( $job, $msgs ); break;
                case 'fmap':       $this->ph_fmap( $job, $msgs ); break;
                case 'replace':    $this->ph_replace( $job, $msgs ); break;
                case 'files':      $this->ph_files( $job, $msgs ); break;
                case 'cleanup':    $this->ph_cleanup( $job, $msgs ); break;
                case 'restore':    $this->ph_restore( $job, $msgs ); break;
                case 'cleanup_new':$this->ph_cleanup_new( $job, $msgs ); break;
                case 'purge':      $this->ph_purge( $job, $msgs ); break;
                case 'dscan':      $this->ph_dscan( $job, $msgs ); break;
                case 'dplan':      $this->ph_dplan( $job, $msgs ); break;
                case 'dids':       $this->ph_dids( $job, $msgs ); break;
                case 'drefs':      $this->ph_drefs( $job, $msgs ); break;
                case 'dfiles':     $this->ph_dfiles( $job, $msgs ); break;
                case 'dundo':      $this->ph_dundo( $job, $msgs ); break;
                case 'dpurge':     $this->ph_dpurge( $job, $msgs ); break;
                default:           $job['phase'] = 'done';
            }
            if ( 'done' === $job['phase'] ) {
                $done = true;
                $msgs[] = [ $this->final_message( $job ), 'ok' ];
                $this->opt_del( self::OPT_JOB );
                $this->opt_del( self::OPT_MAP );
            } elseif ( ! $this->save_job( $job ) ) {
                $this->unlock( self::LOCK_STEP );
                wp_send_json_error( [ 'msg' => __( 'The job does not exist or was cancelled.', 'tugak-image-converter' ), 'gone' => true ] );
            }
        } catch ( Throwable $e ) {
            $this->save_job( $job );
            $this->unlock( self::LOCK_STEP );
            /* translators: %s is the text value after "Error". */
            wp_send_json_error( [ 'msg' => sprintf( __( 'Error: %s (the run is paused, you can resume)', 'tugak-image-converter' ), tugaimco_exc_msg( $e ) ), 'stats' => $job['stats'] ] );
        }
        $this->unlock( self::LOCK_STEP );
        $elapsed = microtime( true ) - $t0;
        wp_send_json_success( [
            'done'     => $done,
            'phase'    => $job['phase'],
            'pct'      => $done ? 100 : $this->pct( $job ),
            'msgs'     => $msgs,
            'stats'    => $job['stats'],
            'delay_ms' => (int) min( 15000, min( 8000, max( (int) tugaimco_intensity()['min_ms'], $elapsed * 1000 * (float) tugaimco_intensity()['factor'] ) ) + $slow ),
        ] );
    }

    /** Záťaž servera a počet jadier. Filter tugaimco_server_load ['load' => float, 'cores' => int] slúži na testy a špeciálne servery. */
    private function server_load() {
        $load = 0.0;
        if ( function_exists( 'sys_getloadavg' ) ) {
            $l    = @sys_getloadavg();
            $load = is_array( $l ) && isset( $l[0] ) ? (float) $l[0] : 0.0;
        }
        $cores = 0;
        $info  = @file_get_contents( '/proc/cpuinfo', false, null, 0, 262144 );
        if ( is_string( $info ) ) {
            $cores = (int) preg_match_all( '/^processor\s*:/m', $info );
        }
        $r = apply_filters( 'tugaimco_server_load', [ 'load' => $load, 'cores' => $cores ] );
        return is_array( $r ) ? $r : [ 'load' => 0.0, 'cores' => 0 ];
    }

    /**
     * Pauza navyše (ms) podľa záťaže na jedno jadro. Bez známeho počtu jadier sa záťaž ignoruje (nehádame).
     * Do 0,8 záťaže na jadro sa nič nemení; potom pauza rastie až na 10 s. Beh sa kvôli tomu nikdy nezastaví.
     */
    private function load_pause_ms() {
        $r     = $this->server_load();
        $cores = (int) ( $r['cores'] ?? 0 );
        if ( $cores < 1 ) {
            return 0;
        }
        $over = ( (float) ( $r['load'] ?? 0 ) / $cores ) - 0.8;
        return $over > 0 ? (int) min( 10000, 4000 * $over ) : 0;
    }

    private function final_message( $job ) {
        $s = $job['stats'];
        if ( 'dscan' === $job['type'] ) {
            /* translators: %d is the number of Nothing. */
            return sprintf( __( 'Scan finished. Groups of duplicates found: %d. Nothing was changed.', 'tugak-image-converter' ), $s['ok'] );
        }
        if ( 'merge' === $job['type'] ) {
            /* translators: 1: number of left, 2: number of DB, 3: number of Clear. */
            $m = sprintf( __( 'Merge finished. Duplicates removed and backed up: %1$d, left in place: %2$d. DB rows changed: %3$d. Clear caches (Divi, cache plugin, CDN).', 'tugak-image-converter' ), $s['ok'], $s['failed'], $s['rows_changed'] ) . ( $s['ok'] > 0 ? __( ' Disk space is freed when you delete the backups.', 'tugak-image-converter' ) : '' );
            if ( ! empty( $job['residual'] ) ) {
                $m .= __( ' WARNING: some DB rows could not be changed safely, so no duplicate file was removed. Check the site.', 'tugak-image-converter' );
            }
            return $m;
        }
        if ( 'unmerge' === $job['type'] ) {
            /* translators: 1: number of cannot, 2: number of Links. */
            return sprintf( __( 'Undo finished. Restored: %1$d, cannot be restored: %2$d. Links in posts stay on the kept image.', 'tugak-image-converter' ), $s['ok'], $s['failed'] );
        }
        if ( 'mpurge' === $job['type'] ) {
            /* translators: %d is the number (deleted). */
            return sprintf( __( 'Backups of merged duplicates deleted (%d).', 'tugak-image-converter' ), $s['ok'] );
        }
        if ( 'finalize' === $job['type'] ) {
            /* translators: 1: number of left, 2: number (place). */
            return sprintf( __( 'Cleanup finished. Moved to backup: %1$d, left in place: %2$d.', 'tugak-image-converter' ), $s['ok'], max( 0, (int) $s['total'] - (int) $s['ok'] ) ) . ( $s['ok'] > 0 ? __( ' Disk space is freed when you delete the backups.', 'tugak-image-converter' ) : '' );
        }
        if ( 'convert' === $job['type'] && ( 'keep' === $job['settings']['mode'] || ! empty( $job['residual'] ) || ! empty( $job['file_resid'] ) ) ) {
            /* translators: 1: number of skipped, 2: number of failed, 3: number of potential, 4: text value after "saving", 5: number of skipped, 6: number of The. */
            $m = sprintf( __( 'Done. Converted: %1$d, skipped: %2$d, failed: %3$d, potential saving: %4$s. DB rows changed: %5$d (skipped: %6$d). The originals were kept in place; disk space is freed only when you delete the backups. First check the site and clear caches (Divi, cache plugin, CDN).', 'tugak-image-converter' ), $s['ok'], $s['skipped'], $s['failed'], size_format( $s['saved'] ) . ( ! empty( $s['old'] ) ? sprintf( __( ' (%1$d %% of %2$s)', 'tugak-image-converter' ), round( 100 * $s['saved'] / $s['old'] ), size_format( $s['old'] ) ) : '' ), $s['rows_changed'], $s['rows_skipped'] );
            if ( $s['rows_skipped'] > 0 ) {
                $m .= __( ' WARNING: some DB rows could not be safely modified; originals were therefore not deleted. Check the site.', 'tugak-image-converter' );
            }
            return $m;
        }
        if ( 'convert' === $job['type'] ) {
            /* translators: 1: number of skipped, 2: number of failed, 3: number of saved, 4: text value after "saved", 5: number of skipped, 6: number of Clear. */
            $m = sprintf( __( 'Done. Converted: %1$d, skipped: %2$d, failed: %3$d, saved: %4$s. DB rows changed: %5$d (skipped: %6$d). Clear caches (Divi, cache plugin, CDN).', 'tugak-image-converter' ), $s['ok'], $s['skipped'], $s['failed'], size_format( $s['saved'] ) . ( ! empty( $s['old'] ) ? sprintf( __( ' (%1$d %% of %2$s)', 'tugak-image-converter' ), round( 100 * $s['saved'] / $s['old'] ), size_format( $s['old'] ) ) : '' ), $s['rows_changed'], $s['rows_skipped'] ) . ( 'backup' === $job['settings']['mode'] && $s['ok'] > 0 ? __( ' Disk space is freed when you delete the backups.', 'tugak-image-converter' ) : '' );
            if ( $s['rows_skipped'] > 0 ) {
                $m .= __( ' WARNING: some DB rows could not be safely modified; originals were therefore not deleted. Check the site.', 'tugak-image-converter' );
            }
            return $m;
        }
        if ( 'rollback' === $job['type'] ) {
            /* translators: 1: number of cannot, 2: number of Clear. */
            return sprintf( __( 'Rollback finished. Restored: %1$d, cannot be restored: %2$d. Clear caches.', 'tugak-image-converter' ), $s['ok'], $s['failed'] );
        }
        /* translators: %d is the number (deleted). */
        return sprintf( __( 'Backups deleted (%d).', 'tugak-image-converter' ), $s['ok'] );
    }

    private function pct( $job ) {
        $s = $job['stats'];
        $t = max( 1, (int) $s['total'] );
        switch ( $job['phase'] ) {
            case 'heal':    return 1;
            case 'convert': return (int) min( 70, 70 * ( $s['done'] / $t ) );
            case 'fmap':    return 2;
            case 'files':   return 'finalize' === $job['type'] ? 50 : 89;
            case 'replace': $sc = $job['scan']; $p = ( $sc['t'] + ( $sc['max'] ? $sc['pk'] / $sc['max'] : 0 ) ) / max( 1, 8 + count( $job['xt'] ?? [] ) ); return ( 'finalize' === $job['type'] ? 3 : 70 ) + (int) min( 'finalize' === $job['type'] ? 46 : 20, ( 'finalize' === $job['type'] ? 46 : 20 ) * $p / max( 1, $sc['pass'] ) );
            case 'cleanup': return ( 'finalize' === $job['type'] ? 55 : 90 ) + (int) min( 'finalize' === $job['type'] ? 44 : 9, ( 'finalize' === $job['type'] ? 44 : 9 ) * ( $s['done'] / $t ) );
            case 'restore': return (int) min( 50, 50 * ( $s['done'] / $t ) );
            case 'cleanup_new': return 90 + (int) min( 9, 9 * ( $s['done'] / $t ) );
            case 'purge':   return (int) min( 99, 99 * ( $s['done'] / $t ) );
            case 'dscan': case 'dundo': case 'dpurge': return (int) min( 99, 99 * ( $s['done'] / $t ) );
            case 'dplan':   return 3;
            case 'dids':    return 80;
            case 'drefs':   return 82;
            case 'dfiles':  return 85 + (int) min( 14, 14 * ( $s['done'] / $t ) );
        }
        return 0;
    }

    private function budget_left( $t0 ) {
        return ( microtime( true ) - $t0 ) < (float) tugaimco_intensity()['budget'];
    }

    /* ------------------------------------------------------------------ */
    /* Fáza: heal – vrátiť prílohy, ktoré spadli v stave "converting"       */
    /* ------------------------------------------------------------------ */

    private function ph_heal( &$job, &$msgs ) {
        $this->heal_converting( $job, $msgs );
        if ( 'heal' === $job['phase'] ) {
            $job['phase'] = 'convert';
        }
    }

    /**
     * Volá sa na začiatku KAŽDÉHO kroku (pod zámkom kroku, takže žiadny iný krok práve nekonvertuje):
     * všetko, čo je v stave "converting", je pozostatok po páde -> vrátiť do pôvodného stavu a spracovať znova.
     */
    private function heal_converting( &$job, &$msgs ) {
        $t0     = microtime( true );
        $healed = 0;
        $minid  = 0;
        while ( $id = $this->next_with_state( 'converting', 0 ) ) {
            $bk = get_post_meta( $id, self::META, true );
            if ( is_array( $bk ) ) {
                $this->revert_attachment( $id, $bk );
                /* translators: %d is the number of restored. */
                $msgs[] = [ sprintf( __( 'ID %d: restored after an interruption, will be processed again.', 'tugak-image-converter' ), $id ), 'warn' ];
            }
            $this->drop_bk( $id );
            $healed++;
            $minid = $minid ? min( $minid, $id ) : $id;
            if ( ! $this->budget_left( $t0 ) ) {
                break;
            }
        }
        if ( $healed ) {
            $job['cursor'] = min( (int) $job['cursor'], $minid - 1 );
            if ( in_array( $job['phase'], [ 'replace', 'cleanup' ], true ) ) {
                $job['phase']      = 'convert';
                $job['replace_ok'] = false;
                $job['scan']       = [ 't' => 0, 'pk' => 0, 'pass' => 1, 'changes' => 0, 'conflicts' => 0, 'max' => 0, 'resid' => 0 ];
            }
        }
        return $healed;
    }

    /* ------------------------------------------------------------------ */
    /* Fáza: convert                                                        */
    /* ------------------------------------------------------------------ */

    private function ph_convert( &$job, &$msgs ) {
        global $wpdb;
        $t0 = microtime( true );
        do {
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- identifiers and SQL fragments are built from $wpdb table names, schema introspection and constants; every value goes through prepare().
            $id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p WHERE " . $this->cand_where( $job['settings']['only_attached'] ) . $this->skip_sql( $job ) . ' AND p.ID > %d ORDER BY p.ID ASC LIMIT 1', $job['cursor'] ) );
            if ( ! $id ) {
                $job['phase'] = 'replace';
                $job['scan']  = [ 't' => 0, 'pk' => 0, 'pass' => 1, 'changes' => 0, 'conflicts' => 0, 'max' => 0, 'resid' => 0 ];
                $this->build_forward_map( $job, $msgs );
                return;
            }
            $job['cursor'] = $id;
            $job['stats']['done']++;
            $job['attempting'] = $id;
            $this->save_job( $job ); // ak proces padne počas konverzie, ďalší krok tento obrázok preskočí
            $nm = mb_substr( basename( (string) get_post_meta( $id, '_wp_attached_file', true ) ), 0, 70 );
            $tag = '' !== $nm ? "ID {$id} ({$nm})" : "ID {$id}";
            try {
                $r = $this->convert_image( $id, $job['settings'] );
            } catch ( Throwable $e ) {
                /* translators: %s is the text value after "exception". */
                $r = [ 'failed', sprintf( __( 'exception: %s', 'tugak-image-converter' ), tugaimco_exc_msg( $e ) ) ];
                $this->try_revert( $id );
            }
            unset( $job['attempting'] );
            if ( 'ok' === $r[0] ) {
                $job['stats']['ok']++;
                $job['stats']['saved'] += $r[2];
                $job['stats']['old']   += isset( $r[3] ) ? (int) $r[3] : 0;
                $msgs[] = [ "{$tag}: " . $r[1], 'ok' ];
            } elseif ( 'skipped' === $r[0] ) {
                $job['stats']['skipped']++;
                /* translators: 1: text value, 2: text value after "skipped". */
                $msgs[] = [ sprintf( __( '%1$s: skipped – %2$s', 'tugak-image-converter' ), $tag, $r[1] ), 'warn' ];
            } else {
                $job['stats']['failed']++;
                /* translators: 1: text value, 2: text value after "ERROR". */
                $msgs[] = [ sprintf( __( '%1$s: ERROR – %2$s', 'tugak-image-converter' ), $tag, $r[1] ), 'err' ];
            }
        } while ( $this->budget_left( $t0 ) );
    }

    private function skip_sql( $job ) {
        $ids = array_map( 'intval', (array) ( $job['skipids'] ?? [] ) );
        return $ids ? ' AND p.ID NOT IN (' . implode( ',', $ids ) . ')' : '';
    }

    private function try_revert( $id ) {
        $bk = get_post_meta( $id, self::META, true );
        if ( is_array( $bk ) && 'converting' === ( $bk['state'] ?? '' ) ) {
            $this->revert_attachment( $id, $bk );
            $this->drop_bk( $id );
        }
    }

    private function is_animated_png( $file ) {
        $fh = @fopen( $file, 'rb' );
        if ( ! $fh ) {
            return false;
        }
        $d = fread( $fh, 65536 );
        fclose( $fh );
        $a = strpos( $d, 'acTL' );
        $i = strpos( $d, 'IDAT' );
        return false !== $a && ( false === $i || $a < $i );
    }

    /** true, ak neexistuje <stem>.webp ani žiadna <stem>-WxH.webp (nič sa neprepíše). */
    private function name_free( $dir, $stem ) {
        if ( file_exists( $dir . '/' . $stem . '.webp' ) ) {
            return false;
        }
        $re = '~^' . preg_quote( $stem, '~' ) . '-\d+x\d+\.webp$~i';
        foreach ( (array) scandir( $dir ) as $f ) {
            if ( preg_match( $re, $f ) ) {
                return false;
            }
        }
        return true;
    }

    private function join_rel( $dirrel, $file ) {
        return ( '.' === $dirrel || '' === $dirrel ) ? $file : $dirrel . '/' . $file;
    }

    /** Vráti [status, message, saved_bytes]. Nikdy nemaže staré súbory. */
    private function convert_image( $id, $s ) {
        $existing = get_post_meta( $id, self::STATE, true );
        if ( $existing ) {
            /* translators: %s is the text value after "processed". */
            return [ 'skipped', sprintf( __( 'already processed (%s)', 'tugak-image-converter' ), $existing ) ];
        }
        $mime = get_post_mime_type( $id );
        if ( ! in_array( $mime, [ 'image/jpeg', 'image/png' ], true ) ) {
            return [ 'skipped', __( 'not a JPG/PNG', 'tugak-image-converter' ) ];
        }
        $attached_rel = get_post_meta( $id, '_wp_attached_file', true );
        if ( ! $this->rel_ok( $attached_rel ) ) {
            return [ 'skipped', __( 'external or invalid file', 'tugak-image-converter' ) ];
        }
        $file = $this->safe_file( $this->abs_from_rel( $attached_rel ) );
        if ( ! $file ) {
            return [ 'failed', __( 'the file does not exist on disk or is outside uploads', 'tugak-image-converter' ) ];
        }
        $info = @getimagesize( $file );
        if ( ! $info || empty( $info[0] ) ) {
            return [ 'failed', __( 'unreadable or corrupted image', 'tugak-image-converter' ) ];
        }
        if ( 'image/png' === $mime && $this->is_animated_png( $file ) ) {
            return [ 'skipped', __( 'animated PNG (APNG)', 'tugak-image-converter' ) ];
        }
        $px = $info[0] * $info[1];
        if ( $px > (int) apply_filters( 'tugaimco_max_pixels', 100000000 ) ) {
            /* translators: 1: text value after "large", 2: text value after "s". */
            return [ 'skipped', sprintf( __( 'image too large (%1$s×%2$s)', 'tugak-image-converter' ), $info[0], $info[1] ) ];
        }
        if ( $px * 5 + 24 * MB_IN_BYTES > $this->mem_available() ) {
            wp_raise_memory_limit( 'image' );
            if ( $px * 5 + 24 * MB_IN_BYTES > $this->mem_available() ) {
                /* translators: 1: text value after "image", 2: text value after "s". */
                return [ 'skipped', sprintf( __( 'not enough memory for the image %1$s×%2$s', 'tugak-image-converter' ), $info[0], $info[1] ) ];
            }
        }

        $old_meta = wp_get_attachment_metadata( $id );
        $dirrel   = dirname( $attached_rel );
        $old_files = [ $attached_rel ];
        if ( is_array( $old_meta ) ) {
            if ( ! empty( $old_meta['original_image'] ) && is_string( $old_meta['original_image'] ) ) {
                $old_files[] = $this->join_rel( $dirrel, basename( $old_meta['original_image'] ) );
            }
            if ( ! empty( $old_meta['sizes'] ) && is_array( $old_meta['sizes'] ) ) {
                foreach ( $old_meta['sizes'] as $sz ) {
                    if ( ! empty( $sz['file'] ) && is_string( $sz['file'] ) ) {
                        $old_files[] = $this->join_rel( $dirrel, basename( $sz['file'] ) );
                    }
                }
            }
        }
        $old_files = array_values( array_unique( array_filter( $old_files, [ $this, 'rel_ok' ] ) ) );
        $bytes_old = 0;
        foreach ( $old_files as $r ) {
            $p = $this->safe_file( $this->abs_from_rel( $r ) );
            if ( $p ) {
                $bytes_old += (int) filesize( $p );
            }
        }

        $dir      = $this->output_dir( $dirrel );
        if ( ! $dir ) {
            return [ 'failed', __( 'the folder for WebP files could not be created', 'tugak-image-converter' ) ];
        }
        $stem     = pathinfo( $file, PATHINFO_FILENAME );
        $final_nm = $this->name_free( $dir, $stem ) ? $stem . '.webp' : wp_unique_filename( $dir, $stem . '.webp' );
        $tmp      = $dir . '/' . wp_unique_filename( $dir, $stem . '-tugaimco-tmp.webp' );
        $final    = $dir . '/' . $final_nm;
        $final_rel = $this->rel_of( $final );

        $editor = wp_get_image_editor( $file );
        if ( is_wp_error( $editor ) ) {
            return [ 'failed', 'editor: ' . $editor->get_error_message() ];
        }
        // GD neumí zapísať indexované (paletové) obrázky do WebP – výstup je prázdny. Prevod na truecolor zachová priehľadnosť.
        if ( $editor instanceof WP_Image_Editor_GD ) {
            $to_true = function () {
                if ( ( $this->image instanceof GdImage || is_resource( $this->image ) ) && ! imageistruecolor( $this->image ) ) {
                    imagepalettetotruecolor( $this->image );
                    imagealphablending( $this->image, false );
                    imagesavealpha( $this->image, true );
                }
            };
            Closure::bind( $to_true, $editor, get_class( $editor ) )();
        }
        if ( 'image/jpeg' === $mime && method_exists( $editor, 'maybe_exif_rotate' ) ) {
            $rot = $editor->maybe_exif_rotate();
            if ( is_wp_error( $rot ) ) {
                /* translators: %s is the text value after "EXIF". */
                return [ 'skipped', sprintf( __( 'could not rotate by EXIF: %s', 'tugak-image-converter' ), $rot->get_error_message() ) ];
            }
        }
        $cur     = $editor->get_size();
        $resized = false;
        $tw = ( $s['max_w'] > 0 && $cur['width'] > $s['max_w'] ) ? $s['max_w'] : null;
        $th = ( $s['max_h'] > 0 && $cur['height'] > $s['max_h'] ) ? $s['max_h'] : null;
        if ( $tw || $th ) {
            $r = $editor->resize( $tw, $th, false );
            if ( is_wp_error( $r ) ) {
                /* translators: %s is the text value after "resize". */
                return [ 'failed', sprintf( __( 'resize: %s', 'tugak-image-converter' ), $r->get_error_message() ) ];
            }
            $resized = true;
        }
        $editor->set_quality( $s['quality'] );
        $expect = $editor->get_size();
        if ( (int) $expect['width'] > 16383 || (int) $expect['height'] > 16383 ) {
            /* translators: 1: number of d, 2: number of exceeds. */
            return [ 'skipped', sprintf( __( 'size %1$d×%2$d exceeds the WebP format limit (16383 px per side)', 'tugak-image-converter' ), (int) $expect['width'], (int) $expect['height'] ) ];
        }
        $saved  = $editor->save( $tmp, 'image/webp' );
        if ( is_wp_error( $saved ) ) {
            @unlink( $tmp );
            /* translators: %s is the text value after "WebP". */
            return [ 'failed', sprintf( __( 'saving WebP: %s', 'tugak-image-converter' ), $saved->get_error_message() ) ];
        }
        $tmp_real = wp_normalize_path( $saved['path'] );
        // validácia výstupu
        $vi = is_file( $tmp_real ) ? @getimagesize( $tmp_real ) : false;
        $ok = $vi && 'image/webp' === ( $vi['mime'] ?? '' ) && filesize( $tmp_real ) > 0
            && (int) $vi[0] === (int) $expect['width'] && (int) $vi[1] === (int) $expect['height'];
        if ( ! $ok ) {
            @unlink( $tmp_real );
            /* translators: 1: number of d, 2: number of output, 3: text value after "output", 4: text value after "source". */
            return [ 'failed', sprintf( __( 'the WebP output is invalid (size/type mismatch; expected %1$d×%2$d, output %3$s, source %4$s)', 'tugak-image-converter' ), (int) $expect['width'], (int) $expect['height'], $vi ? ( (int) $vi[0] . '×' . (int) $vi[1] . ' ' . ( $vi['mime'] ?? '?' ) ) : __( 'unreadable', 'tugak-image-converter' ), $mime ) ];
        }
        if ( ! $resized && empty( $s['force_webp'] ) && filesize( $tmp_real ) >= (int) filesize( $file ) ) {
            @unlink( $tmp_real );
            return [ 'skipped', __( 'WebP would not be smaller than the original', 'tugak-image-converter' ) ];
        }
        if ( ! @rename( $tmp_real, $final ) ) {
            @unlink( $tmp_real );
            return [ 'failed', __( 'could not rename the temporary file', 'tugak-image-converter' ) ];
        }

        // Záznam PRED zmenou DB – umožní samoopravu pri páde
        $bk = [
            'v'            => 2,
            'old_attached' => $attached_rel,
            'old_mime'     => $mime,
            'old_meta'     => $old_meta,
            'old_files'    => $old_files,
            'new_files'    => [ $final_rel ],
            'map'          => [],
            'files_state'  => 'present',
            'mode'         => $s['mode'],
            'bytes_old'    => $bytes_old,
            'time'         => time(),
        ];
        $this->set_bk( $id, $bk, 'converting' );

        // Prepnutie DB
        $final_logical = wp_normalize_path( wp_upload_dir( null, false )['basedir'] ) . '/' . $final_rel; // nie realpath (uploads môže byť symlink)
        update_attached_file( $id, $final_logical );
        global $wpdb;
        $wpdb->update( $wpdb->posts, [ 'post_mime_type' => 'image/webp' ], [ 'ID' => $id ] );
        clean_post_cache( $id );
        $new_meta = wp_generate_attachment_metadata( $id, $final_logical );
        if ( ! is_array( $new_meta ) || empty( $new_meta['file'] ) ) {
            $this->revert_attachment( $id, $bk );
            $this->drop_bk( $id );
            return [ 'failed', __( 'metadata generation failed, the image was restored to its original state', 'tugak-image-converter' ) ];
        }
        wp_update_attachment_metadata( $id, $new_meta );

        $new_attached = get_post_meta( $id, '_wp_attached_file', true );
        $ndir         = dirname( $new_attached );
        $new_files    = [ $final_rel, $new_attached ];
        if ( ! empty( $new_meta['original_image'] ) ) {
            $new_files[] = $this->join_rel( $ndir, basename( $new_meta['original_image'] ) );
        }
        $new_sizes = [];
        if ( ! empty( $new_meta['sizes'] ) && is_array( $new_meta['sizes'] ) ) {
            foreach ( $new_meta['sizes'] as $name => $sz ) {
                if ( ! empty( $sz['file'] ) ) {
                    $new_sizes[ $name ] = $this->join_rel( $ndir, basename( $sz['file'] ) );
                    $new_files[] = $new_sizes[ $name ];
                }
            }
        }
        $new_files = array_values( array_unique( array_filter( $new_files, [ $this, 'rel_ok' ] ) ) );

        // Overenie, že hlavný nový súbor naozaj existuje
        if ( ! $this->safe_file( $this->abs_from_rel( $new_attached ) ) ) {
            $bk['new_files'] = $new_files;
            $this->set_bk( $id, $bk, 'converting' );
            $this->revert_attachment( $id, $bk );
            $this->drop_bk( $id );
            return [ 'failed', __( 'the new file was not found after generating metadata, rolled back', 'tugak-image-converter' ) ];
        }

        // Mapa starých -> nových relatívnych ciest (hlavný súbor ako prvý)
        $map = [ $attached_rel => $new_attached ];
        if ( is_array( $old_meta ) ) {
            if ( ! empty( $old_meta['original_image'] ) && is_string( $old_meta['original_image'] ) ) {
                $map[ $this->join_rel( $dirrel, basename( $old_meta['original_image'] ) ) ] = $new_attached;
            }
            if ( ! empty( $old_meta['sizes'] ) && is_array( $old_meta['sizes'] ) ) {
                foreach ( $old_meta['sizes'] as $name => $sz ) {
                    if ( empty( $sz['file'] ) || ! is_string( $sz['file'] ) ) {
                        continue;
                    }
                    $orel = $this->join_rel( $dirrel, basename( $sz['file'] ) );
                    $nrel = isset( $new_sizes[ $name ] ) ? $new_sizes[ $name ] : $new_attached;
                    if ( ! isset( $map[ $orel ] ) ) {
                        $map[ $orel ] = $nrel;
                    }
                }
            }
        }
        foreach ( $map as $o => $n ) {
            if ( $o === $n || ! $this->rel_ok( $o ) || ! $this->rel_ok( $n ) ) {
                unset( $map[ $o ] );
            }
        }
        $bytes_new = 0;
        foreach ( $new_files as $r ) {
            $p = $this->safe_file( $this->abs_from_rel( $r ) );
            if ( $p ) {
                $bytes_new += (int) filesize( $p );
            }
        }
        $bk['new_files'] = $new_files;
        $bk['map']       = $map;
        $bk['bytes_new'] = $bytes_new;
        $this->set_bk( $id, $bk, 'converted' );

        $saved_b = max( 0, $bytes_old - $bytes_new );
        return [ 'ok', sprintf( 'WebP OK (%s → %s)', size_format( $bytes_old ), size_format( $bytes_new ) ), $saved_b, $bytes_old ];
    }

    /** Vráti DB stav prílohy na pôvodný a zmaže nové súbory (nikdy nie staré). */
    private function revert_attachment( $id, $bk ) {
        global $wpdb;
        $old_files = isset( $bk['old_files'] ) ? (array) $bk['old_files'] : [];
        $cur_att   = get_post_meta( $id, '_wp_attached_file', true );
        $cand      = isset( $bk['new_files'] ) ? (array) $bk['new_files'] : [];
        if ( $cur_att && $cur_att !== $bk['old_attached'] ) {
            $cand[] = $cur_att;
            $cm = wp_get_attachment_metadata( $id );
            if ( is_array( $cm ) ) {
                $d = dirname( $cur_att );
                if ( ! empty( $cm['original_image'] ) ) {
                    $cand[] = $this->join_rel( $d, basename( $cm['original_image'] ) );
                }
                foreach ( ( isset( $cm['sizes'] ) && is_array( $cm['sizes'] ) ) ? $cm['sizes'] : [] as $sz ) {
                    if ( ! empty( $sz['file'] ) ) {
                        $cand[] = $this->join_rel( $d, basename( $sz['file'] ) );
                    }
                }
            }
        }
        update_post_meta( $id, '_wp_attached_file', wp_slash( $bk['old_attached'] ) );
        $wpdb->update( $wpdb->posts, [ 'post_mime_type' => $bk['old_mime'] ], [ 'ID' => $id ] );
        clean_post_cache( $id );
        if ( is_array( $bk['old_meta'] ) ) {
            update_post_meta( $id, '_wp_attachment_metadata', wp_slash( $bk['old_meta'] ) );
        } else {
            delete_post_meta( $id, '_wp_attachment_metadata' );
        }
        foreach ( array_unique( $cand ) as $rel ) {
            if ( in_array( $rel, $old_files, true ) || ! $this->rel_ok( $rel ) ) {
                continue; // nikdy nemazať pôvodné súbory
            }
            $abs = $this->abs_from_rel( $rel );
            if ( $abs ) {
                $this->del_file( $abs );
            }
        }
        // dočasné súbory po páde uprostred ukladania (aj názvy so starším prefixom)
        $d     = dirname( $bk['old_attached'] );
        $stem  = pathinfo( $bk['old_attached'], PATHINFO_FILENAME );
        $dabs  = $this->base_real() . '/' . $this->output_rel( $d );
        $stems = [ $stem . '-tugaimco-tmp', $stem . '-tgi-tmp' ];
        if ( is_dir( $dabs ) && $this->rel_ok( $this->output_rel( $d ) ) ) {
            foreach ( (array) scandir( $dabs ) as $f ) {
                foreach ( $stems as $st ) {
                    if ( 0 === strpos( $f, $st ) && '.webp' === substr( $f, -5 ) ) {
                        $this->del_file( $dabs . '/' . $f );
                        break;
                    }
                }
            }
        }
    }

    /* ------------------------------------------------------------------ */
    /* Mapa URL a výmena v DB                                               */
    /* ------------------------------------------------------------------ */

    private function build_forward_map( &$job, &$msgs, $state = 'converted' ) {
        $m = [];
        $c = 0;
        while ( $id = $this->next_with_state( $state, $c ) ) {
            $c  = $id;
            $bk = get_post_meta( $id, self::META, true );
            if ( is_array( $bk ) && ! empty( $bk['map'] ) ) {
                foreach ( $bk['map'] as $o => $n ) {
                    $m[ $o ] = $n;
                }
            }
        }
        $this->opt_set( self::OPT_MAP, [ 'm' => $m ] );
        /* translators: %d is the number of files. */
        $msgs[] = [ sprintf( __( 'Link map: %d files. Starting the safe database replacement…', 'tugak-image-converter' ), count( $m ) ), 'ok' ];
        if ( ! $m ) {
            $job['phase'] = 'cleanup';
            $job['replace_ok'] = true;
        }
    }

    /** Finalize: mapa starých -> nových odkazov zo záznamov v stave "kept", potom ako po konverzii (výmena + kontrola súborov + presun). */
    private function ph_fmap( &$job, &$msgs ) {
        $job['phase'] = 'replace';
        $job['scan']  = [ 't' => 0, 'pk' => 0, 'pass' => 1, 'changes' => 0, 'conflicts' => 0, 'max' => 0, 'resid' => 0 ];
        $this->build_forward_map( $job, $msgs, 'kept' );
    }


    /** Priečinky s vygenerovanými súbormi (CSS, JS), ktoré môžu obsahovať URL obrázkov mimo databázy: uploads (Elementor, Divi…) a et-cache. */
    private function gen_dirs() {
        $u    = wp_upload_dir( null, false );
        $dirs = [ wp_normalize_path( $u['basedir'] ) ];
        if ( defined( 'WP_CONTENT_DIR' ) && is_dir( WP_CONTENT_DIR . '/et-cache' ) ) {
            $dirs[] = wp_normalize_path( WP_CONTENT_DIR . '/et-cache' );
        }
        return array_values( array_filter( (array) apply_filters( 'tugaimco_generated_dirs', $dirs ), 'is_string' ) );
    }

    /** Generated CSS, JS and JSON files. Folders that cannot be read are skipped and returned in $unread. */
    private function list_generated( &$unread ) {
        $skip   = $this->own_dir_names();
        $out    = [];
        $unread = [];
        foreach ( $this->gen_dirs() as $d ) {
            if ( ! is_dir( $d ) ) {
                continue;
            }
            try {
                $it = new RecursiveIteratorIterator( new RecursiveCallbackFilterIterator(
                    new RecursiveDirectoryIterator( $d, FilesystemIterator::SKIP_DOTS ),
                    function ( $f ) use ( $skip, &$unread ) {
                        try {
                            if ( $f->isLink() ) {
                                return false;
                            }
                            if ( $f->isDir() ) {
                                if ( in_array( $f->getFilename(), $skip, true ) ) {
                                    return false;
                                }
                                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_readable -- read-only check.
                                if ( ! is_readable( $f->getPathname() ) || ! is_executable( $f->getPathname() ) ) {
                                    $unread[] = wp_normalize_path( $f->getPathname() );
                                    return false;
                                }
                                return true;
                            }
                            return $f->isFile() && in_array( strtolower( $f->getExtension() ), [ 'css', 'js', 'json' ], true ) && $f->getSize() > 0 && $f->getSize() <= 2 * MB_IN_BYTES;
                        } catch ( Exception $e ) {
                            $unread[] = wp_normalize_path( $f->getPathname() );
                            return false;
                        }
                    }
                ), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD );
                foreach ( $it as $f ) {
                    if ( $f->isFile() ) {
                        $out[] = wp_normalize_path( $f->getPathname() );
                        if ( count( $out ) >= 50000 ) {
                            break 2;
                        }
                    }
                }
            } catch ( Exception $e ) {
                $unread[] = $d; // nečitateľný priečinok nikdy nezhodí úlohu
            }
        }
        return array_values( array_unique( $out ) );
    }

    /**
     * Fáza files: pred presunom originálov skontroluje vygenerované CSS/JS/JSON súbory, či neodkazujú na staré obrázky.
     * Nič nemení ani nemaže; pri náleze sa originály nepresúvajú (rovnako ako pri zvyškoch v databáze).
     */
    private function ph_files( &$job, &$msgs ) {
        $map = $this->opt_get( self::OPT_MAP );
        $map = is_array( $map ) && isset( $map['m'] ) ? $map['m'] : [];
        $next = 'rollback' === $job['type'] ? 'cleanup_new' : 'cleanup';
        $ct   = wp_normalize_path( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : ABSPATH ) . '/';
        $name = function ( $f ) use ( $ct ) {
            return 0 === strpos( $f, $ct ) ? substr( $f, strlen( $ct ) ) : basename( $f );
        };
        if ( ! $map ) {
            $job['phase'] = $next;
            return;
        }
        $this->prepare_replacer( $map );
        if ( empty( $job['fs'] ) ) {
            $unread = [];
            $list   = $this->list_generated( $unread );
            $this->opt_set( 'tugaimco_fscan', $list );
            $job['fs'] = [ 'i' => 0, 'n' => count( $list ), 'hits' => [], 'nhit' => 0, 'unread' => array_map( $name, array_slice( $unread, 0, 8 ) ), 'nun' => count( $unread ) ];
            /* translators: %d is the number (JSON). */
            $msgs[]    = [ sprintf( __( 'Checking generated files (CSS, JS, JSON): %d.', 'tugak-image-converter' ), count( $list ) ), 'ok' ];
        }
        $list = $this->opt_get( 'tugaimco_fscan' );
        $list = is_array( $list ) ? $list : [];
        $t0   = microtime( true );
        while ( $job['fs']['i'] < count( $list ) && $this->budget_left( $t0 ) ) {
            $f = $list[ $job['fs']['i'] ];
            $job['fs']['i']++;
            $c = @file_get_contents( $f );
            if ( ! is_string( $c ) && file_exists( $f ) ) {
                $job['fs']['nun']++;
                if ( count( $job['fs']['unread'] ) < 8 ) {
                    $job['fs']['unread'][] = $name( $f );
                }
            } elseif ( is_string( $c ) && $this->has_residual( $c ) ) {
                $this->note_linked( $job );
                $job['fs']['nhit']++;
                if ( count( $job['fs']['hits'] ) < 8 ) {
                    $job['fs']['hits'][] = $name( $f );
                }
            }
        }
        if ( $job['fs']['i'] >= count( $list ) ) {
            $this->opt_del( 'tugaimco_fscan' );
            $nhit = (int) $job['fs']['nhit'];
            if ( $job['fs']['nun'] > 0 ) {
                /* translators: %s is a list of folders and files. */
                $msgs[] = [ sprintf( __( 'These folders or files could not be read, so links in them were not checked: %s', 'tugak-image-converter' ), implode( ', ', $job['fs']['unread'] ) . ( $job['fs']['nun'] > count( $job['fs']['unread'] ) ? ', …' : '' ) ), 'warn' ];
            }
            if ( 'rollback' === $job['type'] ) {
                $job['file_places'] = $job['fs']['hits']; // reported by ph_cleanup_new together with the files that stay
            } elseif ( $nhit > 0 ) {
                $job['file_resid'] = $nhit;
                /* translators: %s is the text value after "images". */
                $msgs[] = [ sprintf( __( 'Generated files still contain links to old images (%s). The originals are therefore NOT moved or deleted – they stay in place. Clear caches or let the files regenerate (Divi, Elementor), then run “Finish cleanup” again.', 'tugak-image-converter' ), implode( ', ', $job['fs']['hits'] ) . ( $nhit > count( $job['fs']['hits'] ) ? ', …' : '' ) ), 'warn' ];
            } else {
                /* translators: %d is the number of no. */
                $msgs[] = [ sprintf( __( 'Generated files checked (%d), no links to old images.', 'tugak-image-converter' ), (int) $job['fs']['n'] ), 'ok' ];
            }
            unset( $job['fs'] );
            $job['phase']         = $next;
            $job['cursor']        = 0;
            $job['stats']['done'] = 0;
        }
    }

    /** Folders in the address of uploads ("wp-content", "uploads"). Empty = links to the images cannot be recognised. */
    private function uploads_segments() {
        $path = rtrim( (string) wp_parse_url( wp_upload_dir( null, false )['baseurl'], PHP_URL_PATH ), '/' );
        return array_values( array_filter( explode( '/', $path ), 'strlen' ) );
    }

    private function prepare_replacer( $map ) {
        $u    = wp_upload_dir( null, false );
        $segs = $this->uploads_segments();
        if ( ! $segs ) {
            throw new Exception( esc_html( __( 'Could not determine the uploads path from the URL.', 'tugak-image-converter' ) ));
        }
        $sep    = '\\\\?/';
        $pathre = $sep . implode( $sep, array_map( function ( $x ) { return preg_quote( $x, '~' ); }, $segs ) );
        $this->rx = '~(?<![A-Za-z0-9_.\~%@\-/\\\\])(?P<pre>(?:(?:https?:)?(?:\\\\?/){2}(?P<host>[^\s/\\\\"\'<>?#]+))?)(?P<base>' . $pathre . ')(?P<sep>\\\\?/)'
            . '(?P<rel>(?:[^\s"\'<>()?#,;\\\\|]|\\\\(?=/)|\\\\u[0-9a-f]{4})+?\.(?:jpe?g|png|webp|gif|tiff?))(?![A-Za-z0-9._%\-])~i';
        $this->hosts = [];
        foreach ( [ home_url(), site_url(), $u['baseurl'] ] as $url ) {
            $h = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
            if ( $h ) {
                $this->hosts[ $h ] = true;
                $this->hosts[ 0 === strpos( $h, 'www.' ) ? substr( $h, 4 ) : 'www.' . $h ] = true;
            }
        }
        $this->map    = $map;
        $this->odd    = array_filter( array_map( 'strval', array_keys( $map ) ), static function ( $f ) {
            return 1 === preg_match( '~[\s"\'<>()\\\\,;|?#]~', $f );
        } );
        $this->needle = end( $segs );
        $parts        = array_map( [ $GLOBALS['wpdb'], 'esc_like' ], $segs );
        $this->like   = '%' . implode( '%', $parts ) . '%';
    }

    /** Verejné pre testy: nahradí URL v jednom reťazci. */
    public function replace_in_string( $s ) {
        return preg_replace_callback( $this->rx, [ $this, 'rx_cb' ], $s );
    }

    private function rx_cb( $m ) {
        $host = isset( $m['host'] ) ? $m['host'] : '';
        if ( '' !== $host ) {
            $h = strtolower( preg_replace( '~:\d+$~', '', $host ) );
            if ( ! isset( $this->hosts[ $h ] ) ) {
                return $m[0]; // cudzí hostiteľ – nikdy nemeníme
            }
        }
        $rel = str_replace( '\\/', '/', $m['rel'] );
        $uni = false !== stripos( $rel, '\\u' ); // JSON of page builders: accented letters written as \u010d
        if ( $uni ) {
            $rel = $this->decode_unicode( $rel );
        }
        if ( ! isset( $this->map[ $rel ] ) ) {
            return $m[0];
        }
        $new = $this->map[ $rel ];
        if ( $uni ) {
            $new = json_encode( $new, JSON_UNESCAPED_SLASHES );
            if ( ! is_string( $new ) ) {
                return $m[0];
            }
            $new = substr( $new, 1, -1 );
            if ( false !== stripos( $m['rel'], '\\u002d' ) ) {
                $new = str_replace( '--', '\\u002d\\u002d', $new ); // the way WordPress writes block attributes
            }
        }
        if ( false !== strpos( $m['sep'], '\\' ) ) {
            $new = str_replace( '/', '\\/', $new );
        }
        return $m['pre'] . $m['base'] . $m['sep'] . $new;
    }

    /** \u010d (also with more backslashes, as in JSON inside JSON) to the letter itself. */
    private function decode_unicode( $s ) {
        $r = preg_replace_callback( '~(?:\\\\+u[0-9a-f]{4})+~i', function ( $m ) {
            $d = json_decode( '"' . preg_replace( '~\\\\+u~i', '\\\\u', $m[0] ) . '"' );
            return is_string( $d ) ? $d : $m[0];
        }, $s );
        return is_string( $r ) ? $r : $s;
    }

    private function xform( $v, &$flags, $depth = 0 ) {
        if ( ! is_string( $v ) || '' === $v || false === stripos( $v, $this->needle ) ) {
            return $v;
        }
        if ( $depth > 6 ) {
            $flags['skip'] = true;
            return $v;
        }
        if ( is_serialized( $v ) ) {
            // Bez unserialize(): žiadne objekty sa nevytvárajú (žiadny object injection), objekty/triedy sa zachovajú bajt po bajte.
            $r = $this->replace_serialized( $v, $flags, $depth );
            if ( ! empty( $flags['skip'] ) ) {
                return $v;
            }
            if ( $r !== $v ) {
                $chk = @unserialize( $r, [ 'allowed_classes' => false ] );
                if ( false === $chk && 'b:0;' !== $r ) {
                    $flags['skip'] = true;
                    return $v;
                }
            }
            return $r;
        }
        $r = preg_replace_callback( $this->rx, [ $this, 'rx_cb' ], $v );
        if ( null === $r ) {
            $flags['skip'] = true;
            return $v;
        }
        return $r;
    }

    /** Prejde serializovaný reťazec a upraví len telá reťazcov s:N:"...";, dĺžky prepočíta. Pri nesúlade štruktúry riadok preskočí. */
    private function replace_serialized( $s, &$flags, $depth ) {
        $len = strlen( $s );
        $out = '';
        $i   = 0;
        while ( $i < $len ) {
            $p = strpos( $s, 's:', $i );
            if ( false === $p ) {
                $out .= substr( $s, $i );
                break;
            }
            $prev = $p > 0 ? $s[ $p - 1 ] : ';';
            if ( ! in_array( $prev, [ ';', '{', '}' ], true ) || ! preg_match( '/\Gs:(\d+):"/', $s, $m, 0, $p ) ) {
                $out .= substr( $s, $i, $p + 2 - $i );
                $i    = $p + 2;
                continue;
            }
            $n     = (int) $m[1];
            $start = $p + strlen( $m[0] );
            if ( $start + $n + 2 > $len || '";' !== substr( $s, $start + $n, 2 ) ) {
                $flags['skip'] = true;
                return $s;
            }
            $out .= substr( $s, $i, $p - $i );
            $body = substr( $s, $start, $n );
            $nb   = $this->xform( $body, $flags, $depth + 1 );
            if ( ! empty( $flags['skip'] ) ) {
                return $s;
            }
            $out .= 's:' . strlen( $nb ) . ':"' . $nb . '";';
            $i    = $start + $n + 2;
        }
        return $out;
    }

    /** Tables with links: WordPress itself and, through $job, the tables of other plugins (the same list for the whole job). */
    private function scan_tables( &$job ) {
        global $wpdb;
        if ( ! isset( $job['xt'] ) ) {
            $job['xt'] = $this->other_tables();
        }
        return array_merge( [
            [ 't' => $wpdb->posts,    'pk' => 'ID',        'cols' => [ 'post_content', 'post_excerpt' ], 'max' => [ 0, 65535 ], 'where' => '1=1' ],
            [ 't' => $wpdb->postmeta, 'pk' => 'meta_id',   'cols' => [ 'meta_value' ], 'where' => "meta_key NOT IN ('_tugaimco_bk2','_tugaimco_state','_wp_attachment_metadata','_wp_attached_file','_wp_attachment_backup_sizes')" ],
            [ 't' => $wpdb->options,  'pk' => 'option_id', 'cols' => [ 'option_value' ], 'where' => "option_name NOT LIKE '%transient%' AND option_name NOT LIKE 'tugaimco%'" ],
            [ 't' => $wpdb->termmeta, 'pk' => 'meta_id',   'cols' => [ 'meta_value' ], 'where' => '1=1' ],
            [ 't' => $wpdb->term_taxonomy, 'pk' => 'term_taxonomy_id', 'cols' => [ 'description' ], 'where' => '1=1' ],
            [ 't' => $wpdb->comments, 'pk' => 'comment_ID', 'cols' => [ 'comment_content' ], 'max' => [ 65535 ], 'where' => '1=1' ],
            [ 't' => $wpdb->commentmeta, 'pk' => 'meta_id', 'cols' => [ 'meta_value' ], 'where' => '1=1' ],
            [ 't' => $wpdb->usermeta, 'pk' => 'umeta_id',  'cols' => [ 'meta_value' ], 'where' => "meta_key <> 'session_tokens'" ],
        ], $job['xt'] );
    }

    /**
     * Text columns in the tables of other plugins (sliders, SEO, galleries). A table without a single numeric key is only checked
     * ('ro'). Left alone: logs, statistics, caches, queues, and tables of another WordPress in the same database.
     */
    private function other_tables() {
        global $wpdb;
        if ( ! apply_filters( 'tugaimco_other_tables', true ) ) {
            return [];
        }
        $names = [];
        foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SHOW FULL TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ), ARRAY_N ) as $r ) {
            if ( ! isset( $r[1] ) || 'BASE TABLE' === strtoupper( (string) $r[1] ) ) {
                $names[] = (string) $r[0];
            }
        }
        $other = [];
        foreach ( $names as $n ) {
            $p = preg_match( '~^(.+)options$~', $n, $m ) ? $m[1] : '';
            if ( '' !== $p && $p !== $wpdb->prefix && in_array( $p . 'posts', $names, true ) ) {
                $other[] = $p;
            }
        }
        $core = array_diff( array_values( $wpdb->tables( 'all', true ) ), [ $wpdb->links ] );
        $out  = [];
        foreach ( $names as $n ) {
            $short = substr( $n, strlen( $wpdb->prefix ) );
            if ( ! preg_match( '~^[A-Za-z0-9_$-]+$~', $n ) || in_array( $n, $core, true ) || preg_match( '~^\d+_~', $short )
                || preg_match( '~(?:^|_)(?:logs?|logging|404|stats?|statistics|visits?|visitors?|hits|sessions?|cache|queue|actionscheduler|tugaimco)(?:_|$)|^wf[a-z]+$~i', $short ) ) {
                continue;
            }
            foreach ( $other as $p ) {
                if ( 0 === strpos( $n, $p ) ) {
                    continue 2;
                }
            }
            $cols = [];
            $max  = [];
            $pri  = [];
            $int  = false;
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the name comes from SHOW TABLES and consists of safe characters only.
            foreach ( (array) $wpdb->get_results( "SHOW COLUMNS FROM `{$n}`", ARRAY_A ) as $c ) {
                $type = strtolower( (string) ( $c['Type'] ?? '' ) );
                if ( ! preg_match( '~^[A-Za-z0-9_$-]+$~', (string) ( $c['Field'] ?? '' ) ) ) {
                    continue;
                }
                if ( 'PRI' === ( $c['Key'] ?? '' ) ) {
                    $pri[] = $c['Field'];
                    $int   = 1 === preg_match( '~^(?:tiny|small|medium|big)?int~', $type );
                } elseif ( preg_match( '~^(?:var)?char\((\d+)\)|^(tiny|medium|long)?text|^json~', $type, $m ) ) {
                    $cols[] = '`' . $c['Field'] . '`';
                    $max[]  = ! empty( $m[1] ) ? (int) $m[1] : ( 0 === strpos( $type, 'tinytext' ) ? 255 : ( 0 === strpos( $type, 'text' ) ? 65535 : 0 ) );
                }
            }
            if ( $cols ) {
                $ro    = 1 !== count( $pri ) || ! $int;
                $out[] = [ 't' => '`' . $n . '`', 'pk' => $ro ? '' : '`' . $pri[0] . '`', 'cols' => $cols, 'max' => $max, 'where' => '1=1', 'ro' => $ro, 'ext' => true ];
            }
        }
        return $out;
    }

    /** One piece of a table without a numeric key: only looks for links, changes nothing. */
    private function scan_readonly( &$job, $tb ) {
        global $wpdb;
        $sc    = &$job['scan'];
        $like  = [];
        foreach ( $tb['cols'] as $c ) {
            $like[] = $wpdb->prepare( "{$c} LIKE %s", $this->like ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- column name checked in other_tables().
        }
        $conds = implode( ' OR ', $like );
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- names checked in other_tables(), conditions prepared above.
        $rows = $wpdb->get_results( "SELECT " . implode( ', ', $tb['cols'] ) . " FROM {$tb['t']} WHERE {$conds} LIMIT " . (int) $sc['pk'] . ', 20', ARRAY_N );
        if ( null === $rows || $wpdb->last_error ) {
            return false;
        }
        foreach ( $rows as $row ) {
            $sc['pk']++;
            foreach ( $row as $v ) {
                if ( $this->has_residual( (string) $v ) ) {
                    $sc['resid']++;
                    $this->note_linked( $job );
                    $this->note_resid( $job, $tb['t'], 0 );
                }
            }
        }
        return count( $rows );
    }

    /** Zostali v texte odkazy na staré súbory, ktoré náhrada nevie spracovať (iné kódovanie, preskočený riadok…)? */
    private function has_residual( $v ) {
        $this->found = [];
        if ( ! is_string( $v ) || '' === $v || ! $this->map ) {
            return false;
        }
        $d = preg_replace( '~\\\\+/~', '/', $v ); // JSON, and JSON inside JSON
        $d = $this->decode_unicode( is_string( $d ) ? $d : $v );
        // The address can be encoded (%20), also twice (an address inside an address), and written in HTML (&amp;).
        $texts = [ rawurldecode( $d ) ];
        $again = rawurldecode( $texts[0] );
        if ( $again !== $texts[0] ) {
            $texts[] = $again;
        }
        foreach ( $texts as $d ) {
            if ( false !== strpos( $d, '&' ) ) {
                $html = html_entity_decode( $d, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
                if ( $html !== $d ) {
                    $texts[] = $html;
                }
            }
        }
        foreach ( $texts as $d ) {
            $n = preg_match_all( '~' . preg_quote( $this->needle, '~' ) . '/([^\s"\'<>()\\\\,;|?#]+?\.(?:jpe?g|png|webp|gif|tiff?))(?![A-Za-z0-9._%\-])~i', $d, $mm, PREG_OFFSET_CAPTURE );
            if ( false === $n ) {
                $this->found = null; // could not be checked: unknown links
                return true;
            }
            foreach ( $mm[1] as $i => $cand ) {
                if ( isset( $this->map[ $cand[0] ] ) && $this->is_our_link( $d, $mm[0][ $i ][1] ) ) {
                    $this->found[ $cand[0] ] = true;
                }
            }
            // The pattern above ends at a space or a bracket; names that contain one are looked up one by one.
            foreach ( $this->odd as $f ) {
                $link = $this->needle . '/' . $f;
                for ( $at = strpos( $d, $link ); false !== $at; $at = strpos( $d, $link, $at + 1 ) ) {
                    if ( ! preg_match( '~\G[A-Za-z0-9._%\-]~', $d, $next, 0, $at + strlen( $link ) ) && $this->is_our_link( $d, $at ) ) {
                        $this->found[ $f ] = true;
                        break;
                    }
                }
            }
        }
        return (bool) $this->found;
    }

    /** A link to another website is not ours (our files do not touch it). $at = where the folder of uploads starts in the text. */
    private function is_our_link( $text, $at ) {
        $pre = substr( $text, max( 0, $at - 300 ), min( 300, $at ) );
        if ( ! preg_match( '~(?:https?:)?//([^\s/"\'<>?#]+)(?:/[^\s"\'<>]*)?$~', $pre, $m ) ) {
            return true;
        }
        return isset( $this->hosts[ strtolower( preg_replace( '~:\d+$~', '', $m[1] ) ) ] );
    }

    /** Rollback: remember which WebP files something still links to (found by the last has_residual()); they are not deleted. */
    private function note_linked( &$job, $unknown = false ) {
        if ( 'rollback' !== $job['type'] ) {
            return;
        }
        $job['linked'] = (array) ( $job['linked'] ?? [] ) + (array) $this->found;
        if ( $unknown || null === $this->found || count( $job['linked'] ) > 5000 ) {
            $job['linked_all'] = true;
            $job['linked']     = [];
        }
    }

    private function note_resid( &$job, $table, $pk ) {
        $place = str_replace( '`', '', $table ) . ( $pk ? '#' . (int) $pk : '' );
        if ( empty( $job['resid_rows'] ) || ( count( $job['resid_rows'] ) < 8 && ! in_array( $place, $job['resid_rows'], true ) ) ) {
            $job['resid_rows'][] = $place;
        }
    }

    /** A table of another plugin cannot be read (removed meanwhile, damaged): its links are unknown, the job goes on. */
    private function other_table_failed( &$job, $tb ) {
        global $wpdb;
        $wpdb->last_error = '';
        $job['scan']['resid']++;
        $this->found = null;
        $this->note_linked( $job );
        $this->note_resid( $job, $tb['t'], 0 );
        $job['scan']['t']++;
        $job['scan']['pk']  = 0;
        $job['scan']['max'] = 0;
    }

    private function ph_replace( &$job, &$msgs ) {
        global $wpdb;
        $map = $this->opt_get( self::OPT_MAP );
        $map = is_array( $map ) && isset( $map['m'] ) ? $map['m'] : [];
        if ( ! $map && 'rollback' === $job['type'] && $this->count_state( 'restored' ) ) {
            $map = $this->build_reverse_map();
            $this->opt_set( self::OPT_MAP, [ 'm' => $map ] );
            if ( ! $map ) {
                throw new Exception( esc_html( __( 'The reverse link map is empty although restored images exist. New files are NOT deleted. Use a database backup.', 'tugak-image-converter' ) ));
            }
        }
        if ( ! $map ) {
            $job['phase']      = 'merge' === $job['type'] ? 'dids' : ( 'rollback' === $job['type'] ? 'cleanup_new' : 'cleanup' );
            $job['replace_ok'] = true;
            return;
        }
        $this->prepare_replacer( $map );
        $tables = $this->scan_tables( $job );
        $t0     = microtime( true );
        $sc     = &$job['scan'];
        $touched = false;
        do {
            if ( $sc['t'] >= count( $tables ) ) {
                // prechod dokončený
                if ( 0 === $sc['changes'] && 0 === $sc['conflicts'] ) {
                    $job['replace_ok'] = true;
                    $job['residual']   = (int) $sc['resid'];
                    $job['phase']      = 'merge' === $job['type'] ? 'dids' : ( 'rollback' === $job['type'] ? 'files' : ( ( 'finalize' === $job['type'] || 'keep' !== $job['settings']['mode'] ) ? 'files' : 'cleanup' ) );
                    $job['cursor']     = 0;
                    $job['stats']['done'] = 0;
                    $msgs[] = [ __( 'Database link replacement verified (last pass: 0 changes).', 'tugak-image-converter' ), 'ok' ];
                    break;
                }
                if ( $sc['pass'] >= 4 ) {
                    throw new Exception( esc_html( __( 'Link replacement did not stabilize after 4 passes (is someone editing content during the run?). Files were NOT deleted. Try again when nobody is editing.', 'tugak-image-converter' ) ));
                }
                /* translators: 1: number of d, 2: number of changes, 3: number of conflicts. */
                $msgs[] = [ sprintf( __( 'Pass %1$d: %2$d changes, %3$d conflicts. Verification pass…', 'tugak-image-converter' ), $sc['pass'], $sc['changes'], $sc['conflicts'] ), 'ok' ];
                $sc = [ 't' => 0, 'pk' => 0, 'pass' => $sc['pass'] + 1, 'changes' => 0, 'conflicts' => 0, 'max' => 0, 'resid' => 0 ];
                $job['resid_rows'] = [];
                unset( $job['linked'], $job['linked_all'] );
                continue;
            }
            $tb = $tables[ $sc['t'] ];
            if ( ! empty( $tb['ro'] ) ) {
                $n = $this->scan_readonly( $job, $tb );
                if ( false === $n ) {
                    $this->other_table_failed( $job, $tb );
                } elseif ( 0 === $n ) {
                    $sc['t']++;
                    $sc['pk']  = 0;
                    $sc['max'] = 0;
                }
                continue;
            }
            if ( ! $sc['max'] ) {
                // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifiers and SQL fragments are built from $wpdb table names, schema introspection and constants; every value goes through prepare().
                $sc['max'] = (int) $wpdb->get_var( "SELECT MAX({$tb['pk']}) FROM {$tb['t']}" );
            }
            $conds = [];
            $args  = [ $sc['pk'] ];
            $lens  = [];
            foreach ( $tb['cols'] as $c ) {
                $conds[] = "{$c} LIKE %s";
                $args[]  = $this->like;
                $lens[]  = "COALESCE(LENGTH({$c}),0)";
            }
            $from = "FROM {$tb['t']} WHERE {$tb['pk']} > %d AND (" . implode( ' OR ', $conds ) . ") AND ({$tb['where']}) ORDER BY {$tb['pk']} ASC LIMIT " . self::BATCH_ROWS;
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- identifiers and SQL fragments are built from $wpdb table names, schema introspection and constants; every value goes through prepare().
            $lrows = $wpdb->get_results( $wpdb->prepare( "SELECT {$tb['pk']} AS pk, (" . implode( '+', $lens ) . ") AS ln {$from}", $args ), ARRAY_A );
            if ( ( null === $lrows || $wpdb->last_error ) && ! empty( $tb['ext'] ) ) {
                $this->other_table_failed( $job, $tb );
                continue;
            }
            if ( null === $lrows || $wpdb->last_error ) {
                /* translators: %s is the text value after "error". */
                throw new Exception( esc_html( sprintf( __( 'DB read error: %s', 'tugak-image-converter' ), $wpdb->last_error ) ));
            }
            if ( ! $lrows ) {
                $sc['t']++;
                $sc['pk']  = 0;
                $sc['max'] = 0;
                continue;
            }
            // dávka ohraničená objemom dát (pamäť), príliš veľké riadky sa preskočia
            $pks   = [];
            $sum   = 0;
            $capb  = (int) apply_filters( 'tugaimco_batch_bytes', 4 * MB_IN_BYTES );
            $maxrb = (int) apply_filters( 'tugaimco_max_row_bytes', 16 * MB_IN_BYTES );
            foreach ( $lrows as $lr ) {
                $ln = (int) $lr['ln'];
                if ( $ln > $maxrb ) {
                    if ( $pks ) {
                        break; // najprv spracovať, čo je pred ním
                    }
                    $sc['pk'] = (int) $lr['pk'];
                    if ( 1 === (int) $sc['pass'] ) {
                        $job['stats']['rows_skipped']++;
                    }
                    $sc['resid']++;
                    $this->note_linked( $job, true );
                    $this->note_resid( $job, $tb['t'], $lr['pk'] );
                    continue 2;
                }
                if ( $pks && $sum + $ln > $capb ) {
                    break;
                }
                $pks[] = (int) $lr['pk'];
                $sum  += $ln;
            }
            if ( ! $pks ) {
                continue;
            }
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- identifiers and SQL fragments are built from $wpdb table names, schema introspection and constants; every value goes through prepare().
            $rows = $wpdb->get_results( "SELECT {$tb['pk']} AS pk, " . implode( ', ', $tb['cols'] ) . " FROM {$tb['t']} WHERE {$tb['pk']} IN (" . implode( ',', $pks ) . ") ORDER BY {$tb['pk']} ASC", ARRAY_A );
            if ( ( null === $rows || $wpdb->last_error ) && ! empty( $tb['ext'] ) ) {
                $this->other_table_failed( $job, $tb );
                continue;
            }
            if ( null === $rows || $wpdb->last_error ) {
                /* translators: %s is the text value after "error". */
                throw new Exception( esc_html( sprintf( __( 'DB read error: %s', 'tugak-image-converter' ), $wpdb->last_error ) ));
            }
            foreach ( $rows as $row ) {
                $sc['pk'] = (int) $row['pk'];
                foreach ( $tb['cols'] as $ci => $c ) {
                    $old   = $row[ trim( $c, '`' ) ];
                    $flags = [];
                    $new   = $this->xform( $old, $flags );
                    $limit = (int) ( $tb['max'][ $ci ] ?? 0 );
                    if ( $limit && $new !== $old && strlen( $new ) > $limit ) {
                        $flags['skip'] = true; // the database would cut the value off
                    }
                    if ( ! empty( $flags['skip'] ) ) {
                        if ( 1 === (int) $sc['pass'] ) {
                            $job['stats']['rows_skipped']++;
                        }
                        if ( $this->has_residual( $old ) ) {
                            $sc['resid']++;
                            $this->note_linked( $job );
                            $this->note_resid( $job, $tb['t'], $row['pk'] );
                        }
                        continue;
                    }
                    if ( $new === $old ) {
                        if ( $this->has_residual( $old ) ) {
                            $sc['resid']++;
                            $this->note_linked( $job );
                            $this->note_resid( $job, $tb['t'], $row['pk'] );
                        }
                        continue;
                    }
                    // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifiers and SQL fragments are built from $wpdb table names, schema introspection and constants; every value goes through prepare().
                    $aff = $wpdb->query( $wpdb->prepare( "UPDATE {$tb['t']} SET {$c} = %s WHERE {$tb['pk']} = %d AND MD5({$c}) = %s", $new, $row['pk'], md5( $old ) ) );
                    if ( 0 === (int) $aff && false !== $aff ) {
                        // MD5 porovnanie môže zlyhať na starších kódovaniach stĺpca; skontrolovať skutočnú hodnotu
                        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifiers and SQL fragments are built from $wpdb table names, schema introspection and constants; every value goes through prepare().
                        $cur = $wpdb->get_var( $wpdb->prepare( "SELECT {$c} FROM {$tb['t']} WHERE {$tb['pk']} = %d", $row['pk'] ) );
                        if ( $cur === $old ) {
                            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifiers and SQL fragments are built from $wpdb table names, schema introspection and constants; every value goes through prepare().
                            $aff = $wpdb->query( $wpdb->prepare( "UPDATE {$tb['t']} SET {$c} = %s WHERE {$tb['pk']} = %d AND {$c} = %s", $new, $row['pk'], $old ) );
                        }
                    }
                    if ( false === $aff ) {
                        // chyba zápisu (napr. max_allowed_packet): riadok sa preskočí, nikdy nezhodí celú úlohu
                        if ( 1 === (int) $sc['pass'] ) {
                            $job['stats']['rows_skipped']++;
                        }
                        $sc['resid']++;
                        $this->note_linked( $job, ! $this->has_residual( $old ) );
                        $this->note_resid( $job, $tb['t'], $row['pk'] );
                        /* translators: 1: text value after "failed", 2: text value after "s". */
                        $msgs[] = [ sprintf( __( 'DB write failed (%1$s): %2$s – row skipped.', 'tugak-image-converter' ), "{$tb['t']} #{$row['pk']}", $wpdb->last_error ), 'warn' ];
                        $wpdb->last_error = '';
                        continue;
                    }
                    if ( 1 === (int) $aff ) {
                        $sc['changes']++;
                        $job['stats']['rows_changed']++;
                        $touched = true;
                    } else {
                        $sc['conflicts']++;
                    }
                }
            }
            unset( $rows );
        } while ( $this->budget_left( $t0 ) );
        if ( $touched ) {
            wp_cache_flush();
        }
    }

    /* ------------------------------------------------------------------ */
    /* Fáza: cleanup (presun/zmazanie starých súborov)                      */
    /* ------------------------------------------------------------------ */

    private function ph_cleanup( &$job, &$msgs ) {
        if ( empty( $job['replace_ok'] ) ) {
            throw new Exception( esc_html( __( 'Internal safeguard: cleanup without verified URL replacement.', 'tugak-image-converter' ) ));
        }
        $mode = $job['settings']['mode'];
        if ( 'delete' === $mode && $job['stats']['rows_skipped'] > 0 ) {
            $mode = 'backup';
            if ( empty( $job['warned_delete'] ) ) {
                $job['warned_delete'] = true;
                $msgs[] = [ __( 'Some DB rows could not be safely modified, so originals are NOT deleted but moved to the backup.', 'tugak-image-converter' ), 'warn' ];
            }
        }
        if ( ( ! empty( $job['residual'] ) || ! empty( $job['file_resid'] ) ) && 'keep' !== $mode ) {
            $mode = 'keep';
            if ( ! empty( $job['residual'] ) && empty( $job['warned_resid'] ) ) {
                $job['warned_resid'] = true;
                /* translators: 1: number of links, 2: text value after "replaced". */
                $msgs[] = [ sprintf( __( '%1$d links to old files remain in the database that could not be safely replaced (%2$s). Originals are therefore NOT moved or deleted – they stay in place.', 'tugak-image-converter' ), (int) $job['residual'], implode( ', ', (array) ( $job['resid_rows'] ?? [] ) ) ), 'warn' ];
            }
        }
        $t0 = microtime( true );
        do {
            $id = $this->next_with_state( 'finalize' === $job['type'] ? 'kept' : 'converted', $job['cursor'] );
            if ( ! $id ) {
                $job['phase'] = 'done';
                return;
            }
            $job['cursor'] = $id;
            $job['stats']['done']++;
            $bk = get_post_meta( $id, self::META, true );
            if ( ! is_array( $bk ) ) {
                continue;
            }
            $r = $this->cleanup_image( $id, $bk, $mode );
            if ( 'shared' === $r ) {
                /* translators: %d is the attachment ID. */
                $msgs[] = [ sprintf( __( 'ID %d: another media library entry uses the same file, so the original files stay in place.', 'tugak-image-converter' ), $id ), 'warn' ];
            } elseif ( ! $r ) {
                $job['stats']['failed']++;
                /* translators: %d is the number of old. */
                $msgs[] = [ sprintf( __( 'ID %d: old files could not be moved (left in place, the site works).', 'tugak-image-converter' ), $id ), 'err' ];
            } elseif ( 'finalize' === $job['type'] && 'cleaned' === get_post_meta( $id, self::STATE, true ) ) {
                $job['stats']['ok']++;
            }
        } while ( $this->budget_left( $t0 ) );
    }

    /** Returns true (done), false (files could not be moved) or 'shared' (another entry needs the files, recorded as kept). */
    private function cleanup_image( $id, $bk, $mode ) {
        // Pred akýmkoľvek presunom/zmazaním originálov znova overiť, že nový WebP je v poriadku.
        $na = get_post_meta( $id, '_wp_attached_file', true );
        $nf = $this->rel_ok( $na ) ? $this->safe_file( $this->abs_from_rel( $na ) ) : false;
        $vi = $nf ? @getimagesize( $nf ) : false;
        if ( ! $vi || 'image/webp' !== ( $vi['mime'] ?? '' ) || filesize( $nf ) <= 0 ) {
            return false; // originály ostávajú na mieste
        }
        $files = [];
        foreach ( $bk['old_files'] as $rel ) {
            if ( in_array( $rel, $bk['new_files'], true ) ) {
                continue;
            }
            $abs = $this->abs_from_rel( $rel );
            $real = $abs ? $this->safe_file( $abs ) : false;
            if ( $real ) {
                $files[ $rel ] = $real;
            }
        }
        $shared = 'keep' !== $mode && tugaimco_files_used_elsewhere( $id, array_keys( $files ) );
        if ( 'keep' === $mode || $shared ) {
            $bk['files_state'] = 'present';
            $this->set_bk( $id, $bk, 'kept' );
            return $shared ? 'shared' : true;
        }
        if ( 'delete' === $mode ) {
            $okall = true;
            foreach ( $files as $real ) {
                $okall = @unlink( $real ) && $okall;
            }
            if ( $okall ) {
                $this->keep_redirects( $id, $bk ); // staré adresy sa budú presmerovať na WebP
                $this->drop_bk( $id ); // nedá sa vrátiť, záznam netreba
            }
            return $okall;
        }
        // backup: presun (rename) do chráneného priečinka
        $root = $this->backup_root( true );
        $okall = true;
        $moved = [];
        foreach ( $files as $rel => $real ) {
            $dest = $root . '/' . $id . '/' . $rel;
            if ( $this->move_file( $real, $dest ) ) {
                $moved[] = $rel;
            } else {
                $okall = false;
                break;
            }
        }
        if ( ! $okall ) {
            // vrátiť, čo sa presunulo – stav ostáva "converted"
            foreach ( $moved as $rel ) {
                $this->move_file( $root . '/' . $id . '/' . $rel, $this->base_real() . '/' . $rel );
            }
            return false;
        }
        $bk['files_state'] = 'backup';
        $this->keep_redirects( $id, $bk );
        $this->set_bk( $id, $bk, 'cleaned' );
        return true;
    }

    /* ------------------------------------------------------------------ */
    /* Rollback                                                             */
    /* ------------------------------------------------------------------ */

    private function ph_restore( &$job, &$msgs ) {
        $t0  = microtime( true );
        $map = $this->opt_get( self::OPT_MAP );
        $map = is_array( $map ) && isset( $map['m'] ) ? $map['m'] : [];
        do {
            $id = 0;
            foreach ( [ 'converting', 'converted', 'kept', 'cleaned' ] as $st ) {
                $n = $this->next_with_state( $st, $job['cursor'] );
                if ( $n && ( ! $id || $n < $id ) ) {
                    $id = $n;
                }
            }
            if ( ! $id ) {
                $job['phase'] = 'replace';
                $job['scan']  = [ 't' => 0, 'pk' => 0, 'pass' => 1, 'changes' => 0, 'conflicts' => 0, 'max' => 0, 'resid' => 0 ];
                $map = $this->build_reverse_map();
                $this->opt_set( self::OPT_MAP, [ 'm' => $map ] );
                /* translators: %d is the number of files. */
                $msgs[] = [ sprintf( __( 'Files restored. Reverse link replacement in the database (%d files)…', 'tugak-image-converter' ), count( $map ) ), 'ok' ];
                return;
            }
            $job['cursor'] = $id;
            $job['stats']['done']++;
            $bk = get_post_meta( $id, self::META, true );
            if ( ! is_array( $bk ) ) {
                $job['stats']['failed']++;
                continue;
            }
            $r = $this->restore_image( $id, $bk, $map );
            if ( is_string( $r ) ) {
                $job['stats']['failed']++;
                /* translators: 1: attachment ID, 2: file name. */
                $msgs[] = [ sprintf( __( 'ID %1$d: not restored, because another image now uses the file name %2$s. Both images are kept and the original stays in the backup. Delete the other image and roll back again.', 'tugak-image-converter' ), $id, $r ), 'err' ];
            } elseif ( $r ) {
                delete_post_meta( $id, self::REDIR_META ); // pôvodné súbory sú späť, presmerovanie netreba
                $job['stats']['ok']++;
            } else {
                $job['stats']['failed']++;
                /* translators: %d is the number of cannot. */
                $msgs[] = [ sprintf( __( 'ID %d: cannot be restored (original files are missing), left as is.', 'tugak-image-converter' ), $id ), 'err' ];
            }
        } while ( $this->budget_left( $t0 ) );
        $this->opt_set( self::OPT_MAP, [ 'm' => $map ] );
    }

    /** Spätná mapa nový -> starý zo VŠETKÝCH obnovených záznamov (odolné voči pádu/reštartu). */
    private function build_reverse_map() {
        $m = [];
        $c = 0;
        while ( $id = $this->next_with_state( 'restored', $c ) ) {
            $c  = $id;
            $bk = get_post_meta( $id, self::META, true );
            if ( is_array( $bk ) && ! empty( $bk['map'] ) ) {
                foreach ( $bk['map'] as $o => $n ) {
                    if ( ! isset( $m[ $n ] ) ) {
                        $m[ $n ] = $o;
                    }
                }
                // a size added after the original was uploaded exists only as WebP: links to it fall back to the original image
                foreach ( (array) ( $bk['new_files'] ?? [] ) as $n ) {
                    if ( $this->rel_ok( $n ) && ! isset( $m[ $n ] ) && ! in_array( $n, (array) $bk['old_files'], true ) && $this->rel_ok( $bk['old_attached'] ?? '' ) ) {
                        $m[ $n ] = $bk['old_attached'];
                    }
                }
            }
        }
        return $m;
    }

    /** Returns true, false (an original is missing) or the name of a file whose place was taken by another image; then nothing is changed. */
    private function restore_image( $id, $bk, &$rmap ) {
        $state = $bk['state'] ?? '';
        if ( 'converting' === $state ) {
            $this->revert_attachment( $id, $bk );
            $this->drop_bk( $id );
            return true;
        }
        // 1) uistiť sa, že všetky pôvodné súbory existujú
        $root = $this->backup_root();
        $need = [];
        foreach ( $bk['old_files'] as $rel ) {
            $abs = $this->abs_from_rel( $rel );
            if ( ! $abs ) {
                return false;
            }
            // the folder belongs to this image only, so a file in it is its original even when a step ended before the record was updated
            $src    = $root . '/' . $id . '/' . $rel;
            $in_bk  = is_file( $src ) && ! is_link( $src );
            $placed = $this->safe_file( $abs );
            if ( $placed && $in_bk && ( ! $this->same_file( $src, $placed ) || tugaimco_files_used_elsewhere( $id, [ $rel ] ) ) ) {
                return basename( $rel ); // the name was free while the original was in the backup and a newer upload took it
            }
            if ( $placed && ! $in_bk && 'backup' === ( $bk['files_state'] ?? '' ) && tugaimco_files_used_elsewhere( $id, [ $rel ] ) ) {
                // fine only when it is the original of an entry that shares the file with this one and was rolled back first
                $heirs = tugaimco_rollback_heirs( $id, [ $rel ] );
                if ( ! isset( $heirs[ $rel ] ) ) {
                    return false; // the backup copy is lost and this file belongs to another image
                }
                if ( is_file( $root . '/' . $heirs[ $rel ]['id'] . '/' . $rel ) ) {
                    return basename( $rel );
                }
            }
            if ( ! $placed ) {
                if ( $in_bk ) {
                    $need[ $rel ] = $src;
                } elseif ( $rel === $bk['old_attached'] ) {
                    return false; // iné veľkosti mohli chýbať už pôvodne, hlavný súbor musí existovať
                }
            }
        }
        $done = [];
        foreach ( $need as $rel => $src ) {
            if ( file_exists( $this->base_real() . '/' . $rel ) || ! $this->move_file( $src, $this->base_real() . '/' . $rel ) ) {
                foreach ( $done as $r2 => $s2 ) {
                    $this->move_file( $this->base_real() . '/' . $r2, $s2 );
                }
                return false;
            }
            $done[ $rel ] = $src;
        }
        if ( ! $this->safe_file( $this->abs_from_rel( $bk['old_attached'] ) ) ) {
            return false;
        }
        // 2) DB späť + nový -> starý v mape
        foreach ( $bk['map'] as $old => $new ) {
            if ( ! isset( $rmap[ $new ] ) ) {
                $rmap[ $new ] = $old;
            }
        }
        $this->revert_attachment_db_only( $id, $bk );
        $bk['state'] = 'restored';
        $this->set_bk( $id, $bk, 'restored' );
        return true;
    }

    /** DB časť návratu bez mazania nových súborov (tie sa zmažú až po spätnej výmene URL). */
    private function revert_attachment_db_only( $id, $bk ) {
        global $wpdb;
        update_post_meta( $id, '_wp_attached_file', wp_slash( $bk['old_attached'] ) );
        $wpdb->update( $wpdb->posts, [ 'post_mime_type' => $bk['old_mime'] ], [ 'ID' => $id ] );
        clean_post_cache( $id );
        if ( is_array( $bk['old_meta'] ) ) {
            update_post_meta( $id, '_wp_attachment_metadata', wp_slash( $bk['old_meta'] ) );
        } else {
            delete_post_meta( $id, '_wp_attachment_metadata' );
        }
    }

    private function ph_cleanup_new( &$job, &$msgs ) {
        if ( empty( $job['replace_ok'] ) ) {
            throw new Exception( esc_html( __( 'Internal safeguard: deleting new files without verified reverse URL replacement.', 'tugak-image-converter' ) ));
        }
        $t0 = microtime( true );
        do {
            $id = $this->next_with_state( 'restored', $job['cursor'] );
            if ( ! $id ) {
                if ( ! empty( $job['kept_new'] ) ) {
                    $places = array_merge( (array) ( $job['resid_rows'] ?? [] ), (array) ( $job['file_places'] ?? [] ) );
                    /* translators: 1: number of files, 2: list of database rows and files. */
                    $msgs[] = [ sprintf( __( '%1$d WebP files stay on the disk, because some links to them could not be changed (%2$s). Correct the links there; after that the files can be deleted.', 'tugak-image-converter' ), (int) $job['kept_new'], implode( ', ', $places ) ), 'warn' ];
                }
                $job['phase'] = 'done';
                return;
            }
            $job['cursor'] = $id;
            $bk = get_post_meta( $id, self::META, true );
            if ( is_array( $bk ) ) {
                foreach ( $bk['new_files'] as $rel ) {
                    if ( ! empty( $job['linked_all'] ) || isset( $job['linked'][ $rel ] ) ) {
                        $job['kept_new'] = (int) ( $job['kept_new'] ?? 0 ) + 1;
                        continue; // something still links to this file
                    }
                    if ( in_array( $rel, $bk['old_files'], true ) ) {
                        continue;
                    }
                    $abs = $this->abs_from_rel( $rel );
                    if ( $abs ) {
                        $this->del_file( $abs );
                    }
                }
                $this->drop_returned( $id, $bk );
            }
            $this->drop_bk( $id );
        } while ( $this->budget_left( $t0 ) );
    }

    private function same_file( $a, $b ) {
        $sum = filesize( $a ) === filesize( $b ) ? @md5_file( $a ) : false;
        return is_string( $sum ) && @md5_file( $b ) === $sum; // a file that cannot be read is never "the same"
    }

    /** After a rollback: removes the backup folder of an image, but never a file that is not back in its place. */
    private function drop_returned( $id, $bk ) {
        $dir = $this->backup_root() . '/' . (int) $id;
        foreach ( $bk['old_files'] as $rel ) {
            $abs    = $this->abs_from_rel( $rel );
            $placed = $abs ? $this->safe_file( $abs ) : false;
            $src    = $dir . '/' . $rel;
            if ( $placed && is_file( $src ) && ! is_link( $src ) && $this->same_file( $src, $placed ) ) {
                @unlink( $src );
            }
        }
        tugaimco_remove_empty_dirs( $dir );
    }

    private function rm_tree( $dir ) {
        $root = $this->backup_root();
        if ( ! is_dir( $dir ) || is_link( $dir ) || 0 !== strpos( wp_normalize_path( $dir ), $root . '/' ) ) {
            return;
        }
        $it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
        foreach ( $it as $f ) {
            if ( $f->isLink() || $f->isFile() ) {
                @unlink( $f->getPathname() );
            } else {
                @rmdir( $f->getPathname() );
            }
        }
        @rmdir( $dir );
    }

    /* ------------------------------------------------------------------ */
    /* Purge záloh                                                          */
    /* ------------------------------------------------------------------ */

    private function ph_purge( &$job, &$msgs ) {
        $t0 = microtime( true );
        do {
            $id = $this->next_with_state( 'cleaned', $job['cursor'] );
            if ( ! $id ) {
                $root = $this->backup_root();
                @rmdir( $root ); // iba ak je prázdny (nechá .htaccess/index.php -> rmdir zlyhá, a to je v poriadku)
                $job['phase'] = 'done';
                return;
            }
            $job['cursor'] = $id;
            $job['stats']['done']++;
            $this->rm_tree( $this->backup_root() . '/' . $id );
            $pbk = get_post_meta( $id, self::META, true );
            if ( is_array( $pbk ) && ! metadata_exists( 'post', $id, self::REDIR_META ) ) {
                $this->keep_redirects( $id, $pbk ); // zálohy sa zmažú, presmerovania ostávajú
            }
            $this->drop_bk( $id );
            $job['stats']['ok']++;
        } while ( $this->budget_left( $t0 ) );
    }
}

new TUGAIMCO_Converter();
new TUGAIMCO_Backup();

} // class_exists guard
