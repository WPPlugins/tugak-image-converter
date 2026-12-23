<?php
/**
 * Tugak Image Converter – presmerovanie starých adresí obrázkov (301).
 *
 * Načíta sa na verejnej časti webu iba vtedy, keď plugin odstránil staré súbory z uploads (option `tugaimco_redirects` = 1).
 * Pracuje výlučne pri odpovedi 404 na adresu pod uploads s príponou .jpg/.jpeg/.png; inak nerobí nič.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Nová adresa pre starú adresu obrázka, alebo '' keď nie je čo presmerovať.
 * Čistá funkcia (nič nevypisuje, nepresmeruje) – kvôli testom.
 *
 * @param string $request_path Cesta z požiadavky (bez query).
 */
function tugaimco_old_image_target( $request_path ) {
    global $wpdb;
    if ( ! is_string( $request_path ) || '' === $request_path ) {
        return '';
    }
    $u         = wp_upload_dir( null, false );
    $base_path = rtrim( (string) wp_parse_url( $u['baseurl'], PHP_URL_PATH ), '/' ) . '/';
    $path      = rawurldecode( $request_path );
    if ( 0 !== strpos( $path, $base_path ) ) {
        return '';
    }
    $rel = substr( $path, strlen( $base_path ) );
    if ( '' === $rel || strlen( $rel ) > 400 || '/' === $rel[0] || false !== strpos( $rel, '..' ) || false !== strpos( $rel, "\0" ) || false !== strpos( $rel, '\\' ) || ! preg_match( '~\.(jpe?g|png)$~i', $rel ) ) {
        return '';
    }
    $ext_cache = wp_using_ext_object_cache();
    if ( $ext_cache ) {
        $hit = wp_cache_get( md5( $rel ), 'tugaimco_redirects' );
        if ( false !== $hit ) {
            return (string) $hit;
        }
    }
    $target = '';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- one bounded lookup on a real 404 only; the result is cached when an external object cache exists.
    $ids    = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ( %s, %s ) AND meta_value LIKE %s LIMIT 5", '_tugaimco_redirects', '_tugaimco_bk2', '%' . $wpdb->esc_like( $rel ) . '%' ) );
    foreach ( (array) $ids as $id ) {
        $map = get_post_meta( (int) $id, '_tugaimco_redirects', true );
        if ( ! is_array( $map ) ) {
            // zálohy z čias pred touto funkciou: mapa je v zázname zálohy, platí, keď sú súbory presunuté
            $bk  = get_post_meta( (int) $id, '_tugaimco_bk2', true );
            $map = ( is_array( $bk ) && 'cleaned' === ( $bk['state'] ?? '' ) && isset( $bk['map'] ) && is_array( $bk['map'] ) ) ? $bk['map'] : [];
        }
        $new = isset( $map[ $rel ] ) && is_string( $map[ $rel ] ) ? $map[ $rel ] : '';
        if ( '' === $new || $new === $rel || '/' === $new[0] || false !== strpos( $new, '..' ) || false !== strpos( $new, "\0" ) || false !== strpos( $new, '\\' ) ) {
            continue;
        }
        if ( ! is_file( $u['basedir'] . '/' . $new ) ) {
            continue; // cieľ neexistuje, 404 ostáva
        }
        $target = trailingslashit( $u['baseurl'] ) . implode( '/', array_map( 'rawurlencode', explode( '/', $new ) ) );
        break;
    }
    if ( $ext_cache ) {
        wp_cache_set( md5( $rel ), $target, 'tugaimco_redirects', HOUR_IN_SECONDS );
    }
    return $target;
}

function tugaimco_old_image_redirect() {
    if ( ! is_404() ) {
        return;
    }
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only the path is used, as a read-only lookup key (prepare + esc_like, validated against uploads); sanitize_text_field() would strip %xx sequences from file names.
    $uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
    $target = tugaimco_old_image_target( (string) wp_parse_url( $uri, PHP_URL_PATH ) );
    if ( '' !== $target ) {
        wp_safe_redirect( $target, 301, 'Tugak Image Converter' );
        exit;
    }
}
add_action( 'template_redirect', 'tugaimco_old_image_redirect', 1 );
