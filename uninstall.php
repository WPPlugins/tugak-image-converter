<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bulk maintenance of media links runs one bounded step per request on custom queries; results must be current, so caching does not apply.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- large backup and ZIP files are written and moved in small resumable steps inside the plugin's own folder in uploads; WP_Filesystem cannot stream, append or move atomically.
/**
 * Tugak Image Converter – odinštalácia.
 * Vždy zmaže len to, čo si plugin vie vytvoriť znova: rozpracované úlohy, zámky, prehľady a nedokončené zálohy.
 * Nastavenia, zálohy, záznamy na vrátenie zmien a presmerovania starých adries zmaže až voľba „Pri odinštalovaní zmazať aj údaje“.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

// Another copy of the plugin uses the same data: it goes only with the last one.
// This file may run for several copies in one request, so WP_UNINSTALL_PLUGIN cannot tell which copy this is.
if ( ! function_exists( 'get_plugins' ) ) {
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
}
$tugaimco_self = plugin_basename( __DIR__ . '/tugak-image-converter.php' );
foreach ( get_plugins() as $tugaimco_file => $tugaimco_data ) {
    if ( $tugaimco_file !== $tugaimco_self && 'Tugak Image Converter' === ( $tugaimco_data['Name'] ?? '' ) && file_exists( WP_PLUGIN_DIR . '/' . $tugaimco_file ) ) {
        return;
    }
}

if ( ! function_exists( "tugaimco_uninstall_rm_tree" ) ) {
function tugaimco_uninstall_rm_tree( $dir ) {
    if ( ! is_dir( $dir ) || is_link( $dir ) ) {
        return;
    }
    foreach ( (array) scandir( $dir ) as $f ) {
        if ( '.' === $f || '..' === $f ) {
            continue;
        }
        $p = $dir . '/' . $f;
        if ( is_dir( $p ) && ! is_link( $p ) ) {
            tugaimco_uninstall_rm_tree( $p );
        } else {
            @unlink( $p );
        }
    }
    @rmdir( $dir );
}
}

if ( ! function_exists( 'tugaimco_uninstall_site' ) ) {
function tugaimco_uninstall_site() {
    global $wpdb;
    $s     = get_option( 'tugaimco_settings', [] );
    $purge = is_array( $s ) && ! empty( $s['purge'] );
    $u     = wp_upload_dir( null, false );
    $base  = realpath( $u['basedir'] );

    // Always: what the plugin makes again by itself. Settings, backups and redirects stay for a new installation.
    $exports = (string) get_option( 'tugaimco_export_dir', '' );
    $exports = $base && preg_match( '~^(?:tugak-image-converter/exports|tgi-exports)-[a-z0-9-]{8,64}$~', $exports ) ? $base . '/' . $exports : '';
    if ( '' !== $exports && ! is_link( $exports ) ) {
        foreach ( (array) glob( $exports . '/work-*', GLOB_ONLYDIR ) as $work ) { // unfinished ZIP backups
            tugaimco_uninstall_rm_tree( $work );
        }
    }
    $wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_tugaimco_hash'" );
    foreach ( [ 'tugaimco_job', 'tugaimco_bkjob', 'tugaimco_lock_start.lock', 'tugaimco_lock_step.lock', 'tugaimco_lock_bk.lock', 'tugaimco_lock_start', 'tugaimco_lock_step', 'tugaimco_lock_bk', 'tugaimco_dup_report', 'tugaimco_fscan', 'tugaimco_dbclean', 'tugaimco_db_downloaded', 'tugaimco_migrated' ] as $o ) {
        delete_option( $o );
    }
    if ( ! $purge ) {
        return;
    }

    // Only when chosen in the settings: backups, records for undoing, redirects of old addresses, settings.
    if ( $base ) {
        if ( '' !== $exports ) {
            tugaimco_uninstall_rm_tree( $exports );
        }
        $backups = (string) get_option( 'tugaimco_backup_dir', '' );
        if ( preg_match( '~^(?:tugak-image-converter/backups|tgi-backups)-[a-z0-9]{8,64}$~', $backups ) ) {
            tugaimco_uninstall_rm_tree( $base . '/' . $backups );
        }
        // the plugin's own parent folder: removed only when nothing else is left in it
        $own = $base . '/tugak-image-converter';
        if ( is_dir( $own ) && ! is_link( $own ) && ! array_diff( (array) scandir( $own ), [ '.', '..', '.htaccess', 'index.php' ] ) ) {
            foreach ( [ '.htaccess', 'index.php' ] as $f ) {
                if ( is_file( $own . '/' . $f ) ) {
                    @unlink( $own . '/' . $f );
                }
            }
            @rmdir( $own );
        }
    }
    $wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ( '_tugaimco_bk2', '_tugaimco_state', '_tugaimco_redirects' )" );
    $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name = 'tugaimco_mg_index' OR option_name LIKE 'tugaimco\\_mg\\_%'" );
    wp_cache_flush();
    foreach ( [ 'tugaimco_backup_dir', 'tugaimco_export_dir', 'tugaimco_exports', 'tugaimco_urlmap', 'tugaimco_redirects', 'tugaimco_settings' ] as $o ) {
        delete_option( $o ); // the settings with the choice go last: an interrupted deletion can be repeated
    }
}
}

if ( is_multisite() ) {
    foreach ( get_sites( [ 'fields' => 'ids', 'number' => 0 ] ) as $id ) {
        switch_to_blog( $id );
        tugaimco_uninstall_site();
        restore_current_blog();
    }
} else {
    tugaimco_uninstall_site();
}
