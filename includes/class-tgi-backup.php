<?php
/**
 * Tugak Image Converter – záloha pôvodných JPG/PNG do ZIP-u a stiahnutie databázy.
 *
 * Databáza sa na server nikdy neukladá: posiela sa rovno do prehliadača administrátora.
 * Zásady: čítajúca operácia (nič v DB ani v uploads sa nemení), server-driven job po dávkach,
 * časový rozpočet na krok, zámok, obnoviteľné po páde, ZIP vzniká ako .part a premenuje sa až po overení.
 * Sťahovanie: iba manage_options + nonce, cesta sa nikdy neberie zo vstupu (iba ID z registra).
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- bulk maintenance of media links runs one bounded step per request on custom queries; results must be current, so caching does not apply.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.rename_rename, WordPress.WP.AlternativeFunctions.unlink_unlink -- large backup and ZIP files are written and moved in small resumable steps inside the plugin's own folder in uploads; WP_Filesystem cannot stream, append or move atomically.

if ( ! class_exists( 'TUGAIMCO_Backup', false ) ) {

class TUGAIMCO_Backup {

    const OPT_DIR  = 'tugaimco_export_dir';
    const OPT_REG  = 'tugaimco_exports';
    const OPT_JOB  = 'tugaimco_bkjob';
    const LOCK     = 'tugaimco_lock_bk';
    const BUDGET   = 3.0;
    const ZIP_BYTES = 50331648; // 48 MB na krok
    const PART_BYTES = 262144000; // predvolene 250 MB na jeden ZIP (nastaviteľné; bez ZIP64 musí zostať pod 4 GiB)
    const ID_RE = '~^[a-f0-9]{32}$~';
    /**
     * Options that describe work running on this server, not the site itself, so a database dump leaves them out.
     * Everything else the plugin stores (settings, backup and export folders, the registry of ZIP backups, the link
     * map, redirects) stays in: a restore must not leave the plugin unable to find its own backups.
     */
    const SKIP_OPTS = [
        'tugaimco_job', 'tugaimco_bkjob', 'tugaimco_urlmap', 'tugaimco_migrated', 'tugaimco_dbclean', 'tugaimco_db_downloaded',
        'tugaimco_lock_start', 'tugaimco_lock_step', 'tugaimco_lock_bk',
        'tugaimco_lock_start.lock', 'tugaimco_lock_step.lock', 'tugaimco_lock_bk.lock',
    ];

    public function __construct() {
        foreach ( [ 'info', 'start', 'step', 'cancel', 'delete', 'setname' ] as $a ) {
            add_action( 'wp_ajax_tugaimco_bk_' . $a, [ $this, 'ajax_' . $a ] );
        }
        add_action( 'wp_ajax_tugaimco_bk_download', [ $this, 'ajax_download' ] );
        add_action( 'wp_ajax_tugaimco_bk_db', [ $this, 'ajax_database' ] );
        add_action( 'admin_init', [ $this, 'remove_stored_dumps' ] );
    }

    /**
     * Versions up to 2.6.x wrote the database export to disk while a backup was running. Removes such leftovers and
     * the unfinished job. Finished backups are the administrator's files and are left alone.
     *
     * The one-time flag is stored only when nothing is left behind: if a file cannot be deleted (permissions, or a job
     * of the old version that is still writing), the cleanup is tried again on the next admin request.
     */
    public function remove_stored_dumps() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return; // the cleanup writes to disk, so only an administrator's request may run it
        }
        if ( '1' === get_option( 'tugaimco_dbclean' ) ) {
            return;
        }
        $base = $this->base();
        if ( ! $base ) {
            return; // uploads not readable right now: never claim the work is done
        }
        // both folder layouts, configured or not: tgi-exports-* (up to 2.6.1) and tugak-image-converter/exports-* (2.6.2+)
        $dirs = array_merge(
            (array) glob( $base . '/tgi-exports-*', GLOB_ONLYDIR ),
            (array) glob( $base . '/tugak-image-converter/exports-*', GLOB_ONLYDIR )
        );
        $left = 0;
        foreach ( array_unique( $dirs ) as $dir ) {
            foreach ( (array) glob( $dir . '/work-*/db.sql' ) as $file ) {
                if ( ! @unlink( $file ) && is_file( $file ) ) {
                    $left++;
                }
            }
        }
        $job = $this->job();
        if ( $job && isset( $job['phase'] ) && 'db' === $job['phase'] ) {
            $this->rm_tree( $this->work( $job ) );
            if ( is_dir( $this->work( $job ) ) ) {
                $left++;
            }
            delete_option( self::OPT_JOB );
        }
        if ( 0 === $left ) {
            update_option( 'tugaimco_dbclean', '1', 'no' );
        }
    }

    /* ---------------- pomocné ---------------- */

    private function auth() {
        check_ajax_referer( 'tugaimco_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'msg' => __( 'Insufficient permissions.', 'tugak-image-converter' ) ], 403 );
        }
        if ( is_multisite() && ! is_super_admin() ) {
            wp_send_json_error( [ 'msg' => __( 'Insufficient permissions.', 'tugak-image-converter' ) ], 403 );
        }
        if ( function_exists( 'tugaimco_load_textdomain' ) ) {
            tugaimco_load_textdomain();
        }
    }

    /** Zápis s kontrolou (plný disk nesmie ticho skrátiť súbor). */
    /** Reads a sanitized POST value (called only after auth(), which verifies the nonce and the capability). */
    private function post_str( $key ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is verified in auth() before any handler reads input.
        return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) ) : '';
    }

    /** Reads a sanitized GET value (the download handler verifies the nonce in auth() first). */
    private function get_str( $key ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce is verified in auth() before any handler reads input.
        return isset( $_GET[ $key ] ) && is_scalar( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ $key ] ) ) : '';
    }

    private function fw( $fh, $data ) {
        $len = strlen( $data );
        $w   = @fwrite( $fh, $data );
        if ( false === $w || $w < $len ) {
            throw new Exception( esc_html( __( 'Writing to disk failed (disk full?).', 'tugak-image-converter' ) ));
        }
    }

    private function part_limit() {
        return (int) apply_filters( 'tugaimco_backup_part_bytes', (int) tugaimco_settings()['part_mb'] * MB_IN_BYTES );
    }

    private function budget() {
        return (float) apply_filters( 'tugaimco_backup_budget', (float) tugaimco_intensity()['budget'] );
    }

    private function bk_active() {
        $j = $this->job();
        return $j && time() - (int) $j['updated'] < 600;
    }

    /** Otvorí pracovný súbor, odreže všetko za posledným uloženým stavom (návrat po páde) a nastaví na koniec. */
    private function open_trunc( $path, $size ) {
        $fh = fopen( $path, 'c+b' );
        if ( ! $fh ) {
            throw new Exception( esc_html( __( 'Cannot write to the temporary backup file.', 'tugak-image-converter' ) ));
        }
        ftruncate( $fh, (int) $size );
        fseek( $fh, (int) $size );
        return $fh;
    }

    private function base() {
        $u  = wp_upload_dir( null, false );
        $rp = realpath( $u['basedir'] );
        return $rp ? rtrim( wp_normalize_path( $rp ), '/' ) : '';
    }

    public function dir_name() {
        $n = (string) get_option( self::OPT_DIR, '' );
        return preg_match( '~^(?:tugak-image-converter/exports|tgi-exports)-[a-z0-9-]{8,64}$~', $n ) ? $n : '';
    }

    public function dir_path( $create = false ) {
        $base = $this->base();
        if ( ! $base ) {
            return '';
        }
        $name = $this->dir_name();
        if ( ! $name ) {
            if ( ! $create ) {
                return '';
            }
            add_option( self::OPT_DIR, 'tugak-image-converter/exports-' . strtolower( wp_generate_password( 16, false, false ) ), '', 'no' );
            wp_cache_delete( self::OPT_DIR, 'options' );
            $name = $this->dir_name();
        }
        $path = $base . '/' . $name;
        if ( $create ) {
            if ( ! is_dir( $path ) ) {
                wp_mkdir_p( $path );
            }
            tugaimco_protect_dir( $base . '/tugak-image-converter', false );
            tugaimco_protect_dir( $path );
        }
        return $path;
    }

    private function lock( $ttl ) {
        global $wpdb;
        $opt = self::LOCK . '.lock';
        if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `{$wpdb->options}` (`option_name`,`option_value`,`autoload`) VALUES (%s,%s,'no')", $opt, (string) time() ) ) ) {
            return true;
        }
        $cur = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s", $opt ) );
        if ( $cur && $cur > time() - $ttl ) {
            return false;
        }
        return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE `{$wpdb->options}` SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) time(), $opt, (string) $cur ) );
    }

    private function unlock() {
        global $wpdb;
        $wpdb->query( $wpdb->prepare( "DELETE FROM `{$wpdb->options}` WHERE option_name = %s", self::LOCK . '.lock' ) );
    }

    private function job() {
        $j = get_option( self::OPT_JOB );
        return is_array( $j ) ? $j : null;
    }

    private function save_job( $j ) {
        $j['updated'] = time();
        update_option( self::OPT_JOB, $j, 'no' );
    }

    private function registry() {
        $r = get_option( self::OPT_REG, [] );
        return is_array( $r ) ? $r : [];
    }

    private function clean_registry() {
        $reg = $this->registry();
        $dir = $this->dir_path();
        $out = [];
        foreach ( $reg as $id => $e ) {
            if ( ! $dir || ! preg_match( self::ID_RE, (string) $id ) || empty( $e['parts'] ) || ! is_array( $e['parts'] ) ) {
                continue;
            }
            $size = 0;
            $ok   = true;
            foreach ( $e['parts'] as $pf ) {
                if ( ! is_string( $pf ) || ! preg_match( '~^tugak-backup-[A-Za-z0-9\-]+\.zip$~', $pf ) || ! is_file( $dir . '/' . $pf ) || is_link( $dir . '/' . $pf ) ) {
                    $ok = false;
                    break;
                }
                $size += (int) filesize( $dir . '/' . $pf );
            }
            if ( $ok ) {
                $e['size'] = $size;
                $out[ $id ] = $e;
            }
        }
        if ( $out !== $reg ) {
            update_option( self::OPT_REG, $out, 'no' );
        }
        return $out;
    }

    private function work( $job ) {
        return $this->dir_path() . '/work-' . preg_replace( '~[^A-Za-z0-9]~', '', $job['id'] );
    }

    private function rm_tree( $dir ) {
        if ( ! is_dir( $dir ) || is_link( $dir ) ) {
            return;
        }
        foreach ( (array) scandir( $dir ) as $f ) {
            if ( '.' === $f || '..' === $f ) {
                continue;
            }
            $p = $dir . '/' . $f;
            if ( is_dir( $p ) && ! is_link( $p ) ) {
                $this->rm_tree( $p );
            } else {
                @unlink( $p );
            }
        }
        @rmdir( $dir );
    }

    private function esc( $v ) {
        global $wpdb;
        if ( null === $v ) {
            return 'NULL';
        }
        return "'" . $wpdb->remove_placeholder_escape( esc_sql( (string) $v ) ) . "'";
    }

    private function qid( $name ) {
        return '`' . str_replace( '`', '``', $name ) . '`';
    }

    /* ---------------- AJAX ---------------- */

    public function ajax_info() {
        $this->auth();
        global $wpdb;
        $est = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='attachment' AND post_mime_type IN ('image/jpeg','image/png')" );
        $job = $this->job();
        $list = [];
        foreach ( $this->clean_registry() as $id => $e ) {
            $list[] = [ 'id' => $id, 'created' => (int) $e['created'], 'size' => (int) $e['size'], 'files' => (int) $e['files'], 'dbonly' => ! empty( $e['dbonly'] ), 'hasdb' => empty( $e['nodb'] ), 'parts' => count( $e['parts'] ), 'psizes' => array_map( function ( $pf ) { return (int) @filesize( $this->dir_path() . '/' . $pf ); }, array_values( $e['parts'] ) ) ];
        }
        usort( $list, function ( $a, $b ) { return $b['created'] <=> $a['created']; } );
        $name = $this->dir_name();
        wp_send_json_success( [
            'estimate' => $est,
            'exports'  => $list,
            'dir'      => $this->base() . '/' . ( $name ? $name : '(tugak-image-converter/exports-…)' ),
            'dir_exists' => (bool) $name,
            'job'      => $job && time() - (int) $job['updated'] < 3600 ? [ 'id' => $job['id'], 'phase' => $job['phase'] ] : null,
        ] );
    }

    /** Tabuľky tejto inštalácie: iba základné tabuľky (nie views); na single-site bez tabuliek iných inštalácií so zhodným prefixom. */
    private function site_tables() {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare( 'SHOW FULL TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ), ARRAY_N );
        $out  = [];
        foreach ( (array) $rows as $r ) {
            if ( isset( $r[1] ) && 'BASE TABLE' !== strtoupper( (string) $r[1] ) ) {
                continue;
            }
            if ( ! is_multisite() && preg_match( '~^' . preg_quote( $wpdb->prefix, '~' ) . '\d+_~', $r[0] ) ) {
                continue;
            }
            $out[] = $r[0];
        }
        return $out;
    }

    public function ajax_start() {
        $this->auth();
        if ( ! class_exists( 'ZipArchive' ) ) {
            wp_send_json_error( [ 'msg' => __( 'The PHP ZipArchive (zip) extension is missing on the server.', 'tugak-image-converter' ) ] );
        }
        if ( ! $this->base() ) {
            wp_send_json_error( [ 'msg' => __( 'The uploads folder is not available.', 'tugak-image-converter' ) ] );
        }
        $main = get_option( 'tugaimco_job' );
        if ( is_array( $main ) && time() - (int) ( $main['updated'] ?? 0 ) < 600 ) {
            wp_send_json_error( [ 'msg' => __( 'An image conversion is running. Start the backup when it finishes (or pause it first).', 'tugak-image-converter' ) ] );
        }
        if ( ! $this->lock( 300 ) ) {
            wp_send_json_error( [ 'msg' => __( 'Another backup is starting right now.', 'tugak-image-converter' ) ] );
        }
        $old = $this->job();
        if ( $old && time() - (int) $old['updated'] < 600 ) {
            $this->unlock();
            wp_send_json_error( [ 'msg' => __( 'A backup is already running or unfinished (use “Resume” or “Cancel backup”).', 'tugak-image-converter' ) ] );
        }
        if ( $old ) {
            $this->rm_tree( $this->work( $old ) );
        }
        $dir = $this->dir_path( true );
        if ( ! $dir || ! is_dir( $dir ) || ! wp_is_writable( $dir ) ) {
            $this->unlock();
            wp_send_json_error( [ 'msg' => __( 'The backup folder is not writable.', 'tugak-image-converter' ) ] );
        }
        $free = function_exists( 'disk_free_space' ) ? @disk_free_space( $dir ) : false;
        if ( false !== $free && $free < 200 * MB_IN_BYTES ) {
            $this->unlock();
            wp_send_json_error( [ 'msg' => __( 'Not enough free disk space.', 'tugak-image-converter' ) ] );
        }
        $job    = [
            'id'      => bin2hex( random_bytes( 10 ) ),
            'phase'   => 'list',
            'lstsize' => 0,
            'dirs'    => [ '' ],
            'files'   => 0,
            'bytes'   => 0,
            'skipped' => 0,
            'off'     => 0,
            'added'   => 0,
            'zipped'  => 0,
            'part'    => 1,
            'parts'   => [],
            'started' => time(),
        ];
        wp_mkdir_p( $this->work( $job ) );
        $this->save_job( $job );
        $this->unlock();
        wp_send_json_success( [ 'job_id' => $job['id'], 'phase' => 'list' ] );
    }

    public function ajax_step() {
        $this->auth();
        $job = $this->job();
        if ( ! $job || ! hash_equals( (string) $job['id'], $this->post_str( 'job_id' ) ) ) {
            wp_send_json_error( [ 'msg' => __( 'The job does not exist or was cancelled.', 'tugak-image-converter' ), 'gone' => true ] );
        }
        @ignore_user_abort( true );
        if ( function_exists( 'set_time_limit' ) ) {
            // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a long-running, resumable step needs a longer time limit than the default.
            @set_time_limit( 90 );
        }
        if ( ! $this->lock( 150 ) ) {
            wp_send_json_success( [ 'busy' => true, 'delay_ms' => 2000, 'msgs' => [], 'phase' => $job['phase'], 'pct' => $this->pct( $job ) ] );
        }
        $t0   = microtime( true );
        $msgs = [];
        $done = false;
        $res  = null;
        try {
            wp_raise_memory_limit( 'admin' );
            switch ( $job['phase'] ) {
                case 'list':   $this->ph_list( $job, $msgs ); break;
                case 'files':  $this->ph_files( $job, $msgs ); break;
                case 'finish': $res = $this->ph_finish( $job, $msgs ); $done = true; break;
                default:       throw new Exception( esc_html( __( 'Unknown backup phase.', 'tugak-image-converter' ) ));
            }
            if ( $done ) {
                delete_option( self::OPT_JOB );
            } else {
                $this->save_job( $job );
            }
        } catch ( Throwable $e ) {
            $this->unlock();
            /* translators: %s is the text value after "Error". */
            wp_send_json_error( [ 'msg' => sprintf( __( 'Error: %s (the backup is paused, you can resume or cancel it)', 'tugak-image-converter' ), tugaimco_exc_msg( $e ) ) ] );
        }
        $this->unlock();
        wp_send_json_success( [
            'done'     => $done,
            'phase'    => $job['phase'],
            'pct'      => $done ? 100 : $this->pct( $job ),
            'msgs'     => $msgs,
            'delay_ms' => (int) min( 8000, max( (int) tugaimco_intensity()['min_ms'], ( microtime( true ) - $t0 ) * 1000 * (float) tugaimco_intensity()['factor'] ) ),
            'live'     => [
                'cur'   => isset( $job['cur'] ) ? (string) $job['cur'] : '',
                'added' => (int) $job['added'],
                'files' => (int) $job['files'],
                'mb'    => isset( $job['step_mb'] ) ? (float) $job['step_mb'] : 0,
                'ms'    => (int) round( ( microtime( true ) - $t0 ) * 1000 ),
            ],
            'result'   => $res,
        ] );
    }

    /** Zmena názvu priečinka exportov: len keď neexistuje žiadna záloha a nič nebeží. Pridá sa vždy náhodná prípona. */
    public function ajax_setname() {
        $this->auth();
        $raw  = '' !== $this->post_str( 'name' ) ? strtolower( trim( $this->post_str( 'name' ) ) ) : '';
        $cust = '';
        if ( '' !== $raw ) {
            if ( ! preg_match( '~^[a-z0-9][a-z0-9-]{1,22}[a-z0-9]$~', $raw ) || false !== strpos( $raw, '--' ) ) {
                wp_send_json_error( [ 'msg' => __( 'Invalid name (3–24 characters: a-z, 0-9, hyphen).', 'tugak-image-converter' ) ] );
            }
            $cust = $raw . '-';
        }
        if ( $this->bk_active() || $this->clean_registry() ) {
            wp_send_json_error( [ 'msg' => __( 'The name can only be changed when no backup exists and nothing is running.', 'tugak-image-converter' ) ] );
        }
        $new = 'tugak-image-converter/exports-' . $cust . strtolower( wp_generate_password( 12, false, false ) );
        $old = $this->dir_name();
        $base = $this->base();
        if ( ! $base ) {
            wp_send_json_error( [ 'msg' => __( 'The uploads folder is not available.', 'tugak-image-converter' ) ] );
        }
        wp_mkdir_p( $base . '/tugak-image-converter' );
        tugaimco_protect_dir( $base . '/tugak-image-converter', false );
        if ( $old && is_dir( $base . '/' . $old ) && ! @rename( $base . '/' . $old, $base . '/' . $new ) ) {
            wp_send_json_error( [ 'msg' => __( 'The folder could not be renamed.', 'tugak-image-converter' ) ] );
        }
        update_option( self::OPT_DIR, $new, 'no' );
        wp_send_json_success( [ 'dir' => $base . '/' . $new ] );
    }

    public function ajax_cancel() {
        $this->auth();
        $got = false;
        for ( $i = 0; $i < 8 && ! $got; $i++ ) { // počká na dobeh bežiaceho kroku (max ~8 s)
            $got = $this->lock( 150 );
            if ( ! $got ) {
                sleep( 1 );
            }
        }
        if ( ! $got ) {
            wp_send_json_error( [ 'msg' => __( 'A job step is running right now. Wait a few seconds and try again.', 'tugak-image-converter' ) ] );
        }
        $job = $this->job();
        if ( $job ) {
            $this->rm_tree( $this->work( $job ) );
        }
        delete_option( self::OPT_JOB );
        $this->unlock();
        wp_send_json_success( [ 'msg' => __( 'The backup was cancelled, temporary files deleted.', 'tugak-image-converter' ) ] );
    }

    public function ajax_delete() {
        $this->auth();
        $id  = $this->post_str( 'id' );
        $reg = $this->clean_registry();
        if ( ! preg_match( self::ID_RE, $id ) || ! isset( $reg[ $id ] ) ) {
            wp_send_json_error( [ 'msg' => __( 'Backup not found.', 'tugak-image-converter' ) ] );
        }
        $dir = $this->dir_path();
        foreach ( $reg[ $id ]['parts'] as $pf ) {
            $file = $dir . '/' . $pf;
            if ( is_file( $file ) && ! is_link( $file ) ) {
                @unlink( $file );
            }
        }
        unset( $reg[ $id ] );
        update_option( self::OPT_REG, $reg, 'no' );
        wp_send_json_success( [ 'msg' => __( 'The backup was deleted from the server.', 'tugak-image-converter' ) ] );
    }

    public function ajax_download() {
        // GET: nonce + oprávnenie; súbor sa určí iba podľa ID z registra a čísla časti
        check_ajax_referer( 'tugaimco_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) || ( is_multisite() && ! is_super_admin() ) ) {
            wp_die( 'Forbidden', 403 );
        }
        $id   = $this->get_str( 'id' );
        $part = isset( $_GET['part'] ) ? (int) $_GET['part'] : 0;
        $reg  = $this->clean_registry();
        if ( ! preg_match( self::ID_RE, $id ) || ! isset( $reg[ $id ] ) || ! isset( $reg[ $id ]['parts'][ $part ] ) ) {
            wp_die( 'Not found', 404 );
        }
        $dir  = $this->dir_path();
        $name = $reg[ $id ]['parts'][ $part ];
        $file = $dir . '/' . $name;
        $real = realpath( $file );
        if ( ! $real || is_link( $file ) || 0 !== strpos( wp_normalize_path( $real ), wp_normalize_path( realpath( $dir ) ) . '/' ) ) {
            wp_die( 'Not found', 404 );
        }
        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a long-running, resumable step needs a longer time limit than the default.
        @set_time_limit( 0 );
        while ( ob_get_level() ) {
            @ob_end_clean();
        }
        $size = filesize( $real );
        nocache_headers();
        header( 'Content-Type: application/zip' );
        header( 'Content-Disposition: attachment; filename="' . $name . '"' );
        header( 'Content-Length: ' . $size );
        header( 'X-Content-Type-Options: nosniff' );
        $fh = fopen( $real, 'rb' );
        if ( $fh ) {
            while ( ! feof( $fh ) && 0 === connection_aborted() ) {
                echo fread( $fh, 1048576 ); // phpcs:ignore WordPress.Security.EscapeOutput
                flush();
            }
            fclose( $fh );
        }
        exit;
    }

    private function pct( $job ) {
        switch ( $job['phase'] ) {
            case 'list':   return 5;
            case 'files':  return 5 + ( $job['files'] ? (int) floor( 90 * min( 1, $job['added'] / $job['files'] ) ) : 90 );
            default:       return 97;
        }
    }

    /* ---------------- databáza: iba stiahnutie, nikdy na disk ---------------- */

    /** Sends a compressed SQL dump of this site's tables straight to the browser. Nothing is written on the server. */
    public function ajax_database() {
        check_ajax_referer( 'tugaimco_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) || ( is_multisite() && ! is_super_admin() ) ) {
            wp_die( 'Forbidden', 403 );
        }
        if ( function_exists( 'tugaimco_load_textdomain' ) ) {
            tugaimco_load_textdomain();
        }
        $main = get_option( 'tugaimco_job' );
        if ( is_array( $main ) && time() - (int) ( $main['updated'] ?? 0 ) < 600 ) {
            wp_die( esc_html__( 'An image conversion is running. Start the backup when it finishes (or pause it first).', 'tugak-image-converter' ), 409 );
        }
        $tables = $this->site_tables();
        if ( ! $tables ) {
            wp_die( esc_html__( 'No database tables found.', 'tugak-image-converter' ), 500 );
        }
        // Without gzip a dump cut off halfway would look like a finished one, so none is sent.
        $zip = function_exists( 'deflate_init' ) ? deflate_init( ZLIB_ENCODING_GZIP ) : false;
        if ( ! $zip ) {
            wp_die( esc_html__( 'The PHP extension zlib is missing on the server, so the database cannot be downloaded safely. Use the backup from your hosting.', 'tugak-image-converter' ), 500 );
        }
        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a large download needs a longer time limit than the default.
        @set_time_limit( 0 );
        wp_raise_memory_limit( 'admin' );
        global $wpdb;
        $wpdb->hide_errors(); // an error text printed by WP_DEBUG must not end up inside the file
        $bad = $this->unreadable_table( $tables );
        if ( '' !== $bad ) {
            /* translators: %s: name of a database table */
            wp_die( esc_html( sprintf( __( 'The database was not downloaded: the table %s cannot be read. Repair it or use the backup from your hosting.', 'tugak-image-converter' ), $bad ) ), 500 );
        }
        while ( ob_get_level() ) {
            @ob_end_clean();
        }
        // gzip is a safety net too: the stream is closed only after the last table, so a download cut off by the server
        // or by a table that stopped being readable fails to unpack instead of passing for a complete backup.
        $name = 'tugak-database-' . gmdate( 'Ymd-His' ) . '.sql.gz';
        nocache_headers();
        header( 'Content-Type: application/gzip' );
        header( 'Content-Disposition: attachment; filename="' . $name . '"' );
        header( 'X-Content-Type-Options: nosniff' );
        $emit = function ( $sql, $last = false ) use ( $zip ) {
            echo deflate_add( $zip, $sql, $last ? ZLIB_FINISH : ZLIB_NO_FLUSH ); // phpcs:ignore WordPress.Security.EscapeOutput -- a file download, not HTML
            flush();
        };
        if ( $this->dump_database( $tables, $emit ) && 0 === connection_aborted() ) {
            update_option( 'tugaimco_db_downloaded', time(), 'no' );
        }
        exit;
    }

    /** The first table whose structure or rows cannot be read, '' when all can. Asked before the download starts, while an error can still be shown. */
    private function unreadable_table( $tables ) {
        global $wpdb;
        foreach ( $tables as $t ) {
            $q = $this->qid( $t );
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifiers come from SHOW TABLES and are quoted.
            $create = $wpdb->get_row( "SHOW CREATE TABLE {$q}", ARRAY_N );
            if ( empty( $create[1] ) || $wpdb->last_error ) {
                return $t;
            }
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifiers come from SHOW TABLES and are quoted.
            $wpdb->get_results( "SELECT * FROM {$q} LIMIT 1", ARRAY_A );
            if ( $wpdb->last_error ) {
                return $t;
            }
        }
        return '';
    }

    /**
     * Writes the dump through $emit, one bounded batch of rows at a time; only the very last call closes the stream.
     * Returns false when a table could not be read: the stream then stays open on purpose, so the file does not unpack.
     */
    private function dump_database( $tables, $emit ) {
        global $wpdb;
        $cs = preg_match( '~^[a-z0-9_]+$~i', (string) $wpdb->charset ) ? $wpdb->charset : 'utf8mb4';
        $emit( "-- Tugak Image Converter DB backup\n-- Site: " . home_url() . "\n-- Date: " . gmdate( 'c' ) . " UTC\n\nSET NAMES {$cs};\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n" );
        // One consistent read view for the whole dump: the site may keep writing while the tables are paged through,
        // and OFFSET paging over a changing table would skip or duplicate rows. Read-only; closed by COMMIT below
        // (or by MySQL when the request ends).
        $wpdb->query( 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
        $wpdb->query( 'START TRANSACTION WITH CONSISTENT SNAPSHOT' );
        foreach ( $tables as $t ) {
            $q = $this->qid( $t );
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifiers come from SHOW TABLES and are quoted.
            $create = $wpdb->get_row( "SHOW CREATE TABLE {$q}", ARRAY_N );
            if ( ! $create || empty( $create[1] ) ) {
                $wpdb->query( 'COMMIT' );
                return false;
            }
            $emit( "DROP TABLE IF EXISTS {$q};\n" . $create[1] . ";\n\n" );
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifiers come from SHOW TABLES and are quoted.
            $cols = $wpdb->get_results( "SHOW COLUMNS FROM {$q}", ARRAY_A );
            if ( ! $cols ) {
                $wpdb->query( 'COMMIT' );
                return false;
            }
            $pk   = [];
            $all  = [];
            $int  = null;
            foreach ( $cols as $c ) {
                $all[] = $c['Field'];
                if ( isset( $c['Key'] ) && 'PRI' === $c['Key'] ) {
                    $pk[] = $c['Field'];
                    if ( preg_match( '~int~i', (string) $c['Type'] ) ) {
                        $int = $c['Field'];
                    }
                }
            }
            $int   = 1 === count( $pk ) ? $int : null;
            $order = implode( ',', array_map( [ $this, 'qid' ], $pk ? $pk : $all ) ); // deterministic order for OFFSET paging
            $where = '';
            if ( $t === $wpdb->options ) {
                // The plugin's own settings, folders and records stay (a restore must not leave it unable to find them);
                // only work running on this server is left out.
                $skip  = array_map( function ( $n ) { return "'" . esc_sql( $n ) . "'"; }, self::SKIP_OPTS );
                $where = ' AND `option_name` NOT IN (' . implode( ',', $skip ) . ')';
            }
            $last  = null; // no lower bound on the first page: a row with primary key 0 must not be skipped
            $off   = 0;
            while ( true ) {
                // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- identifiers and constants only; values go through prepare().
                if ( $int ) {
                    $iq  = $this->qid( $int );
                    $sql = null === $last
                        ? "SELECT * FROM {$q} WHERE 1=1{$where} ORDER BY {$iq} ASC LIMIT 100"
                        : $wpdb->prepare( "SELECT * FROM {$q} WHERE {$iq} > %d{$where} ORDER BY {$iq} ASC LIMIT 100", $last );
                    $rows = $wpdb->get_results( $sql, ARRAY_A );
                } else {
                    $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$q} WHERE 1=1{$where} ORDER BY {$order} LIMIT 100 OFFSET %d", $off ), ARRAY_A );
                }
                // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
                if ( null === $rows || $wpdb->last_error ) {
                    $wpdb->query( 'COMMIT' );
                    return false;
                }
                if ( ! $rows ) {
                    break;
                }
                $head  = "INSERT INTO {$q} (" . implode( ',', array_map( [ $this, 'qid' ], array_keys( $rows[0] ) ) ) . ") VALUES\n";
                $vals  = [];
                $bytes = 0;
                foreach ( $rows as $r ) {
                    $v      = '(' . implode( ',', array_map( [ $this, 'esc' ], array_values( $r ) ) ) . ')';
                    $vals[] = $v;
                    $bytes += strlen( $v );
                    $off++;
                    if ( $int ) {
                        $last = $r[ $int ];
                    }
                    if ( $bytes > 1048576 ) { // one statement stays around 1 MB (max_allowed_packet on restore)
                        $emit( $head . implode( ",\n", $vals ) . ";\n" );
                        $vals  = [];
                        $bytes = 0;
                    }
                }
                if ( $vals ) {
                    $emit( $head . implode( ",\n", $vals ) . ";\n" );
                }
                unset( $rows, $vals );
                if ( connection_aborted() ) {
                    $wpdb->query( 'COMMIT' );
                    return false;
                }
            }
            $emit( "\n" );
        }
        $emit( "SET FOREIGN_KEY_CHECKS=1;\n-- Dump completed.\n", true );
        $wpdb->query( 'COMMIT' );
        return true;
    }

    /* ---------------- fáza: list ---------------- */

    private function ph_list( &$job, &$msgs ) {
        $base = $this->base();
        $fh   = $this->open_trunc( $this->work( $job ) . '/files.lst', $job['lstsize'] );
        $t0   = microtime( true );
        $skip = basename( $this->dir_name() ); // the export folder itself; originals moved to the backup folder ARE included
        try {
            $first = true;
            while ( $job['dirs'] && ( $first || microtime( true ) - $t0 < $this->budget() ) ) {
                $first = false; // aspoň jeden priečinok na krok, aby úloha vždy postúpila
                $rel = array_pop( $job['dirs'] );
                $abs = '' === $rel ? $base : $base . '/' . $rel;
                if ( is_link( $abs ) || ! is_dir( $abs ) ) {
                    continue;
                }
                foreach ( (array) @scandir( $abs ) as $n ) {
                    if ( '.' === $n || '..' === $n ) {
                        continue;
                    }
                    $r = '' === $rel ? $n : $rel . '/' . $n;
                    $p = $base . '/' . $r;
                    if ( is_link( $p ) ) {
                        continue;
                    }
                    if ( is_dir( $p ) ) {
                        if ( $n !== $skip ) { // vlastný priečinok s exportmi sa nezálohuje
                            $job['dirs'][] = $r;
                        }
                    } elseif ( preg_match( '~\.(jpe?g|png)$~i', $n ) ) {
                        if ( false !== strpos( $r, "\n" ) || false !== strpos( $r, "\r" ) ) {
                            $job['skipped']++; // názov s novým riadkom sa nedá zapísať do zoznamu
                            continue;
                        }
                        $this->fw( $fh, $r . "\n" );
                        $job['files']++;
                        $job['bytes'] += (int) @filesize( $p );
                    }
                }
                $job['lstsize'] = (int) ftell( $fh );
            }
            $job['lstsize'] = (int) ftell( $fh );
        } catch ( Throwable $e ) {
            fclose( $fh );
            throw $e;
        }
        fclose( $fh );
        if ( ! $job['dirs'] ) {
            $dir  = $this->dir_path();
            $free = function_exists( 'disk_free_space' ) ? @disk_free_space( $dir ) : false;
            if ( false !== $free && $free < $job['bytes'] * 1.05 + 100 * MB_IN_BYTES + $this->part_limit() ) {
                /* translators: %s is the text value after "backup". */
                throw new Exception( esc_html( sprintf( __( 'Not enough free disk space for the backup (%s needed).', 'tugak-image-converter' ), size_format( $job['bytes'] ) ) ));
            }
            $job['phase'] = 'files';
            /* translators: 1: number of images, 2: text value after "images". */
            $msgs[] = [ sprintf( __( 'Found %1$d images (%2$s).', 'tugak-image-converter' ), $job['files'], size_format( $job['bytes'] ) ), 'ok' ];
        }
    }

    /* ---------------- fáza: files ---------------- */

    private function part_path( $job, $n ) {
        return $this->work( $job ) . '/backup-' . (int) $n . '.zip.part';
    }

    private function zip_state( $job ) {
        $s = isset( $job['zs'] ) && is_array( $job['zs'] ) ? $job['zs'] : TUGAIMCO_Zip_Writer::new_state();
        return $s;
    }

    private function ph_files( &$job, &$msgs ) {
        $zipf = $this->part_path( $job, $job['part'] );
        $zip  = new TUGAIMCO_Zip_Writer( $zipf, $zipf . '.cd', $this->zip_state( $job ) );
        $base = $this->base();
        $lst  = fopen( $this->work( $job ) . '/files.lst', 'rb' );
        if ( ! $lst ) {
            $zip->close();
            throw new Exception( esc_html( __( 'The file list cannot be opened.', 'tugak-image-converter' ) ));
        }
        fseek( $lst, (int) $job['off'] );
        $off     = (int) $job['off'];
        $added   = (int) $job['added'];
        $zipped  = (int) $job['zipped'];
        $skipped = (int) $job['skipped'];
        $t0 = microtime( true );
        $by = 0;
        $n  = 0;
        $limit = $this->part_limit();
        $full  = false;
        try {
            while ( ( $line = fgets( $lst ) ) !== false ) {
                $rel = rtrim( $line, "\r\n" );
                $abs = $base . '/' . $rel;
                $fsz = ( '' !== $rel && is_file( $abs ) ) ? (int) @filesize( $abs ) : 0;
                if ( $zip->entries() >= TUGAIMCO_Zip_Writer::MAX_ENTRIES || $zip->size() >= $limit || ( $zip->entries() > 0 && $zip->size() + $fsz + 8 * MB_IN_BYTES > 4294967295 ) ) {
                    $full = true; // riadok sa nespracoval – vráti sa na začiatok
                    fseek( $lst, $off );
                    break;
                }
                $off = ftell( $lst );
                $added++;
                $w = false;
                if ( '' !== $rel && ! preg_match( '~(^|/)\.\.(/|$)~', $rel ) && is_file( $abs ) && ! is_link( $abs ) && is_readable( $abs ) ) {
                    $w = $zip->add_file( 'uploads/' . $rel, $abs );
                }
                if ( false !== $w ) {
                    $by += $w;
                    $zipped++;
                    $job['cur'] = $rel;
                } else {
                    $skipped++;
                }
                $n++;
                if ( $by >= (int) tugaimco_intensity()['bytes'] || $n >= (int) tugaimco_intensity()['files'] || microtime( true ) - $t0 > $this->budget() ) {
                    break;
                }
            }
        } catch ( Exception $e ) {
            $zip->close();
            fclose( $lst );
            throw $e;
        }
        $eof = feof( $lst ) && ! $full;
        fclose( $lst );
        $done = $eof && $added >= $job['files'];
        if ( $full ) {
            $zip->finalize();
        }
        $job['zs'] = $zip->state();
        $zip->close();
        $job['off'] = $off;
        $job['added'] = $added;
        $job['zipped'] = $zipped;
        $job['skipped'] = $skipped;
        $job['step_ms'] = (int) round( ( microtime( true ) - $t0 ) * 1000 );
        $job['step_mb'] = round( $by / 1048576, 1 );
        if ( $done ) {
            $job['phase'] = 'finish';
            /* translators: %d is the number (packed). */
            $msgs[] = [ sprintf( __( 'Images packed (%d).', 'tugak-image-converter' ), $zipped ), 'ok' ];
            if ( $skipped ) {
                /* translators: %d is the number of disappeared. */
                $msgs[] = [ sprintf( __( 'Skipped files: %d (disappeared or unreadable).', 'tugak-image-converter' ), $skipped ), 'warn' ];
            }
        } elseif ( $full ) {
            $job['part']++;
            $job['zs'] = TUGAIMCO_Zip_Writer::new_state();
            $job['closed_parts'] = isset( $job['closed_parts'] ) ? (int) $job['closed_parts'] + 1 : 1;
        }
    }

    /* ---------------- fáza: finish ---------------- */

    private function ph_finish( &$job, &$msgs ) {
        $dir = $this->dir_path();
        if ( empty( $job['final'] ) ) {
            // 1) manifest do poslednej časti + uzavretie (opakovateľné: stav sa odreže na uložený)
            if ( empty( $job['sealed'] ) ) {
                $zip = new TUGAIMCO_Zip_Writer( $this->part_path( $job, $job['part'] ), $this->part_path( $job, $job['part'] ) . '.cd', $this->zip_state( $job ) );
                $zip->add_string( 'manifest.json', wp_json_encode( [
                    'plugin'  => 'Tugak Image Converter',
                    'created' => gmdate( 'c' ),
                    'site'    => home_url(),
                    'wp'      => get_bloginfo( 'version' ),
                    'images'  => $job['zipped'],
                    'skipped' => $job['skipped'],
                    'parts'   => (int) $job['part'],
                    'note'    => 'uploads/ = original JPG/PNG files relative to the uploads folder; manifest.json is in the last part. The database is not part of this archive.',
                ], JSON_PRETTY_PRINT ) );
                $zip->finalize();
                $job['zs'] = $zip->state();
                $zip->close();
                $job['sealed'] = 1;
                $this->save_job( $job );
            }
            // overenie všetkých častí
            $count = 0;
            for ( $i = 1; $i <= (int) $job['part']; $i++ ) {
                $f = $this->part_path( $job, $i );
                if ( ! is_file( $f ) ) {
                    throw new Exception( esc_html( __( 'ZIP verification failed, the backup was not completed.', 'tugak-image-converter' ) ));
                }
                $chk = new ZipArchive();
                if ( true !== $chk->open( $f ) ) {
                    throw new Exception( esc_html( __( 'ZIP verification failed, the backup was not completed.', 'tugak-image-converter' ) ));
                }
                for ( $k = 0; $k < $chk->numFiles; $k++ ) {
                    if ( 0 === strpos( (string) $chk->getNameIndex( $k ), 'uploads/' ) ) {
                        $count++;
                    }
                }
                $chk->close();
            }
            if ( $count !== (int) $job['zipped'] ) {
                throw new Exception( esc_html( __( 'ZIP verification failed (image count mismatch), the backup was not completed.', 'tugak-image-converter' ) ));
            }
            // 2) pevné mená + uloženie do jobu PRED premenovaním (návrat po páde)
            $id = bin2hex( random_bytes( 16 ) );
            $stamp = gmdate( 'Ymd-His' );
            $names = [];
            for ( $i = 1; $i <= (int) $job['part']; $i++ ) {
                if ( is_file( $this->part_path( $job, $i ) ) ) {
                    $names[] = 'tugak-backup-' . $stamp . '-' . substr( $id, 0, 12 ) . ( (int) $job['part'] > 1 ? '-part' . $i : '' ) . '.zip';
                }
            }
            $job['final'] = [ 'id' => $id, 'names' => $names, 'count' => $count ];
            $this->save_job( $job );
        }
        // 3) premenovanie (idempotentné) + registrácia
        $fin = $job['final'];
        $nth = 0;
        for ( $i = 1; $i <= (int) $job['part']; $i++ ) {
            $src = $this->part_path( $job, $i );
            if ( ! is_file( $src ) ) {
                continue;
            }
            $dest = $dir . '/' . $fin['names'][ $nth++ ];
            if ( ! @rename( $src, $dest ) ) {
                throw new Exception( esc_html( __( 'Could not finalize the backup file.', 'tugak-image-converter' ) ));
            }
            @chmod( $dest, 0600 );
        }
        $size = 0;
        foreach ( $fin['names'] as $nm ) {
            if ( ! is_file( $dir . '/' . $nm ) ) {
                throw new Exception( esc_html( __( 'Could not finalize the backup file.', 'tugak-image-converter' ) ));
            }
            $size += (int) filesize( $dir . '/' . $nm );
        }
        $reg = $this->registry();
        $reg[ $fin['id'] ] = [ 'file' => $fin['names'][0], 'parts' => $fin['names'], 'created' => time(), 'size' => $size, 'files' => (int) $fin['count'], 'dbonly' => false, 'nodb' => true ];
        update_option( self::OPT_REG, $reg, 'no' );
        $this->rm_tree( $this->work( $job ) );
        $job['phase'] = 'done';
        /* translators: %s is the text value after "completed". */
        $msgs[] = [ sprintf( __( 'Backup completed: %s.', 'tugak-image-converter' ), size_format( $size ) ), 'ok' ];
        return [ 'id' => $fin['id'], 'size' => $size ];
    }
}

}
