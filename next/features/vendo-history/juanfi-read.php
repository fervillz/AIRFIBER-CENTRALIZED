<?php
/**
 * JuanFi ESP8266 read-only sales lookup for VENDO results.
 *
 * Configure shared login credentials in wp-config.php (outside Git):
 * define( 'AFC_JUANFI_USERNAME', 'your-admin-user' );
 * define( 'AFC_JUANFI_PASSWORD', 'your-new-password' );
 *
 * Optional legacy per-device X-Token overrides can still be supplied as
 * AFC_JUANFI_TOKENS. No reset functions are called.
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
    $username = defined( 'AFC_JUANFI_USERNAME' ) && is_string( AFC_JUANFI_USERNAME ) ? AFC_JUANFI_USERNAME : '';
    $password = defined( 'AFC_JUANFI_PASSWORD' ) && is_string( AFC_JUANFI_PASSWORD ) ? AFC_JUANFI_PASSWORD : '';
    $shared_login = '' !== $username && '' !== $password;
    if ( ! $shared_login && empty( $tokens ) ) {
        wp_send_json_success( array( 'items' => array_fill_keys( $numbers, array( 'status' => 'not_configured' ) ) ) );
    }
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
        $cache_key = 'afc_juanfi_' . md5( $host );
        $cached = get_transient( $cache_key );
        if ( is_array( $cached ) ) {
            $items[ $number ] = $cached;
            continue;
        }
        $token = isset( $tokens[ $host ] ) && is_string( $tokens[ $host ] ) ? trim( $tokens[ $host ] ) : '';
        if ( '' === $token && $shared_login ) {
            // Server-side login: per-device X-Token from the verified JuanFi v4.4 API.
            // Never cache or return credentials or tokens to the browser.
            $session_key = 'afc_juanfi_session_' . md5( $host . '|' . $username );
            $token = get_transient( $session_key );
            if ( ! is_string( $token ) || '' === $token ) {
                $login = wp_remote_post( 'http://' . $host . '/validateLogin', array(
                    'timeout' => 3,
                    'redirection' => 0,
                    'headers' => array( 'X-Requested-With' => 'XMLHttpRequest' ),
                    'body' => array(
                        'username' => $username,
                        'password' => $password,
                        'randomToken' => wp_generate_password( 10, false, false ),
                    ),
                ) );
                if ( ! is_wp_error( $login ) && 200 === wp_remote_retrieve_response_code( $login ) ) {
                    $login_body = trim( wp_remote_retrieve_body( $login ) );
                    if ( 0 === strpos( $login_body, 'ok|' ) ) {
                        $candidate = substr( $login_body, 3 );
                        if ( strlen( $candidate ) >= 8 && strlen( $candidate ) <= 256 &&
                            preg_match( '/^[A-Za-z0-9+\/=_-]+$/D', $candidate ) ) {
                            $token = $candidate;
                            set_transient( $session_key, $token, 4 * MINUTE_IN_SECONDS );
                        }
                    }
                }
            }
        }
        if ( ! is_string( $token ) || '' === $token || preg_match( '/[\r\n]/', $token ) ) {
            $items[ $number ] = array( 'status' => $shared_login ? 'unavailable' : 'not_configured' );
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
            if ( $shared_login ) delete_transient( 'afc_juanfi_session_' . md5( $host . '|' . $username ) );
            $items[ $number ] = array( 'status' => 'unavailable' );
            continue;
        }
        $parts = explode( '|', trim( wp_remote_retrieve_body( $response ) ) );
        // Dashboard fields verified against JuanFi firmware v4.4:
        // index 1 Total Sales; index 2 Current Sales.
        if ( count( $parts ) < 10 || ! ctype_digit( $parts[1] ) || ! ctype_digit( $parts[2] ) ||
            ! in_array( 'ESP8266', $parts, true ) ) {
            if ( $shared_login ) delete_transient( 'afc_juanfi_session_' . md5( $host . '|' . $username ) );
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
