<?php
/**
 * Tugak Image Converter – duplicates (2.6.0).
 * Scan (read-only), merge (URL + ID rewrite, files to backup), undo and delete of merge backups.
 * Used inside the main class (uses its job engine, replacer and backup helpers).
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- bulk maintenance of media links runs one bounded step per request on custom queries; results must be current, so caching does not apply.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- large backup and ZIP files are written and moved in small resumable steps inside the plugin's own folder in uploads; WP_Filesystem cannot stream, append or move atomically.

trait TUGAIMCO_Dups_Trait {

    private function dup_mime_sql() {
        return "post_type = 'attachment' AND post_mime_type LIKE 'image/%'";
    }

    /** Absolute path of the main file of an attachment (regular file inside uploads) or false. */
    private function dup_att_file( $id ) {
        $rel = get_post_meta( $id, '_wp_attached_file', true );
        if ( ! $this->rel_ok( $rel ) ) {
            return false;
        }
        $abs = $this->abs_from_rel( $rel );
        return ( $abs && is_file( $abs ) && ! is_link( $abs ) ) ? $abs : false;
    }

    /** All files (relative paths) that belong to an attachment: main, original_image and every size. */
    private function dup_files_of( $id ) {
        $rel = get_post_meta( $id, '_wp_attached_file', true );
        if ( ! $this->rel_ok( $rel ) ) {
            return [];
        }
        $dir = dirname( $rel );
        $dir = '.' === $dir ? '' : $dir . '/';
        $out = [ $rel ];
        $m   = wp_get_attachment_metadata( $id );
        if ( is_array( $m ) ) {
            if ( ! empty( $m['original_image'] ) && is_string( $m['original_image'] ) ) {
                $out[] = $dir . $m['original_image'];
            }
            foreach ( (array) ( $m['sizes'] ?? [] ) as $sz ) {
                if ( ! empty( $sz['file'] ) && is_string( $sz['file'] ) ) {
                    $out[] = $dir . $sz['file'];
                }
            }
        }
        return array_values( array_unique( array_filter( $out, [ $this, 'rel_ok' ] ) ) );
    }

    /* ------------------------------------------------------------------ */
    /* Scan                                                                 */
    /* ------------------------------------------------------------------ */

    private function dup_hash( $id ) {
        $abs = $this->dup_att_file( $id );
        if ( ! $abs ) {
            delete_post_meta( $id, '_tugaimco_hash' );
            return;
        }
        $sz  = (int) filesize( $abs );
        $mt  = (int) filemtime( $abs );
        $cur = get_post_meta( $id, '_tugaimco_hash', true );
        if ( is_string( $cur ) && 0 === strpos( $cur, $sz . ':' . $mt . ':' ) ) {
            return;
        }
        $h = @md5_file( $abs );
        if ( $h ) {
            update_post_meta( $id, '_tugaimco_hash', $sz . ':' . $mt . ':' . $h );
        }
    }

    private function ph_dscan( &$job, &$msgs ) {
        global $wpdb;
        $t0 = microtime( true );
        do {
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- identifiers and SQL fragments are built from $wpdb table names, schema introspection and constants; every value goes through prepare().
            $ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE " . $this->dup_mime_sql() . ' AND ID > %d ORDER BY ID ASC LIMIT 40', (int) $job['cursor'] ) );
            if ( ! $ids ) {
                $rep = $this->dup_build_report();
                $job['stats']['ok'] = count( $rep['groups'] );
                /* translators: 1: number of images, 2: number of groups. */
                $msgs[] = [ sprintf( __( 'Scan finished: %1$d images checked, %2$d groups of duplicates found.', 'tugak-image-converter' ), (int) $job['stats']['done'], count( $rep['groups'] ) ), 'ok' ];
                $job['phase'] = 'done';
                return;
            }
            foreach ( $ids as $id ) {
                $job['cursor'] = (int) $id;
                $job['stats']['done']++;
                $this->dup_hash( (int) $id );
                if ( ! $this->budget_left( $t0 ) ) {
                    break 2;
                }
            }
        } while ( $this->budget_left( $t0 ) );
    }

    /** File name without the extension and without "-scaled". */
    private function dup_stem( $rel ) {
        return preg_replace( '~-scaled$~', '', strtolower( pathinfo( $rel, PATHINFO_FILENAME ) ) );
    }

    /**
     * Name of each image for comparing. The number at the end is dropped only when WordPress added it, that is when the name
     * without it exists in the same folder: foto.jpg + foto-1.jpg, but not svadba-1.jpg + svadba-2.jpg.
     */
    private function dup_bases( $rels ) {
        $have = [];
        foreach ( $rels as $rel ) {
            $have[ dirname( $rel ) . '/' . $this->dup_stem( $rel ) ] = true;
        }
        $out = [];
        foreach ( $rels as $id => $rel ) {
            $stem = $this->dup_stem( $rel );
            $bare = preg_replace( '~-\d+$~', '', $stem );
            $out[ $id ] = isset( $have[ dirname( $rel ) . '/' . $bare ] ) ? $bare : $stem;
        }
        return $out;
    }

    /** The WebP that belongs to a TIF: the same name in the same folder, else the only one with that name. 0 = none or not clear. */
    private function dup_webp_for( $tif, $webps, $rels, $bases ) {
        $same = [];
        $any  = [];
        $base = [];
        foreach ( $webps as $w ) {
            if ( $this->dup_stem( $rels[ $w ] ) === $this->dup_stem( $rels[ $tif ] ) ) {
                $any[] = $w;
                if ( dirname( $rels[ $w ] ) === dirname( $rels[ $tif ] ) ) {
                    $same[] = $w;
                }
            } elseif ( $bases[ $w ] === $bases[ $tif ] ) {
                $base[] = $w;
            }
        }
        foreach ( [ $same, $any, $base ] as $list ) {
            if ( $list ) {
                return 1 === count( $list ) ? (int) $list[0] : 0;
            }
        }
        return 0;
    }

    private function dup_pick_canon( $ids, $rels ) {
        sort( $ids );
        foreach ( $ids as $id ) {
            if ( ! preg_match( '~-\d+$~', pathinfo( $rels[ $id ], PATHINFO_FILENAME ) ) ) {
                return (int) $id;
            }
        }
        return (int) $ids[0];
    }

    private function dup_build_report() {
        global $wpdb;
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- identifiers and SQL fragments are built from $wpdb table names, schema introspection and constants; every value goes through prepare().
        $rows = $wpdb->get_results( "SELECT p.ID AS id, f.meta_value AS rel, h.meta_value AS hash, p.post_mime_type AS mime FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} f ON f.post_id = p.ID AND f.meta_key = '_wp_attached_file' LEFT JOIN {$wpdb->postmeta} h ON h.post_id = p.ID AND h.meta_key = '_tugaimco_hash' WHERE p." . $this->dup_mime_sql() . ' ORDER BY p.ID ASC', ARRAY_A );
        $rels = [];
        $by   = [];
        $info = [];
        foreach ( (array) $rows as $r ) {
            $id = (int) $r['id'];
            $rels[ $id ] = (string) $r['rel'];
            if ( $r['hash'] && preg_match( '~^(\d+):\d+:([a-f0-9]{32})$~', $r['hash'], $m ) ) {
                $by[ $m[2] . ':' . $m[1] ][] = $id;
                $info[ $id ] = (int) $m[1];
            }
        }
        $groups = [];
        $used   = [];
        foreach ( $by as $hk => $ids ) {
            if ( count( $ids ) < 2 ) {
                continue;
            }
            $canon = $this->dup_pick_canon( $ids, $rels );
            $groups[] = $this->dup_group( 'x:' . substr( $hk, 0, 32 ), 'exact', $canon, $ids, $rels, $info );
            foreach ( $ids as $i ) {
                $used[ $i ] = true;
            }
        }
        // TIF + WebP (same base name)
        $bases = $this->dup_bases( $rels );
        $bn    = [];
        $tifs  = [];
        foreach ( $rels as $id => $rel ) {
            if ( isset( $used[ $id ] ) ) {
                continue;
            }
            $ext = strtolower( pathinfo( $rel, PATHINFO_EXTENSION ) );
            if ( in_array( $ext, [ 'tif', 'tiff' ], true ) ) {
                $tifs[] = $id;
            } elseif ( 'webp' === $ext ) {
                $bn[ $bases[ $id ] ][] = $id;
            }
        }
        foreach ( $tifs as $t ) {
            $canon = $this->dup_webp_for( $t, $bn[ $bases[ $t ] ] ?? [], $rels, $bases );
            if ( ! $canon || ! $this->dup_ratio_ok( $canon, [ $t ] ) ) {
                continue;
            }
            $ids      = [ $t, $canon ];
            $groups[] = $this->dup_group( 'p:' . substr( md5( implode( ',', $ids ) ), 0, 16 ), 'pair', $canon, $ids, $rels, $info );
            foreach ( $ids as $i ) {
                $used[ $i ] = true;
            }
        }
        // suspected: same base name and same pixel size, different bytes
        $sb = [];
        foreach ( $rels as $id => $rel ) {
            if ( ! isset( $used[ $id ] ) ) {
                $sb[ $bases[ $id ] ][] = $id;
            }
        }
        foreach ( $sb as $base => $ids ) {
            if ( count( $ids ) < 2 ) {
                continue;
            }
            $dim = [];
            foreach ( $ids as $id ) {
                $mt = wp_get_attachment_metadata( $id );
                if ( is_array( $mt ) && ! empty( $mt['width'] ) && ! empty( $mt['height'] ) ) {
                    $dim[ (int) $mt['width'] . 'x' . (int) $mt['height'] ][] = $id;
                }
            }
            foreach ( $dim as $d => $g ) {
                if ( count( $g ) < 2 ) {
                    continue;
                }
                $groups[] = $this->dup_group( 's:' . substr( md5( implode( ',', $g ) ), 0, 16 ), 'similar', $this->dup_pick_canon( $g, $rels ), $g, $rels, $info );
            }
        }
        $rep = [ 'time' => time(), 'images' => count( $rels ), 'groups' => $groups ];
        $this->opt_set( 'tugaimco_dup_report', $rep );
        return $rep;
    }

    private function dup_ratio_ok( $canon, $tifs ) {
        $c = wp_get_attachment_metadata( $canon );
        if ( ! is_array( $c ) || empty( $c['width'] ) || empty( $c['height'] ) ) {
            return true;
        }
        foreach ( $tifs as $t ) {
            $m = wp_get_attachment_metadata( $t );
            if ( is_array( $m ) && ! empty( $m['width'] ) && ! empty( $m['height'] ) && abs( $m['width'] / $m['height'] - $c['width'] / $c['height'] ) > 0.02 * ( $c['width'] / $c['height'] ) ) {
                return false;
            }
        }
        return true;
    }

    private function dup_group( $key, $kind, $canon, $ids, $rels, $info ) {
        sort( $ids );
        $files = [];
        $save  = 0;
        foreach ( $ids as $id ) {
            $files[ $id ] = $rels[ $id ];
            if ( $id !== $canon ) {
                $abs   = $this->abs_from_rel( $rels[ $id ] );
                $save += ( $abs && is_file( $abs ) ) ? (int) filesize( $abs ) : 0;
            }
        }
        return [ 'key' => $key, 'kind' => $kind, 'canon' => (int) $canon, 'ids' => array_map( 'intval', $ids ), 'files' => $files, 'save' => $save ];
    }

    public function ajax_dup_report() {
        $this->auth();
        $rep = $this->opt_get( 'tugaimco_dup_report' );
        $idx = $this->opt_get( 'tugaimco_mg_index' );
        wp_send_json_success( [
            'groups' => is_array( $rep ) ? $rep['groups'] : [],
            'time'   => is_array( $rep ) ? (int) $rep['time'] : 0,
            'images' => is_array( $rep ) ? (int) $rep['images'] : 0,
            'merged' => is_array( $idx ) ? count( $idx ) : 0,
            'last_backup' => $this->dup_last_backup(),
        ] );
    }

    /** Time of the newest database backup: a download, or a ZIP with a dump made by 2.6.x; 0 when none exists. */
    private function dup_last_backup() {
        $reg = get_option( 'tugaimco_exports', [] );
        $max = (int) get_option( 'tugaimco_db_downloaded', 0 );
        $dir = (string) get_option( 'tugaimco_export_dir', '' );
        $base = $this->base_real();
        foreach ( is_array( $reg ) ? $reg : [] as $e ) {
            if ( ! is_array( $e ) || ! empty( $e['nodb'] ) || empty( $e['parts'][0] ) || ! is_string( $e['parts'][0] ) || ! $dir || ! $base ) {
                continue;
            }
            if ( is_file( $base . '/' . $dir . '/' . basename( $e['parts'][0] ) ) ) {
                $max = max( $max, (int) ( $e['created'] ?? 0 ) );
            }
        }
        return $max;
    }

    /* ------------------------------------------------------------------ */
    /* Start helpers                                                        */
    /* ------------------------------------------------------------------ */

    /** Validates the selected group keys against the stored report; returns the selected groups. */
    private function dup_select_groups() {
        $raw = json_decode( $this->in_str( 'groups' ), true );
        if ( ! is_array( $raw ) || ! $raw ) {
            throw new Exception( esc_html( __( 'No group of duplicates is selected.', 'tugak-image-converter' ) ));
        }
        $rep = $this->opt_get( 'tugaimco_dup_report' );
        if ( ! is_array( $rep ) || empty( $rep['groups'] ) ) {
            throw new Exception( esc_html( __( 'Run the scan first.', 'tugak-image-converter' ) ));
        }
        $by = [];
        foreach ( $rep['groups'] as $g ) {
            $by[ $g['key'] ] = $g;
        }
        $sel = [];
        foreach ( $raw as $k ) {
            if ( ! is_string( $k ) || ! isset( $by[ $k ] ) ) {
                throw new Exception( esc_html( __( 'The selected group is not in the scan report. Run the scan again.', 'tugak-image-converter' ) ));
            }
            $sel[ $k ] = $by[ $k ];
        }
        return array_values( $sel );
    }

    /* ------------------------------------------------------------------ */
    /* Merge: plan                                                          */
    /* ------------------------------------------------------------------ */

    private function ph_dplan( &$job, &$msgs ) {
        $t0  = microtime( true );
        $mo  = $this->opt_get( self::OPT_MAP );
        $map = is_array( $mo ) && isset( $mo['m'] ) ? $mo['m'] : [];
        while ( $job['cursor'] < count( $job['sel'] ) ) {
            $g  = $job['sel'][ $job['cursor'] ];
            $C  = (int) $g['canon'];
            $cf = get_post( $C ) && 'attachment' === get_post_type( $C ) ? $this->dup_att_file( $C ) : false;
            if ( ! $cf ) {
                /* translators: %d is the number of the. */
                throw new Exception( esc_html( sprintf( __( 'Image ID %d (the one to keep) has no file on disk. Nothing was changed.', 'tugak-image-converter' ), $C ) ));
            }
            $crel   = get_post_meta( $C, '_wp_attached_file', true );
            $cfiles = $this->dup_files_of( $C );
            $cm     = wp_get_attachment_metadata( $C );
            $cdir   = dirname( $crel );
            $cdir   = '.' === $cdir ? '' : $cdir . '/';
            $dups   = [];
            foreach ( $g['ids'] as $D ) {
                $D = (int) $D;
                if ( $D === $C || ! get_post( $D ) || 'attachment' !== get_post_type( $D ) ) {
                    continue;
                }
                $df = $this->dup_att_file( $D );
                if ( ! $df ) {
                    /* translators: %d is the number of the. */
                    $msgs[] = [ sprintf( __( 'ID %d: the file is missing, the image is skipped.', 'tugak-image-converter' ), $D ), 'warn' ];
                    continue;
                }
                if ( 'exact' === $g['kind'] && md5_file( $df ) !== md5_file( $cf ) ) {
                    /* translators: %d is the number of the. */
                    $msgs[] = [ sprintf( __( 'ID %d: the file changed since the scan, the image is skipped.', 'tugak-image-converter' ), $D ), 'warn' ];
                    continue;
                }
                $drel = get_post_meta( $D, '_wp_attached_file', true );
                $ddir = dirname( $drel );
                $ddir = '.' === $ddir ? '' : $ddir . '/';
                $dm   = wp_get_attachment_metadata( $D );
                $pairs = [ $drel => $crel ];
                if ( is_array( $dm ) ) {
                    if ( ! empty( $dm['original_image'] ) && is_string( $dm['original_image'] ) ) {
                        $pairs[ $ddir . $dm['original_image'] ] = ( is_array( $cm ) && ! empty( $cm['original_image'] ) ) ? $cdir . $cm['original_image'] : $crel;
                    }
                    foreach ( (array) ( $dm['sizes'] ?? [] ) as $key => $sz ) {
                        if ( ! empty( $sz['file'] ) && is_string( $sz['file'] ) ) {
                            $pairs[ $ddir . $sz['file'] ] = ( is_array( $cm ) && ! empty( $cm['sizes'][ $key ]['file'] ) ) ? $cdir . $cm['sizes'][ $key ]['file'] : $crel;
                        }
                    }
                }
                foreach ( $pairs as $from => $to ) {
                    if ( $from !== $to && $this->rel_ok( $from ) && $this->rel_ok( $to ) && ! in_array( $from, $cfiles, true ) ) {
                        $map[ $from ] = $to;
                    }
                }
                $dups[] = $D;
                $job['dmap'][ $D ] = $C;
            }
            if ( $dups ) {
                $job['plan'][] = [ 'canon' => $C, 'dups' => $dups ];
            }
            $job['cursor']++;
            if ( ! $this->budget_left( $t0 ) ) {
                break;
            }
        }
        $this->opt_set( self::OPT_MAP, [ 'm' => $map ] );
        if ( $job['cursor'] >= count( $job['sel'] ) ) {
            if ( empty( $job['dmap'] ) ) {
                throw new Exception( esc_html( __( 'There is nothing to merge in the selected groups.', 'tugak-image-converter' ) ));
            }
            $job['stats']['total'] = count( $job['dmap'] );
            $job['stats']['done']  = 0;
            $job['phase']          = 'replace';
            $job['cursor']         = 0;
            /* translators: 1: number of duplicates, 2: number of images, 3: number of link. */
            $msgs[] = [ sprintf( __( 'Merge plan: %1$d duplicates into %2$d images to keep, %3$d link mappings.', 'tugak-image-converter' ), count( $job['dmap'] ), count( $job['plan'] ), count( $map ) ), 'ok' ];
        }
    }

    /* ------------------------------------------------------------------ */
    /* Merge: attachment IDs (featured image, wp-image-N, block ids, gallery) */
    /* ------------------------------------------------------------------ */

    private function dup_remap_content( $c, $dm ) {
        $c = preg_replace_callback( '~wp-image-(\d+)(?!\d)~', function ( $m ) use ( $dm ) {
            return isset( $dm[ (int) $m[1] ] ) ? 'wp-image-' . $dm[ (int) $m[1] ] : $m[0];
        }, $c );
        $c = preg_replace_callback( '~(<!-- wp:(?:image|cover|media-text|file|audio|video|gallery)\s)(\{[^\n]*?\})(\s*/?-->)~', function ( $m ) use ( $dm ) {
            $j = preg_replace_callback( '~("(?:id|mediaId)":)(\d+)(?!\d)~', function ( $x ) use ( $dm ) {
                return isset( $dm[ (int) $x[2] ] ) ? $x[1] . $dm[ (int) $x[2] ] : $x[0];
            }, $m[2] );
            // galleries saved by older WordPress versions keep the list of images in the block itself
            $j = preg_replace_callback( '~("ids":\[)([0-9,\s"]+)(\])~', function ( $x ) use ( $dm ) {
                return $x[1] . $this->dup_remap_numbers( $x[2], $dm ) . $x[3];
            }, $j );
            return $m[1] . $j . $m[3];
        }, $c );
        $c = preg_replace_callback( '~(\[gallery[^\]]*?\sids=")([0-9,\s]+)(")~', function ( $m ) use ( $dm ) {
            $ids = array_map( function ( $i ) use ( $dm ) {
                $i = (int) trim( $i );
                return isset( $dm[ $i ] ) ? $dm[ $i ] : $i;
            }, explode( ',', $m[2] ) );
            return $m[1] . implode( ',', $ids ) . $m[3];
        }, $c );
        return preg_replace_callback( '~(<img\b[^>]*?\sdata-id=["\'])(\d+)(["\'])~', function ( $m ) use ( $dm ) {
            return $m[1] . $this->dup_remap_numbers( $m[2], $dm ) . $m[3];
        }, $c );
    }

    private function dup_remap_numbers( $s, $dm ) {
        return preg_replace_callback( '~\d+~', function ( $m ) use ( $dm ) {
            return isset( $dm[ (int) $m[0] ] ) ? $dm[ (int) $m[0] ] : $m[0];
        }, $s );
    }

    /** List of IDs with the duplicates replaced; the kept image is not listed twice because of it. */
    private function dup_remap_list( $ids, $dm ) {
        $out = [];
        foreach ( $ids as $i ) {
            $i   = (int) $i;
            $new = isset( $dm[ $i ] ) ? (int) $dm[ $i ] : $i;
            if ( $new === $i || ! in_array( $new, array_merge( $out, array_map( 'intval', $ids ) ), true ) ) {
                $out[] = $new;
            }
        }
        return $out;
    }

    /** Places outside post content that are known to hold an attachment ID: WooCommerce, site icon, logo and widgets. */
    private function dup_remap_known( $dm ) {
        global $wpdb;
        foreach ( $dm as $D => $C ) {
            $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_key = '_thumbnail_id' AND meta_value = %s", (string) $C, (string) $D ) );
            $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->termmeta} SET meta_value = %s WHERE meta_key = 'thumbnail_id' AND meta_value = %s", (string) $C, (string) $D ) );
        }
        $rows = $wpdb->get_results( "SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_product_image_gallery' AND meta_value <> ''", ARRAY_A );
        foreach ( (array) $rows as $r ) {
            $ids = array_map( 'intval', explode( ',', (string) $r['meta_value'] ) );
            if ( array_intersect_key( $dm, array_flip( $ids ) ) ) {
                $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_id = %d AND meta_value = %s", implode( ',', $this->dup_remap_list( $ids, $dm ) ), $r['meta_id'], $r['meta_value'] ) );
            }
        }
        wp_cache_flush();
        foreach ( [ 'site_icon', 'site_logo' ] as $name ) { // site_logo: the copy of the theme's logo kept by the Site Logo block
            $id = (int) get_option( $name );
            if ( isset( $dm[ $id ] ) ) {
                update_option( $name, $dm[ $id ] );
            }
        }
        $mods = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'theme_mods_' ) . '%' ) );
        foreach ( (array) $mods as $name ) {
            $v = get_option( $name );
            if ( is_array( $v ) && isset( $v['custom_logo'] ) && is_scalar( $v['custom_logo'] ) && isset( $dm[ (int) $v['custom_logo'] ] ) ) {
                $v['custom_logo'] = $dm[ (int) $v['custom_logo'] ];
                update_option( $name, $v );
            }
        }
        foreach ( [ 'widget_media_image', 'widget_media_gallery', 'widget_block', 'widget_text', 'widget_custom_html' ] as $name ) {
            $v   = get_option( $name );
            $new = $v;
            foreach ( is_array( $v ) ? $v : [] as $n => $w ) {
                if ( ! is_array( $w ) ) {
                    continue;
                }
                if ( isset( $w['attachment_id'] ) && is_scalar( $w['attachment_id'] ) && isset( $dm[ (int) $w['attachment_id'] ] ) ) {
                    $new[ $n ]['attachment_id'] = $dm[ (int) $w['attachment_id'] ];
                }
                if ( isset( $w['ids'] ) && is_array( $w['ids'] ) && array_intersect_key( $dm, array_flip( array_map( 'intval', $w['ids'] ) ) ) ) {
                    $new[ $n ]['ids'] = $this->dup_remap_list( $w['ids'], $dm );
                }
                foreach ( [ 'content', 'text' ] as $k ) {
                    if ( isset( $w[ $k ] ) && is_string( $w[ $k ] ) ) {
                        $new[ $n ][ $k ] = $this->dup_remap_content( $w[ $k ], $dm );
                    }
                }
            }
            if ( $new !== $v ) {
                update_option( $name, $new );
            }
        }
    }

    /* ------------------------------------------------------------------ */
    /* Merge: is a duplicate still used by its ID anywhere else?            */
    /* ------------------------------------------------------------------ */

    /** Tables that can hold an attachment ID. Work data of WordPress and numbers that are never an image are left out. */
    private function dup_ref_tables() {
        global $wpdb;
        return [
            [ 't' => $wpdb->posts, 'pk' => 'ID', 'key' => 'post_type', 'val' => 'post_content', 'own' => 'ID', 'where' => "post_type <> 'revision'" ],
            [ 't' => $wpdb->postmeta, 'pk' => 'meta_id', 'key' => 'meta_key', 'val' => 'meta_value', 'own' => 'post_id', 'where' => "meta_key NOT LIKE '%tugaimco%' AND meta_key NOT IN ('_wp_attachment_metadata','_wp_attached_file','_wp_attachment_backup_sizes','_edit_last','_edit_lock','_wp_trash_meta_time','_price','_regular_price','_sale_price','_stock','total_sales')" ],
            [ 't' => $wpdb->termmeta, 'pk' => 'meta_id', 'key' => 'meta_key', 'val' => 'meta_value', 'own' => '0', 'where' => '1=1' ],
            [ 't' => $wpdb->usermeta, 'pk' => 'umeta_id', 'key' => 'meta_key', 'val' => 'meta_value', 'own' => '0', 'where' => "meta_key NOT IN ('session_tokens','community-events-location') AND meta_key NOT LIKE '%capabilities' AND meta_key NOT LIKE '%user_level' AND meta_key NOT LIKE '%user-settings%'" ],
            [ 't' => $wpdb->options, 'pk' => 'option_id', 'key' => 'option_name', 'val' => 'option_value', 'own' => '0', 'where' => "option_name NOT LIKE '%transient%' AND option_name NOT LIKE '%tugaimco%' AND option_name NOT IN ('cron','rewrite_rules','db_version','initial_db_version')" ],
        ];
    }

    /** Numbers from $dm that occur in $s as whole numbers (quick filter before the value is looked into). */
    private function dup_numbers_in( $s, $dm ) {
        $hit = [];
        if ( preg_match_all( '~(?<![0-9])[1-9][0-9]*(?![0-9])~', $s, $m ) ) {
            foreach ( $m[0] as $n ) {
                if ( isset( $dm[ (int) $n ] ) ) {
                    $hit[ (int) $n ] = true;
                }
            }
        }
        return array_keys( $hit );
    }

    /**
     * Does the name of a field say that its value is a size, price, count or date? The last word decides: "image_width"
     * is a number, "country_flag", "stock_photo" or "size_id" may hold an image. Sides and devices at the end do not count.
     */
    private function dup_number_key( $key ) {
        $k = strtolower( (string) preg_replace( '~(?<=[a-z0-9])(?=[A-Z])~', '_', (string) $key ) );
        $k = trim( (string) preg_replace( '~[^a-z0-9]+~', '_', $k ), '_' );
        $k = (string) preg_replace( '~(?:_(?:top|right|bottom|left|w|h|x|y|px|min|max|mobile|tablet|desktop|laptop|widescreen|\d+))+$~', '', $k );
        return 1 === preg_match( '~(?:^|_)(?:(?:max|min|font|line)?(?:width|height|size)|count|per_page|per_rss|limit|(?:date)?time|timestamp|date|version|price|qty|stock|order|position|padding|margin|quality|duration|speed|opacity|year|seconds|minutes|hours|days|weeks|months|percent|amount)s?$~', $k );
    }

    /** A list under "gallery_order" or "positions" can be a list of images, a list under "sizes" cannot. */
    private function dup_list_key( $key ) {
        return (string) preg_replace( '~(?:order|position)s?$~i', '', (string) $key );
    }

    /**
     * IDs of duplicates that $v refers to. Careful on purpose: a number that only looks like an ID keeps a duplicate
     * in the library, a missed one would break an image on the site.
     */
    private function dup_refs_in( $v, $key, $dm, $depth = 0 ) {
        if ( is_int( $v ) ) {
            $v = (string) $v;
        }
        if ( is_object( $v ) ) {
            $v = (array) $v;
        }
        $out = [];
        if ( is_array( $v ) ) {
            if ( $depth > 30 ) {
                return [];
            }
            foreach ( $v as $k => $x ) {
                foreach ( $this->dup_refs_in( $x, is_int( $k ) ? $this->dup_list_key( $key ) : $k, $dm, $depth + 1 ) as $D ) {
                    $out[ $D ] = true;
                }
            }
            return array_keys( $out );
        }
        if ( ! is_string( $v ) || '' === $v ) {
            return [];
        }
        $cand = $this->dup_numbers_in( $v, $dm );
        if ( ! $cand ) {
            return [];
        }
        if ( preg_match( '~^[\s0-9,;|]+$~', $v ) ) { // one number or a list of numbers
            return $this->dup_number_key( ctype_digit( trim( $v ) ) ? $key : $this->dup_list_key( $key ) ) ? [] : $cand;
        }
        if ( $depth < 30 ) {
            $d = null;
            if ( is_serialized( $v ) ) {
                $d = @unserialize( trim( $v ), [ 'allowed_classes' => false ] );
            } elseif ( in_array( ltrim( $v )[0] ?? '', [ '{', '[' ], true ) ) {
                $d = json_decode( $v, true );
            }
            if ( is_array( $d ) || is_object( $d ) ) {
                return $this->dup_refs_in( $d, $key, $dm, $depth + 1 );
            }
        }
        // text: block attributes, shortcode and HTML attributes
        $text = false !== strpos( $v, '&quot;' ) ? str_replace( '&quot;', '"', $v ) : $v;
        $name = '[\w-]*(?:id|ids|image|images|img|media|logo|icon|photo|photos|gallery|include|thumbnail|background|bg)[\w-]*';
        foreach ( [ '~"' . $name . '"\s*:\s*(\[[^\]]*\]|"[\d,\s]+"|\d+)~i', '~(?<![\w-])' . $name . '\s*=\s*(["\'][\d,\s]+["\'])~i' ] as $re ) {
            if ( preg_match_all( $re, $text, $m ) ) {
                foreach ( $this->dup_numbers_in( implode( ' ', $m[1] ), $dm ) as $D ) {
                    $out[ $D ] = true;
                }
            }
        }
        return array_keys( $out );
    }

    private function dup_note_ref( &$job, $D, $place ) {
        $have = (array) ( $job['refs'][ $D ] ?? [] );
        if ( count( $have ) < 3 ) {
            $have[] = $place;
        }
        $job['refs'][ $D ] = $have;
    }

    /** Phase drefs: read-only. Looks for IDs of the duplicates in all places the plugin does not rewrite. */
    private function ph_drefs( &$job, &$msgs ) {
        global $wpdb;
        $t0     = microtime( true );
        $dm     = array_map( 'intval', (array) $job['dmap'] );
        $tables = $this->dup_ref_tables();
        $limit  = max( 1, (int) apply_filters( 'tugaimco_ref_rows', 500 ) );
        $job['rt'] = (int) ( $job['rt'] ?? 0 );
        do {
            if ( $job['rt'] >= count( $tables ) ) {
                unset( $job['rt'] );
                $job['phase']         = 'dfiles';
                $job['cursor']        = 0;
                $job['stats']['done'] = 0;
                return;
            }
            $tb = $tables[ $job['rt'] ];
            // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- identifiers and conditions are the constants of dup_ref_tables(); values go through prepare().
            $lens = $wpdb->get_results( $wpdb->prepare( "SELECT {$tb['pk']} AS pk, {$tb['key']} AS k, COALESCE(LENGTH({$tb['val']}),0) AS ln FROM {$tb['t']} WHERE {$tb['pk']} > %d AND ({$tb['where']}) ORDER BY {$tb['pk']} ASC LIMIT %d", (int) $job['cursor'], $limit ), ARRAY_A );
            if ( null === $lens || $wpdb->last_error ) {
                /* translators: %s is the text value after "error". */
                throw new Exception( esc_html( sprintf( __( 'DB read error: %s', 'tugak-image-converter' ), $wpdb->last_error ) ) );
            }
            if ( ! $lens ) {
                $job['rt']++;
                $job['cursor'] = 0;
                continue;
            }
            $pks = [];
            $sum = 0;
            foreach ( $lens as $l ) {
                $pk = (int) $l['pk'];
                if ( (int) $l['ln'] > 16 * MB_IN_BYTES ) {
                    if ( $pks ) {
                        break;
                    }
                    // too large to load: the database itself looks for the number
                    foreach ( array_keys( $dm ) as $D ) {
                        if ( $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$tb['t']} WHERE {$tb['pk']} = %d AND {$tb['val']} LIKE %s", $pk, '%' . (int) $D . '%' ) ) ) {
                            $this->dup_note_ref( $job, $D, $tb['t'] . '#' . $pk . ' (' . $l['k'] . ')' );
                        }
                    }
                    $job['cursor'] = $pk;
                    continue 2;
                }
                if ( $pks && $sum + (int) $l['ln'] > 4 * MB_IN_BYTES ) {
                    break;
                }
                $pks[] = $pk;
                $sum  += (int) $l['ln'];
            }
            $rows = $wpdb->get_results( "SELECT {$tb['pk']} AS pk, {$tb['key']} AS k, {$tb['own']} AS own, {$tb['val']} AS v FROM {$tb['t']} WHERE {$tb['pk']} IN (" . implode( ',', $pks ) . ')', ARRAY_A );
            if ( null === $rows || $wpdb->last_error ) {
                /* translators: %s is the text value after "error". */
                throw new Exception( esc_html( sprintf( __( 'DB read error: %s', 'tugak-image-converter' ), $wpdb->last_error ) ) );
            }
            // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
            foreach ( $rows as $r ) {
                if ( isset( $dm[ (int) $r['own'] ] ) ) {
                    continue; // the duplicate's own record
                }
                $key  = $wpdb->posts === $tb['t'] ? 'content' : (string) $r['k'];
                $refs = $this->dup_refs_in( (string) $r['v'], $key, $dm );
                if ( $refs && $wpdb->postmeta === $tb['t'] && 'revision' === get_post_type( (int) $r['own'] ) ) {
                    continue;
                }
                foreach ( $refs as $D ) {
                    $this->dup_note_ref( $job, $D, $tb['t'] . '#' . (int) $r['pk'] . ' (' . mb_substr( (string) $r['k'], 0, 60 ) . ')' );
                }
            }
            $job['cursor'] = end( $pks );
        } while ( $this->budget_left( $t0 ) );
    }

    private function ph_dids( &$job, &$msgs ) {
        global $wpdb;
        $t0 = microtime( true );
        $dm = array_map( 'intval', (array) $job['dmap'] );
        if ( empty( $job['didone'] ) ) {
            $this->dup_remap_known( $dm );
            $job['didone'] = true;
            wp_cache_flush();
        }
        $changed = 0;
        do {
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content FROM {$wpdb->posts} WHERE ID > %d AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s) ORDER BY ID ASC LIMIT 50", (int) $job['cursor'], '%wp-image-%', '%<!-- wp:%', '%[gallery%' ), ARRAY_A );
            if ( ! $rows ) {
                if ( ! empty( $job['residual'] ) ) {
                    /* translators: 1: number of database rows, 2: list of the rows. */
                    $msgs[] = [ sprintf( __( '%1$d database rows could not be changed safely (%2$s). The duplicate files were therefore NOT removed; check the site.', 'tugak-image-converter' ), (int) $job['residual'], implode( ', ', (array) ( $job['resid_rows'] ?? [] ) ) ), 'warn' ];
                    $job['phase'] = 'done';
                    return;
                }
                $job['phase']  = 'drefs';
                $job['cursor'] = 0;
                $job['stats']['done'] = 0;
                $msgs[] = [ __( 'Attachment IDs in content were updated.', 'tugak-image-converter' ), 'ok' ];
                return;
            }
            foreach ( $rows as $r ) {
                $job['cursor'] = (int) $r['ID'];
                $new = $this->dup_remap_content( $r['post_content'], $dm );
                if ( $new !== $r['post_content'] ) {
                    $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_content = %s WHERE ID = %d AND post_content = %s", $new, $r['ID'], $r['post_content'] ) );
                    clean_post_cache( (int) $r['ID'] );
                    $changed++;
                }
            }
        } while ( $this->budget_left( $t0 ) );
    }

    /* ------------------------------------------------------------------ */
    /* Merge: move duplicate files to backup and remove duplicate attachments */
    /* ------------------------------------------------------------------ */

    private function dup_mg_index( $set = null ) {
        $i = $this->opt_get( 'tugaimco_mg_index' );
        $i = is_array( $i ) ? array_values( array_unique( array_map( 'intval', $i ) ) ) : [];
        if ( null !== $set ) {
            $set = array_values( array_unique( array_map( 'intval', $set ) ) );
            if ( $set ) {
                $this->opt_set( 'tugaimco_mg_index', $set );
            } else {
                $this->opt_del( 'tugaimco_mg_index' );
            }
            return $set;
        }
        return $i;
    }

    private function dup_merge_one( $D, $C, &$msgs ) {
        global $wpdb;
        if ( ! $this->dup_att_file( $C ) ) {
            /* translators: %d is the number of the. */
            throw new Exception( esc_html( sprintf( __( 'Image ID %d (the one to keep) has no file on disk. Nothing was changed.', 'tugak-image-converter' ), $C ) ));
        }
        $post = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d", $D ), ARRAY_A );
        $rec = $this->opt_get( 'tugaimco_mg_' . $D );
        if ( ! $post ) {
            if ( is_array( $rec ) ) {
                $this->dup_drop_rows( $D ); // an earlier step ended before its last queries
            }
            return true; // already merged earlier (resumed run)
        }
        $cfiles = $this->dup_files_of( $C );
        $files  = [];
        $shared = tugaimco_files_used_elsewhere( $D, $this->dup_files_of( $D ) );
        foreach ( $this->dup_files_of( $D ) as $rel ) {
            if ( in_array( $rel, $cfiles, true ) ) {
                continue;
            }
            if ( 0 === strpos( $rel, (string) get_option( self::OPT_BDIR ) . '/' ) ) {
                continue;
            }
            $abs    = $this->abs_from_rel( $rel );
            $real   = $abs ? $this->safe_file( $abs ) : false;
            if ( $real && ! in_array( $rel, $shared, true ) ) {
                $files[ $rel ] = $real;
            }
        }
        $bk    = 'merged/' . $D; // its own folder per merged image: a later merge of the same file name cannot overwrite this backup
        $root  = $this->backup_root( true ) . '/' . $bk;
        // a step that ended in the middle: files it already moved belong to this merge too
        $done = [];
        if ( is_array( $rec ) && $this->dup_bk_dir( $rec, $D ) === $bk ) {
            foreach ( (array) $rec['files'] as $rel ) {
                if ( $this->rel_ok( $rel ) && ! isset( $files[ $rel ] ) && is_file( $root . '/' . $rel ) ) {
                    $done[] = $rel;
                }
            }
        }
        // The list and the record come first: whatever happens later, Undo knows every file and can finish or return the work.
        $idx = $this->dup_mg_index();
        if ( ! in_array( $D, $idx, true ) ) {
            $idx[] = $D;
            $this->dup_mg_index( $idx );
        }
        $meta = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d", $D ), ARRAY_A );
        $tr   = $wpdb->get_results( $wpdb->prepare( "SELECT term_taxonomy_id, term_order FROM {$wpdb->term_relationships} WHERE object_id = %d", $D ), ARRAY_A );
        $this->opt_set( 'tugaimco_mg_' . $D, [ 'id' => $D, 'canon' => $C, 'post' => $post, 'meta' => $meta, 'tr' => $tr, 'files' => array_merge( $done, array_keys( $files ) ), 'bk' => $bk, 'time' => time() ] );
        $saved = $this->opt_get( 'tugaimco_mg_' . $D );
        if ( ! is_array( $saved ) || count( (array) ( $saved['files'] ?? [] ) ) !== count( $done ) + count( $files ) ) {
            return false; // without a record nothing is moved
        }
        foreach ( $files as $rel => $real ) {
            if ( ! $this->move_file( $real, $root . '/' . $rel ) ) {
                if ( $this->dup_undo_one( $D, $this->opt_get( 'tugaimco_mg_' . $D ) ) ) {
                    $this->dup_mg_index( array_diff( $this->dup_mg_index(), [ $D ] ) );
                }
                return false;
            }
        }
        $wpdb->delete( $wpdb->posts, [ 'ID' => $D ] );
        $this->dup_drop_rows( $D );
        clean_post_cache( $D );
        return true;
    }

    private function dup_drop_rows( $D ) {
        global $wpdb;
        $wpdb->delete( $wpdb->postmeta, [ 'post_id' => $D ] );
        $wpdb->delete( $wpdb->term_relationships, [ 'object_id' => $D ] );
    }

    /**
     * Returns one merged image: files and library entry. Safe to repeat after an interruption at any point; on failure
     * nothing is changed and the record stays. An entry that still exists (interrupted merge) only gets its files back.
     */
    private function dup_undo_one( $D, $rec ) {
        global $wpdb;
        if ( ! is_array( $rec ) || ! isset( $rec['files'], $rec['post'], $rec['meta'], $rec['tr'] ) ) {
            return false;
        }
        $exists = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d", $D ) );
        $root   = $this->backup_root( false ) . '/' . $this->dup_bk_dir( $rec, $D );
        $move   = [];
        foreach ( (array) $rec['files'] as $rel ) {
            $dest = $this->abs_from_rel( $rel );
            if ( ! $dest ) {
                return false;
            }
            if ( is_file( $root . '/' . $rel ) ) {
                if ( file_exists( $dest ) ) {
                    return false;
                }
                $move[ $rel ] = $dest;
            } elseif ( ! is_file( $dest ) || ( ! $exists && empty( $rec['undo'] ) ) ) {
                return false; // neither in the backup nor returned by an earlier, interrupted undo
            }
        }
        if ( ! $exists && empty( $rec['undo'] ) ) {
            $rec['undo'] = 1;
            $this->opt_set( 'tugaimco_mg_' . $D, $rec );
        }
        $moved = [];
        foreach ( $move as $rel => $dest ) {
            if ( ! $this->move_file( $root . '/' . $rel, $dest ) ) {
                foreach ( $moved as $r ) {
                    $this->move_file( $move[ $r ], $root . '/' . $r );
                }
                return false;
            }
            $moved[] = $rel;
        }
        if ( ! $exists ) {
            // the entry itself comes last: while it is missing, the next attempt starts again and adds nothing twice
            $this->dup_drop_rows( $D );
            foreach ( $rec['meta'] as $m ) {
                $wpdb->insert( $wpdb->postmeta, [ 'post_id' => $D, 'meta_key' => $m['meta_key'], 'meta_value' => $m['meta_value'] ] );
            }
            foreach ( $rec['tr'] as $t ) {
                $wpdb->insert( $wpdb->term_relationships, [ 'object_id' => $D, 'term_taxonomy_id' => $t['term_taxonomy_id'], 'term_order' => $t['term_order'] ] );
            }
            if ( ! $wpdb->insert( $wpdb->posts, $rec['post'] ) ) {
                return false;
            }
        }
        clean_post_cache( $D );
        $this->opt_del( 'tugaimco_mg_' . $D );
        $this->dup_rm_empty( $this->backup_root( false ) . '/merged/' . (int) $D );
        return true;
    }

    private function ph_dfiles( &$job, &$msgs ) {
        $t0   = microtime( true );
        $flat = [];
        foreach ( $job['plan'] as $p ) {
            foreach ( $p['dups'] as $D ) {
                $flat[] = [ (int) $D, (int) $p['canon'] ];
            }
        }
        while ( $job['cursor'] < count( $flat ) ) {
            list( $D, $C ) = $flat[ $job['cursor'] ];
            if ( ! empty( $job['refs'][ $D ] ) ) {
                $job['stats']['failed']++;
                /* translators: 1: attachment ID, 2: places in the database. */
                $msgs[] = [ sprintf( __( 'ID %1$d: something on the site still uses this copy by its ID (%2$s), so it stays in the media library.', 'tugak-image-converter' ), $D, implode( ', ', $job['refs'][ $D ] ) ), 'warn' ];
            } elseif ( $this->dup_merge_one( $D, $C, $msgs ) ) {
                $job['stats']['ok']++;
            } else {
                $job['stats']['failed']++;
                /* translators: %d is the number of the. */
                $msgs[] = [ sprintf( __( 'ID %d: the files could not be moved to the backup, the image is left in place.', 'tugak-image-converter' ), $D ), 'err' ];
            }
            $job['cursor']++;
            $job['stats']['done']++;
            if ( ! $this->budget_left( $t0 ) ) {
                return;
            }
        }
        wp_cache_flush();
        $job['phase'] = 'done';
    }

    /* ------------------------------------------------------------------ */
    /* Undo and purge                                                       */
    /* ------------------------------------------------------------------ */

    /** Next merged image that was not tried in this run yet; 0 = none. */
    private function dup_next_merged( $job ) {
        $left = array_values( array_diff( $this->dup_mg_index(), array_map( 'intval', (array) ( $job['tried'] ?? [] ) ) ) );
        return $left ? (int) $left[0] : 0;
    }

    private function ph_dundo( &$job, &$msgs ) {
        $t0 = microtime( true );
        while ( $D = $this->dup_next_merged( $job ) ) {
            if ( $this->dup_undo_one( $D, $this->opt_get( 'tugaimco_mg_' . $D ) ) ) {
                $this->dup_mg_index( array_diff( $this->dup_mg_index(), [ $D ] ) );
                $job['stats']['ok']++;
            } elseif ( $this->dup_undo_finished( $D ) ) {
                $this->dup_mg_index( array_diff( $this->dup_mg_index(), [ $D ] ) );
                $job['stats']['ok']++;
            } else {
                $job['tried'][] = $D; // the record stays, the undo can be repeated
                $job['stats']['failed']++;
                /* translators: %d is the number of cannot. */
                $msgs[] = [ sprintf( __( 'ID %d cannot be restored (the backup files are missing or the names are taken).', 'tugak-image-converter' ), $D ), 'err' ];
            }
            $job['stats']['done']++;
            if ( ! $this->budget_left( $t0 ) ) {
                return;
            }
        }
        wp_cache_flush();
        $job['phase'] = 'done';
    }

    /** The undo ended after its last query but before the list was updated: no record, the entry is back. */
    private function dup_undo_finished( $D ) {
        global $wpdb;
        return ! is_array( $this->opt_get( 'tugaimco_mg_' . $D ) ) && $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d", $D ) );
    }

    private function ph_dpurge( &$job, &$msgs ) {
        global $wpdb;
        $t0   = microtime( true );
        $merged = $this->backup_root( false ) . '/merged';
        while ( $D = $this->dup_next_merged( $job ) ) {
            $rec = $this->opt_get( 'tugaimco_mg_' . $D );
            if ( is_array( $rec ) && $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d", $D ) ) ) {
                // interrupted merge: the entry is still in the library, so these are its only files
                if ( $this->dup_undo_one( $D, $rec ) ) {
                    $this->dup_mg_index( array_diff( $this->dup_mg_index(), [ $D ] ) );
                } else {
                    $job['tried'][] = $D;
                    $job['stats']['failed']++;
                    /* translators: %d is the number of cannot. */
                    $msgs[] = [ sprintf( __( 'ID %d cannot be restored (the backup files are missing or the names are taken).', 'tugak-image-converter' ), $D ), 'err' ];
                }
                $job['stats']['done']++;
                continue;
            }
            $root = $this->backup_root( false ) . '/' . $this->dup_bk_dir( $rec, $D );
            if ( is_array( $rec ) ) {
                foreach ( (array) $rec['files'] as $rel ) {
                    if ( $this->rel_ok( $rel ) && is_file( $root . '/' . $rel ) && ! is_link( $root . '/' . $rel ) ) {
                        @unlink( $root . '/' . $rel );
                    }
                }
                $this->dup_drop_originals( $D, $rec );
            }
            $this->opt_del( 'tugaimco_mg_' . $D );
            $this->dup_mg_index( array_diff( $this->dup_mg_index(), [ $D ] ) );
            $job['stats']['ok']++;
            $job['stats']['done']++;
            if ( ! $this->budget_left( $t0 ) ) {
                return;
            }
        }
        $this->dup_rm_empty( $merged );
        $job['phase'] = 'done';
    }

    /** A merged copy that was converted before: its originals in the backup were kept for Undo only. */
    private function dup_drop_originals( $D, $rec ) {
        $files = [];
        foreach ( (array) ( $rec['meta'] ?? [] ) as $m ) {
            if ( self::META === ( $m['meta_key'] ?? '' ) ) {
                $bk    = maybe_unserialize( $m['meta_value'] );
                $files = is_array( $bk ) && isset( $bk['old_files'] ) && is_array( $bk['old_files'] ) ? array_filter( $bk['old_files'], [ $this, 'rel_ok' ] ) : [];
            }
        }
        $dir   = $this->backup_root( false ) . '/' . (int) $D;
        $heirs = $files ? tugaimco_rollback_heirs( $D, $files ) : [];
        foreach ( $files as $rel ) {
            if ( ! isset( $heirs[ $rel ] ) && is_file( $dir . '/' . $rel ) && ! is_link( $dir . '/' . $rel ) ) {
                @unlink( $dir . '/' . $rel );
            }
        }
        $this->dup_rm_empty( $dir );
    }

    /** Backup sub-folder of a merge record (records written before 2.6.2 used the shared "merged" folder). */
    private function dup_bk_dir( $rec, $id ) {
        $bk = is_array( $rec ) && isset( $rec['bk'] ) ? (string) $rec['bk'] : '';
        return preg_match( '~^merged/' . (int) $id . '$~', $bk ) ? $bk : 'merged';
    }

    private function dup_rm_empty( $dir ) {
        if ( ! is_dir( $dir ) || is_link( $dir ) ) {
            return;
        }
        foreach ( (array) scandir( $dir ) as $f ) {
            if ( '.' !== $f && '..' !== $f && is_dir( $dir . '/' . $f ) && ! is_link( $dir . '/' . $f ) ) {
                $this->dup_rm_empty( $dir . '/' . $f );
            }
        }
        @rmdir( $dir );
    }
}
