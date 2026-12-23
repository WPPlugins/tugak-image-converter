<?php
/**
 * Tugak Image Converter – one-time data migration.
 *
 * Versions up to 2.6.1 stored their data under the short prefix "tgi_". WordPress.org requires a distinctive prefix of
 * at least four characters, so options and post meta are renamed to "tugaimco_" once. Without this, the rollback
 * records of an existing installation would be lost. The old names appear only in this file.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.rename_rename -- moving the plugin's own data folders inside uploads; WP_Filesystem cannot move a folder atomically.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off renaming of this plugin's own option names and meta keys; the object cache is cleared right after.

/**
 * Blocks directory listings in a plugin-owned folder. With $deny the folder is also closed to direct web access
 * (Apache; backups and exports). Without it the folder stays public (converted images) and a deny rule written
 * there by 2.6.x is lifted, after the backup and export folders inside have received their own.
 */
function tugaimco_protect_dir( $path, $deny = true ) {
    if ( ! is_dir( $path ) ) {
        return;
    }
    $rules = $path . '/.htaccess';
    if ( $deny && ! file_exists( $rules ) ) {
        @file_put_contents( $rules, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\nOptions -Indexes\n" );
    }
    if ( ! $deny && is_file( $rules ) && false !== strpos( (string) file_get_contents( $rules ), 'Require all denied' ) ) {
        foreach ( array_merge( (array) glob( $path . '/backups-*', GLOB_ONLYDIR ), (array) glob( $path . '/exports-*', GLOB_ONLYDIR ) ) as $private ) {
            tugaimco_protect_dir( $private );
        }
        wp_delete_file( $rules );
    }
    if ( ! file_exists( $path . '/index.php' ) ) {
        @file_put_contents( $path . '/index.php', "<?php // Silence is golden.\n" );
    }
}

/**
 * Moves the backup and export folders from uploads/tgi-…-<random> to uploads/tugak-image-converter/…-<random>.
 * If a folder cannot be moved, the old location stays in use (the plugin still recognises it), so nothing is lost.
 */
function tugaimco_migrate_folders() {
    $u    = wp_upload_dir( null, false );
    $base = realpath( $u['basedir'] );
    if ( ! $base ) {
        return;
    }
    $base = rtrim( wp_normalize_path( $base ), '/' );
    $maps = [
        [ 'tugaimco_backup_dir', 'tgi-backups-', 'tugak-image-converter/backups-' ],
        [ 'tugaimco_export_dir', 'tgi-exports-', 'tugak-image-converter/exports-' ],
    ];
    foreach ( $maps as $m ) {
        $old = (string) get_option( $m[0], '' );
        if ( ! preg_match( '~^' . preg_quote( $m[1], '~' ) . '[a-z0-9-]{8,64}$~', $old ) ) {
            continue;
        }
        $new  = $m[2] . substr( $old, strlen( $m[1] ) );
        $from = $base . '/' . $old;
        $to   = $base . '/' . $new;
        if ( ! is_dir( $from ) ) {
            update_option( $m[0], $new, 'no' ); // nothing on disk yet: just use the new location from now on
            continue;
        }
        if ( file_exists( $to ) ) {
            continue;
        }
        wp_mkdir_p( dirname( $to ) );
        tugaimco_protect_dir( dirname( $to ), false );
        if ( @rename( $from, $to ) ) {
            tugaimco_protect_dir( $to );
            update_option( $m[0], $new, 'no' );
        }
    }
}

/**
 * True only when the database holds data that nothing but Tugak Image Converter 2.6.1 or older could have written.
 * "tgi_" is a short prefix other plugins may use, so a name alone proves nothing: the stored value has to match too.
 */
function tugaimco_has_legacy_install() {
    global $wpdb;
    if ( preg_match( '~^tgi-backups-[a-z0-9]{8,64}$~', (string) get_option( 'tgi_backup_dir', '' ) )
        || preg_match( '~^tgi-exports-[a-z0-9-]{8,64}$~', (string) get_option( 'tgi_export_dir', '' ) ) ) {
        return true;
    }
    $s = get_option( 'tgi_settings' );
    // "lang" and "theme" alone prove nothing: any plugin may keep those two under this name. This plugin has always
    // saved all five keys in one array, so the distinctive ones have to be there as well.
    if ( is_array( $s ) && isset( $s['lang'], $s['theme'], $s['intensity'], $s['part_mb'] )
        && ! array_diff( array_keys( $s ), [ 'lang', 'theme', 'intensity', 'purge', 'part_mb' ] ) ) {
        return true;
    }
    // shapes only this plugin writes: the link map of a running conversion and the registry of its ZIP backups.
    $um = get_option( 'tgi_urlmap' );
    if ( is_array( $um ) && isset( $um['m'] ) && is_array( $um['m'] ) ) {
        return true;
    }
    $ex = get_option( 'tgi_exports' );
    foreach ( is_array( $ex ) ? $ex : [] as $id => $e ) {
        if ( preg_match( '~^[a-f0-9]{32}$~', (string) $id ) && is_array( $e ) && isset( $e['parts'] ) && is_array( $e['parts'] ) ) {
            return true;
        }
    }
    $rec = $wpdb->get_var( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE meta_key = %s LIMIT 1', $wpdb->postmeta, '_tgi_bk2' ) );
    return is_string( $rec ) && false !== strpos( $rec, '"old_attached"' );
}

/** Renames this plugin's own options and post meta, listed one by one; an existing new name is never overwritten. */
function tugaimco_migrate_names() {
    global $wpdb;
    $names = [ 'backup_dir', 'export_dir', 'exports', 'bkjob', 'job', 'settings', 'redirects', 'urlmap', 'dup_report', 'mg_index' ];
    $names = array_map( function ( $n ) { return 'tgi_' . $n; }, $names );
    // merge records of the duplicate cleanup: tgi_mg_<attachment id>
    $found = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'tgi_mg_' ) . '%' ) );
    foreach ( (array) $found as $n ) {
        if ( preg_match( '~^tgi_mg_\d+$~', $n ) ) {
            $names[] = $n;
        }
    }
    foreach ( $names as $old ) {
        $new = 'tugaimco_' . substr( $old, 4 );
        if ( false === get_option( $new ) ) {
            $wpdb->update( $wpdb->options, [ 'option_name' => $new ], [ 'option_name' => $old ] );
        }
        wp_cache_delete( $old, 'options' );
        wp_cache_delete( $new, 'options' );
    }
    foreach ( [ 'bk2', 'state', 'redirects', 'hash', 'backup' ] as $k ) {
        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-off renaming of this plugin's own meta keys.
        $wpdb->update( $wpdb->postmeta, [ 'meta_key' => '_tugaimco_' . $k ], [ 'meta_key' => '_tgi_' . $k ] );
    }
    wp_cache_delete( 'alloptions', 'options' );
    wp_cache_delete( 'notoptions', 'options' );
    wp_cache_flush();
}

/** Migrates data of an earlier installation of this plugin (runs once, idempotent; does nothing on a fresh install). */
function tugaimco_migrate_data() {
    $state = (string) get_option( 'tugaimco_migrated', '' );
    if ( '2' === $state ) {
        return;
    }
    if ( '1' !== $state && tugaimco_has_legacy_install() ) {
        tugaimco_migrate_names();
    }
    tugaimco_migrate_folders();
    // Autoloaded on purpose: the main file reads it on every request (front end included), and a non-autoloaded
    // option would cost one extra database query per page view.
    update_option( 'tugaimco_migrated', '2', true );
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.rename_rename
