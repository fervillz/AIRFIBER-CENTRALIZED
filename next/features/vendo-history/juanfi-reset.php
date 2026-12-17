<?php
/**
 * Verified JuanFi v4.4 per-VENDO collection reset.
 *
 * Verified against uploaded firmware's admin.js:
 * GET /admin/api/resetStatistic?type=coinCount     (Current Sales)
 * GET /admin/api/resetStatistic?type=lifeTimeCount (Total Sales)
 *
 * Never run until WP collection AND Google "Original" cell are saved and
 * verified, and live ESP counters still match the preserved WP snapshot.
 */
defined( 'ABSPATH' ) || exit;

function afcn_vendo_reset_token( $host ) {
    $username = defined( 'AFC_JUANFI_USERNAME' ) ? (string) AFC_JUANFI_USERNAME : '';
    $password = defined( 'AFC_JUANFI_PASSWORD' ) ? (string) AFC_JUANFI_PASSWORD : '';
    if ( '' === $username || '' === $password ) return new WP_Error( 'juanfi_no_login', 'JuanFi shared credentials are missing.' );
    $key = 'afc_juanfi_session_' . md5( $host . '|' . $username );
    $token = get_transient( $key );
    if ( is_string( $token ) && '' !== $token ) return $token;

    $login = wp_remote_post( 'http://' . $host . '/validateLogin', array(
        'timeout' => 4, 'redirection' => 0,
        'headers' => array( 'X-Requested-With' => 'XMLHttpRequest' ),
        'body' => array( 'username' => $username, 'password' => $password,
            'randomToken' => wp_generate_password( 10, false, false ) ),
    ) );
    if ( is_wp_error( $login ) || 200 !== wp_remote_retrieve_response_code( $login ) ) {
        return new WP_Error( 'juanfi_no_token', 'ESP8266 authentication failed.' );
    }
    $body = trim( wp_remote_retrieve_body( $login ) );
    $candidate = 0 === strpos( $body, 'ok|' ) ? substr( $body, 3 ) : '';
    if ( strlen( $candidate ) < 8 || strlen( $candidate ) > 256 ||
        ! preg_match( '/^[A-Za-z0-9+\/_=-]+$/D', $candidate ) ) {
        return new WP_Error( 'juanfi_no_token', 'ESP8266 authentication response invalid.' );
    }
    set_transient( $key, $candidate, 4 * MINUTE_IN_SECONDS );
    return $candidate;
}

function afcn_vendo_reset_command( $host, $type ) {
    // Fixed allowed reset commands only; no user-supplied operation or URL.
    if ( ! in_array( $type, array( 'coinCount', 'lifeTimeCount' ), true ) ) {
        return new WP_Error( 'juanfi_bad_type', 'Invalid reset type.' );
    }
    $token = afcn_vendo_reset_token( $host );
    if ( is_wp_error( $token ) ) return $token;
    $response = wp_remote_get( 'http://' . $host . '/admin/api/resetStatistic?type=' . $type, array(
        'timeout' => 6, 'redirection' => 0,
        'headers' => array( 'X-Token' => $token,
            'X-Requested-With' => 'XMLHttpRequest', 'Accept' => '*/*' ),
    ) );
    if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
        return new WP_Error( 'juanfi_reset_response', 'ESP8266 reset request failed or response was lost. Inspect the device; do not blindly repeat.' );
    }
    return true;
}

function afcn_vendo_reset_collection( $collection_id ) {
    global $wpdb;
    $table = afcn_vendo_collection_table();
    $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id=%d", $collection_id ), ARRAY_A );
    if ( ! $row ) return new WP_Error( 'juanfi_reset_missing', 'Collection record not found.' );
    $status_key = 'afcn_vendo_reset_' . $collection_id;
    $prior = get_option( $status_key, array() );
    if ( is_array( $prior ) && ( $prior['status'] ?? '' ) === 'complete' ) return $prior;
    if ( is_array( $prior ) && ! empty( $prior['status'] ) ) {
        return new WP_Error( 'juanfi_reset_review', 'A reset has already been attempted. Inspect this ESP8266 before any retry.' );
    }
    $sheet = get_option( 'afcn_vendo_sheet_sync_' . $collection_id, array() );
    if ( ! is_array( $sheet ) || empty( $sheet['verified'] ) ||
        (int) ( $sheet['amount_cents'] ?? -1 ) !== (int) $row['actual_cents'] ) {
        return new WP_Error( 'juanfi_reset_sheet', 'The Google Sheets Original value is not verified. No reset was sent.' );
    }
    // Re-read the exact Google cell immediately before any destructive ESP call.
    $sheet_tab = isset( $sheet['tab'] ) ? (string) $sheet['tab'] : '';
    $sheet_row = isset( $sheet['row'] ) ? (int) $sheet['row'] : 0;
    $sheet_id = afcn_vendo_sheet_id();
    if ( ! isset( $sheet['sheet_id'] ) || ! hash_equals( (string) $sheet['sheet_id'], (string) $sheet_id ) ) {
        return new WP_Error( 'juanfi_reset_sheet_changed', 'The connected Sheet changed since this collection. No reset was sent.' );
    }
    if ( '' === $sheet_id || ! preg_match( '~^\d{1,2}/\d{1,2}/\d{2}$~D', $sheet_tab ) || $sheet_row < 2 ) {
        return new WP_Error( 'juanfi_reset_sheet_state', 'Google Sheet reference is invalid. No reset was sent.' );
    }
    $mapping = afcn_vendo_import_owners();
    if (is_wp_error($mapping)) return $mapping;
    $cell = afcn_vendo_sheet_values( $sheet_id, "'" . $sheet_tab . "'!A" . $sheet_row . ':B' . $sheet_row );
    if ( is_wp_error( $cell ) || ! isset( $cell[0][1] ) ||
        ($mapping[afcn_directory_key($cell[0][0] ?? '')] ?? []) !== [(int)$row['vendo_number']] ||
        ! is_numeric( $cell[0][1] ) || abs( (float) $cell[0][1] * 100 - (int) $row['actual_cents'] ) > 0.01 ) {
        return new WP_Error( 'juanfi_reset_sheet_mismatch', 'Google Original cell was changed or could not be verified. No reset was sent.' );
    }
    $total = get_option( 'afcn_vendo_collection_total_' . $collection_id, null );
    if ( null === $total || null === $row['juanfi_cents'] ||
        (int) $total < 0 || (int) $row['juanfi_cents'] < 0 ||
        ( (int) $total % 100 ) !== 0 || ( (int) $row['juanfi_cents'] % 100 ) !== 0 ) {
        return new WP_Error( 'juanfi_reset_baseline', 'Saved ESP8266 Total/Current snapshot is missing or invalid. No reset was sent.' );
    }
    $number = (int) $row['vendo_number'];
    $host = afcn_juanfi_host( $number );
    if ( '' === $host || '10.3.23.251' === $host ) return new WP_Error( 'juanfi_reset_host', 'Unverified device IP mapping.' );
    $lock_key = 'afcn_vendo_reset_lock_' . $collection_id;
    if ( ! add_option( $lock_key, current_time( 'mysql' ), '', false ) ) {
        return new WP_Error( 'juanfi_reset_busy', 'Reset is already locked for this collection; inspect the device before retrying.' );
    }
    $current_saved = (int) ( (int) $row['juanfi_cents'] / 100 );
    $total_saved = (int) ( (int) $total / 100 );
    $reading = afcn_juanfi_sales_read( $number, true );
    if ( is_wp_error( $reading ) ) {
        delete_option( $lock_key ); // No destructive call yet.
        return new WP_Error( 'juanfi_reset_precheck', 'Could not verify live ESP8266 sales. No reset was sent.' );
    }
    if ( (int) $reading['current'] !== $current_saved || (int) $reading['total'] !== $total_saved ) {
        delete_option( $lock_key ); // No destructive call yet.
        return new WP_Error( 'juanfi_reset_changed', 'ESP8266 sales changed since collection was saved. No reset was sent; review the new coins.' );
    }

    $day_key = afcn_reset_day_key($sheet_tab,$number);
    $day = ['status'=>'started','collection'=>$collection_id,'before'=>$reading,'user'=>get_current_user_id()];
    if (!afcn_claim_reset($day_key,$day)) {
        delete_option($lock_key);
        return new WP_Error('duplicate','Reset already attempted for this collection date and device.');
    }
    // Mark irreversible intent before touching the device. A lost response cannot
    // automatically cause a second reset on a later request.
    update_option( $status_key, array( 'status' => 'started', 'host' => $host,
        'started_at' => current_time( 'mysql' ), 'initial_current' => $current_saved,
        'initial_total' => $total_saved ), false );
    $step = afcn_vendo_reset_command( $host, 'coinCount' );
    if ( is_wp_error( $step ) ) {
        update_option( $status_key, array( 'status' => 'review', 'step' => 'current',
            'message' => $step->get_error_message() ), false );
        return $step;
    }
    $after = afcn_juanfi_sales_read( $number, true );
    if ( is_wp_error( $after ) || (int) $after['current'] !== 0 ) {
        update_option( $status_key, array( 'status' => 'review', 'step' => 'current',
            'message' => 'Current Sales reset could not be verified.' ), false );
        return new WP_Error( 'juanfi_reset_current_verify', 'Current Sales reset not verified; check the ESP8266. Total was not reset.' );
    }
    // Some firmwares may clear multiple counters together. Skip the second
    // destructive call if Total Sales is already zero.
    if ( (int) $after['total'] !== 0 ) {
        if ( (int) $after['total'] !== $total_saved ) {
            update_option( $status_key, array( 'status' => 'review', 'step' => 'total',
                'message' => 'Total Sales changed unexpectedly.' ), false );
            return new WP_Error( 'juanfi_reset_total_changed', 'Total Sales changed unexpectedly after Current reset. Stop for review.' );
        }
        $step = afcn_vendo_reset_command( $host, 'lifeTimeCount' );
        if ( is_wp_error( $step ) ) {
            update_option( $status_key, array( 'status' => 'review', 'step' => 'total',
                'message' => $step->get_error_message() ), false );
            return $step;
        }
    }
    $end = afcn_juanfi_sales_read( $number, true );
    if ( is_wp_error( $end ) || (int) $end['total'] !== 0 || (int) $end['current'] !== 0 ) {
        update_option( $status_key, array( 'status' => 'review', 'step' => 'final',
            'message' => 'Both reset counters could not be verified as zero.' ), false );
        return new WP_Error( 'juanfi_reset_final_verify', 'Reset needs review; both counters were not confirmed zero.' );
    }
    $complete = array( 'status' => 'complete', 'at' => current_time( 'mysql' ),
        'host' => $host, 'previous_current' => $current_saved, 'previous_total' => $total_saved );
    update_option( $status_key, $complete, false );
    // Leave the lock and audit status in place permanently to prevent replay.
    $day['status'] = 'verified';
    $day['after'] = $end;
    update_option($day_key,$day,false);
    return $complete;
}

add_action( 'wp_ajax_afcn_vendo_collection_reset', function () {
    if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( array( 'message' => 'Access denied.' ), 403 );
    check_ajax_referer( 'afc_vendo_sales', 'nonce' );
    $id = isset( $_POST['collection_id'] ) && is_scalar( $_POST['collection_id'] ) ? absint( $_POST['collection_id'] ) : 0;
    if ( ! $id ) wp_send_json_error( array( 'message' => 'Missing collection ID.' ), 400 );
    $result = afcn_vendo_reset_collection( $id );
    if ( is_wp_error( $result ) ) wp_send_json_error( array( 'message' => $result->get_error_message() ), 409 );
    wp_send_json_success( $result );
} );

// Same key as the original manual batch. Aliases share one physical host.
function afcn_reset_day_key($tab,$number) {
    list($m,$d,$y) = explode('/',$tab);
    $physical = $number >= 400 ? $number - 400 : ($number == 332 ? 323 : $number);
    return sprintf('afcn_both_%02d%02d%02d_%d',$m,$d,$y,$physical);
}

function afcn_claim_reset($key,$record) {
    global $wpdb;
    // Serialize the option check and insert even on WP versions using upserts.
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $key))) return false;
    try {
        return !get_option($key) && add_option($key,$record,'',false);
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key));
    }
}
