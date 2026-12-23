<?php
/**
 * Tugak Image Converter – files shared by several media entries, and originals of a deleted image.
 *
 * Loaded on demand: by the admin classes, and when a converted image is deleted (also outside the admin: REST, cron, WP-CLI).
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** A clean path of an image relative to uploads; everything else in a (possibly damaged) record is ignored. */
function tugaimco_image_rel_ok( $rel ) {
    return is_string( $rel ) && '' !== $rel && '/' !== $rel[0] && false === strpos( $rel, '..' ) && false === strpos( $rel, "\0" )
        && false === strpos( $rel, '\\' ) && false === strpos( $rel, '://' ) && 1 === preg_match( '~\.(jpe?g|png|webp|gif|tiff?)$~i', $rel );
}

/** Files (relative paths) an attachment uses right now: main file, original_image and every size. */
function tugaimco_attachment_files( $id ) {
    $rel = get_post_meta( $id, '_wp_attached_file', true );
    if ( ! is_string( $rel ) || '' === $rel ) {
        return [];
    }
    $dir = '.' === dirname( $rel ) ? '' : dirname( $rel ) . '/';
    $out = [ $rel ];
    $m   = wp_get_attachment_metadata( $id, true );
    if ( is_array( $m ) ) {
        if ( ! empty( $m['original_image'] ) && is_string( $m['original_image'] ) ) {
            $out[] = $dir . basename( $m['original_image'] );
        }
        foreach ( isset( $m['sizes'] ) && is_array( $m['sizes'] ) ? $m['sizes'] : [] as $sz ) {
            if ( ! empty( $sz['file'] ) && is_string( $sz['file'] ) ) {
                $out[] = $dir . basename( $sz['file'] );
            }
        }
    }
    return array_values( array_unique( $out ) );
}

/**
 * Which of $files are also used by another media entry (translation plugins create several entries for one file,
 * and a thumbnail can be registered as an image of its own). Returns the shared relative paths.
 */
function tugaimco_files_used_elsewhere( $id, array $files ) {
    global $wpdb;
    $files = array_values( array_filter( $files, 'tugaimco_image_rel_ok' ) );
    $main  = $files; // main files an entry sharing one of $files can have
    foreach ( $files as $f ) {
        $base = preg_replace( '~-\d+x\d+(?=\.[A-Za-z0-9]+$)~', '', $f );
        foreach ( [ '', '-scaled', '-rotated' ] as $suffix ) {
            $main[] = preg_replace( '~(?=\.[A-Za-z0-9]+$)~', $suffix, $base, 1 );
        }
    }
    $shared = [];
    foreach ( array_chunk( array_values( array_unique( $main ) ), 100 ) as $names ) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the interpolated part is a list of %s placeholders; the answer decides about deleting files, so it must be current.
        $ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND post_id <> %d AND meta_value IN (" . implode( ',', array_fill( 0, count( $names ), '%s' ) ) . ')', array_merge( [ (int) $id ], $names ) ) );
        foreach ( (array) $ids as $other ) {
            $shared = array_merge( $shared, array_intersect( $files, tugaimco_attachment_files( (int) $other ) ) );
        }
    }
    return array_values( array_unique( $shared ) );
}

/** Other converted entries whose rollback needs one of $files: [ relative path => backup record with its id ]. */
function tugaimco_rollback_heirs( $id, array $files ) {
    global $wpdb;
    $out = [];
    foreach ( $files as $f ) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- runs only when a converted image is deleted; the answer must be current.
        $ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_tugaimco_bk2' AND post_id <> %d AND meta_value LIKE %s", (int) $id, '%' . $wpdb->esc_like( '"' . $f . '"' ) . '%' ) );
        foreach ( (array) $ids as $other ) {
            $bk = get_post_meta( (int) $other, '_tugaimco_bk2', true );
            if ( is_array( $bk ) && isset( $bk['old_files'] ) && in_array( $f, (array) $bk['old_files'], true ) ) {
                $out[ $f ] = [ 'id' => (int) $other, 'in_backup' => 'backup' === ( $bk['files_state'] ?? '' ) ];
                break;
            }
        }
    }
    return $out;
}

/**
 * Runs when WordPress deletes a converted image for good. WordPress removes the files the image uses now (the WebP);
 * this removes what only this plugin knows about: the original kept in place or moved to the backup.
 */
function tugaimco_delete_originals( $id ) {
    $bk = get_post_meta( $id, '_tugaimco_bk2', true );
    $u  = wp_upload_dir( null, false );
    $rp = realpath( $u['basedir'] );
    if ( ! is_array( $bk ) || ! $rp ) {
        return;
    }
    $base  = rtrim( wp_normalize_path( $rp ), '/' );
    $files = [];
    foreach ( [ 'old_files', 'new_files' ] as $k ) {
        $files = array_merge( $files, isset( $bk[ $k ] ) && is_array( $bk[ $k ] ) ? $bk[ $k ] : [] );
    }
    $files = array_values( array_unique( array_filter( $files, 'tugaimco_image_rel_ok' ) ) );
    $files = array_diff( $files, tugaimco_attachment_files( $id ) ); // those are deleted by WordPress itself
    $taken = tugaimco_files_used_elsewhere( $id, $files ); // the place belongs to another image; the image's own backup folder does not
    $files = array_values( $files );
    $heirs = tugaimco_rollback_heirs( $id, $files );

    $name = (string) get_option( 'tugaimco_backup_dir', '' );
    $root = preg_match( '~^(?:tugak-image-converter/backups|tgi-backups)-[a-z0-9]{8,64}$~', $name ) ? $base . '/' . $name : '';
    $own  = $root ? $root . '/' . (int) $id : '';
    $real_file = function ( $path, $inside ) {
        $real = is_file( $path ) && ! is_link( $path ) ? realpath( $path ) : false;
        return $real && 0 === strpos( wp_normalize_path( $real ), $inside . '/' ) ? $path : '';
    };
    foreach ( $files as $rel ) {
        $heir = $heirs[ $rel ] ?? null;
        $path = $real_file( $base . '/' . $rel, $base );
        if ( $path && ! $heir && ! in_array( $rel, $taken, true ) ) {
            wp_delete_file( $path );
        }
        $path = $own ? $real_file( $own . '/' . $rel, $base ) : '';
        if ( $path && ! $heir ) {
            wp_delete_file( $path );
        } elseif ( $path ) {
            // another entry needs this file for its rollback: hand it over to the place where that entry looks for it
            $to = $heir['in_backup'] ? $root . '/' . $heir['id'] . '/' . $rel : $base . '/' . $rel;
            if ( ! file_exists( $to ) && wp_mkdir_p( dirname( $to ) ) ) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic move inside the plugin's own folder in uploads.
                @rename( $path, $to );
            }
        }
    }
    if ( $own ) {
        tugaimco_remove_empty_dirs( $own );
    }
}

/** Removes a folder tree as far as it is empty; a folder with any file in it stays. */
function tugaimco_remove_empty_dirs( $dir ) {
    if ( ! is_dir( $dir ) || is_link( $dir ) ) {
        return;
    }
    foreach ( (array) scandir( $dir ) as $f ) {
        if ( '.' !== $f && '..' !== $f && is_dir( $dir . '/' . $f ) ) {
            tugaimco_remove_empty_dirs( $dir . '/' . $f );
        }
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- only an empty folder of the plugin's own backup is removed.
    @rmdir( $dir );
}
