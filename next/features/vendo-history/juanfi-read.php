<?php
/**
 * JuanFi ESP8266 read-only sales lookup for VENDO results.
 *
 * Configure a per-device admin session token in wp-config.php:
 * define( 'AFC_JUANFI_TOKENS', array(
 *     '10.3.58.251' => 'YOUR_SESSION_TOKEN',
 * ) );
 *
 * These are X-Token session credentials, NOT the separate remote API key.
 * No reset functions are called. Session tokens may expire.
 */
defined( 'ABSPATH' ) || exit;

add_action( 'wp_ajax_afc_vendo_juanfi', function () {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'message' => 'Access denied.' ), 403 );
    }
    check_ajax_referer( 'afc_vendo_sales', 'nonce' );
    $numbers = isset( $_POST['numbers'] ) && is_array( $_POST['numbers'] ) ? wp_unslash( $_POST['numbers'] ) : array();
    $numbers = array_slice( array_unique( array_filter( array_map( 'intval', $numbers ), static function ( $n ) {
        return $n >= 0 && $n <= 499;
    } ) ), 0, 6 );
    $tokens = defined( 'AFC_JUANFI_TOKENS' ) && is_array( AFC_JUANFI_TOKENS ) ? AFC_JUANFI_TOKENS : array();
    $items = array();
    foreach ( $numbers as $number ) {
        $host = '';
        if ( $number >= 0 && $number <= 98 ) $host = '10.0.' . $number . '.251';
        elseif ( $number >= 201 && $number <= 210 ) $host = '10.2.' . ( $number - 200 ) . '.251';
        elseif ( $number >= 300 && $number <= 399 ) $host = '10.3.' . ( $number - 300 ) . '.251';
        elseif ( $number >= 400 && $number <= 498 ) $host = '10.0.' . ( $number - 400 ) . '.251';
        // Confirmed operator exception: Vendo #332 uses 10.3.23.251.
        if ( 332 === $number ) $host = '10.3.23.251';
        if ( '' === $host ) {
            $items[ $number ] = array( 'status' => 'unavailable' );
            continue;
        }
        $token = isset( $tokens[ $host ] ) && is_string( $tokens[ $host ] ) ? trim( $tokens[ $host ] ) : '';
        if ( '' === $token || preg_match( '/[\r\n]/', $token ) ) {
            $items[ $number ] = array( 'status' => 'not_configured' );
            continue;
        }
        $cache_key = 'afc_juanfi_' . md5( $host );
        $cached = get_transient( $cache_key );
        if ( is_array( $cached ) ) {
            $items[ $number ] = $cached;
            continue;
        }
        $response = wp_remote_get( 'http://' . $host . '/admin/api/dashboard', array(
            'timeout' => 3,
            'redirection' => 0,
            'headers' => array(
                'X-Token' => $token,
                'X-Requested-With' => 'XMLHttpRequest',
                'Accept' => '*/*',
            ),
        ) );
        if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
            $items[ $number ] = array( 'status' => 'unavailable' );
            continue;
        }
        $parts = explode( '|', trim( wp_remote_retrieve_body( $response ) ) );
        // Dashboard fields verified against JuanFi firmware v4.4:
        // index 1 Total Sales; index 2 Current Sales.
        if ( count( $parts ) < 10 || ! ctype_digit( $parts[1] ) || ! ctype_digit( $parts[2] ) ||
            ! in_array( 'ESP8266', $parts, true ) ) {
            $items[ $number ] = array( 'status' => 'unavailable' );
            continue;
        }
        $value = array(
            'status' => 'ok',
            'current' => (int) $parts[2],
            'total' => (int) $parts[1],
        );
        set_transient( $cache_key, $value, 30 );
        $items[ $number ] = $value;
    }
    wp_send_json_success( array( 'items' => $items ) );
} );
