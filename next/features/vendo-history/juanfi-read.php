<?php
/**
 * Read-only JuanFi v4.4 ESP8266 connector. Does not call any reset endpoint.
 * Configure shared credentials privately in wp-config.php:
 * define( 'AFC_JUANFI_USERNAME', 'your-user' );
 * define( 'AFC_JUANFI_PASSWORD', 'your-password' );
 */
defined( 'ABSPATH' ) || exit;

/** Resolve approved JuanFi LAN hosts only; no arbitrary target URLs. */
function afcn_juanfi_host( $number ) {
    $number = (int) $number;
    if ( $number === 332 ) return '10.3.23.251'; // Operator-confirmed exception.
    if ( $number >= 0 && $number <= 98 ) return '10.0.' . $number . '.251';
    if ( $number >= 201 && $number <= 210 ) return '10.2.' . ( $number - 200 ) . '.251';
    if ( $number >= 300 && $number <= 399 ) return '10.3.' . ( $number - 300 ) . '.251';
    if ( $number >= 400 && $number <= 498 ) return '10.0.' . ( $number - 400 ) . '.251';
    return '';
}

/**
 * Returns a validated sales snapshot or WP_Error.
 * $fresh=true bypasses sales cache for auditable collection records.
 * Session tokens are reused for 4 minutes but never returned to the browser.
 */
function afcn_juanfi_sales_read( $number, $fresh = false ) {
    $host = afcn_juanfi_host( $number );
    if ( '' === $host ) return new WP_Error( 'juanfi_unmapped', 'No verified ESP8266 IP mapping for this Vendo.' );

    $username = defined( 'AFC_JUANFI_USERNAME' ) && is_string( AFC_JUANFI_USERNAME ) ? AFC_JUANFI_USERNAME : '';
    $password = defined( 'AFC_JUANFI_PASSWORD' ) && is_string( AFC_JUANFI_PASSWORD ) ? AFC_JUANFI_PASSWORD : '';
    $tokens = defined( 'AFC_JUANFI_TOKENS' ) && is_array( AFC_JUANFI_TOKENS ) ? AFC_JUANFI_TOKENS : array();
    $shared = '' !== $username && '' !== $password;

    $cache_key = 'afc_juanfi_' . md5( $host );
    if ( ! $fresh ) {
        $cached = get_transient( $cache_key );
        if ( is_array( $cached ) && isset( $cached['status'] ) && 'ok' === $cached['status'] ) return $cached;
    }

    $token = isset( $tokens[$host] ) && is_string( $tokens[$host] ) ? trim( $tokens[$host] ) : '';
    $session_key = 'afc_juanfi_session_' . md5( $host . '|' . $username );
    if ( '' === $token && $shared ) {
        $token = get_transient( $session_key );
        if ( ! is_string( $token ) || '' === $token ) {
            $login = wp_remote_post( 'http://' . $host . '/validateLogin', array(
                'timeout' => 4,
                'redirection' => 0,
                'headers' => array( 'X-Requested-With' => 'XMLHttpRequest' ),
                'body' => array(
                    'username' => $username,
                    'password' => $password,
                    'randomToken' => wp_generate_password( 10, false, false ),
                ),
            ) );
            if ( is_wp_error( $login ) || 200 !== wp_remote_retrieve_response_code( $login ) ) {
                return new WP_Error( 'juanfi_login', 'ESP8266 login could not be completed.' );
            }
            $body = trim( wp_remote_retrieve_body( $login ) );
            $candidate = 0 === strpos( $body, 'ok|' ) ? substr( $body, 3 ) : '';
            if ( strlen( $candidate ) < 8 || strlen( $candidate ) > 256 || ! preg_match( '/^[A-Za-z0-9+\/_=-]+$/D', $candidate ) ) {
                return new WP_Error( 'juanfi_login', 'ESP8266 rejected the login.' );
            }
            $token = $candidate;
            set_transient( $session_key, $token, 4 * MINUTE_IN_SECONDS );
        }
    }

    if ( ! is_string( $token ) || '' === $token || preg_match( '/[\r\n]/', $token ) ) {
        return new WP_Error( 'juanfi_unconfigured', 'ESP8266 credentials have not been configured.' );
    }
    $response = wp_remote_get( 'http://' . $host . '/admin/api/dashboard', array(
        'timeout' => 4,
        'redirection' => 0,
        'headers' => array(
            'X-Token' => $token,
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => '*/*',
        ),
    ) );
    if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
        if ( $shared ) delete_transient( $session_key );
        return new WP_Error( 'juanfi_unavailable', 'ESP8266 sales response is unavailable.' );
    }
    $parts = explode( '|', trim( wp_remote_retrieve_body( $response ) ) );
    if ( count( $parts ) < 10 || ! ctype_digit( $parts[1] ) || ! ctype_digit( $parts[2] ) ||
        ! in_array( 'ESP8266', $parts, true ) || ! in_array( $host, $parts, true ) ) {
        if ( $shared ) delete_transient( $session_key );
        return new WP_Error( 'juanfi_invalid', 'ESP8266 returned an invalid sales response.' );
    }
    $value = array(
        'status' => 'ok',
        'current' => (int) $parts[2],
        'total' => (int) $parts[1],
    );
    set_transient( $cache_key, $value, 30 );
    return $value;
}

add_action( 'wp_ajax_afc_vendo_juanfi', function () {
    if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( array( 'message' => 'Access denied.' ), 403 );
    check_ajax_referer( 'afc_vendo_sales', 'nonce' );
    $raw = isset( $_POST['numbers'] ) && is_array( $_POST['numbers'] ) ? wp_unslash( $_POST['numbers'] ) : array();
    $numbers = array();
    foreach ( array_slice( $raw, 0, 6 ) as $value ) {
        if ( ! is_scalar( $value ) || ! preg_match( '/^\d{1,3}$/D', (string) $value ) ) continue;
        $numbers[(int) $value] = true;
    }
    $items = array();
    foreach ( array_keys( $numbers ) as $number ) {
        $result = afcn_juanfi_sales_read( $number );
        $items[$number] = is_wp_error( $result ) ?
            array( 'status' => 'juanfi_unconfigured' === $result->get_error_code() ? 'not_configured' : 'unavailable' ) : $result;
    }
    wp_send_json_success( array( 'items' => $items ) );
} );
