<?php
/**
 * Monthly VENDO collection ledger.
 * Collection records never reset MikroTik or ESP8266 counters.
 */
defined( 'ABSPATH' ) || exit;

function afcn_vendo_collection_table() {
    global $wpdb;
    return $wpdb->prefix . 'afcn_vendo_collections';
}

function afcn_vendo_collection_install() {
    global $wpdb;
    if ( '1' === get_option( 'afcn_vendo_collections_schema', '' ) ) return true;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $table = afcn_vendo_collection_table();
    $charset = $wpdb->get_charset_collate();
    dbDelta( "CREATE TABLE $table (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        request_id varchar(64) NOT NULL,
        vendo_number smallint(5) unsigned NOT NULL,
        collected_at datetime NOT NULL,
        user_id bigint(20) unsigned NOT NULL,
        collector varchar(120) NOT NULL,
        mikrotik_cents bigint(20) unsigned NOT NULL,
        juanfi_cents bigint(20) unsigned DEFAULT NULL,
        actual_cents bigint(20) unsigned NOT NULL,
        notes text NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY request_id (request_id),
        KEY vendo_number (vendo_number),
        KEY collected_at (collected_at)
    ) $charset;" );
    if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
        return new WP_Error( 'afcn_collection_db', 'Collection history table could not be created.' );
    }
    update_option( 'afcn_vendo_collections_schema', '1', false );
    return true;
}

function afcn_vendo_collection_snapshot( $number ) {
    if ( ! class_exists( 'AFC_Vendo_Sales' ) ) return new WP_Error( 'afcn_collection_mikrotik', 'MikroTik sales reader is unavailable.' );
    $mikrotik = AFC_Vendo_Sales::collection_monthly( $number );
    if ( is_wp_error( $mikrotik ) ) return $mikrotik;
    $juanfi = function_exists( 'afcn_juanfi_sales_read' ) ? afcn_juanfi_sales_read( $number, true ) : new WP_Error( 'juanfi_missing', 'ESP8266 reader is unavailable.' );
    return array(
        'mikrotik_cents' => (int) round( (float) $mikrotik * 100 ),
        // ESP8266 dashboard returns whole peso units on this JuanFi firmware.
        'juanfi_cents' => is_wp_error( $juanfi ) ? null : (int) $juanfi['current'] * 100,
        'juanfi_total_cents' => is_wp_error( $juanfi ) ? null : (int) $juanfi['total'] * 100,
        'juanfi_status' => is_wp_error( $juanfi ) ? 'unavailable' : 'ok',
        // Collection dates follow Philippine cash collection days, not server UTC.
        'captured_at' => wp_date( 'Y-m-d H:i:s', null, new DateTimeZone( 'Asia/Manila' ) ),
    );
}

add_action( 'wp_ajax_afcn_vendo_collection', function () {
    if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( array( 'message' => 'Access denied.' ), 403 );
    check_ajax_referer( 'afc_vendo_sales', 'nonce' );
    $number_raw = isset( $_POST['number'] ) && is_scalar( $_POST['number'] ) ? (string) wp_unslash( $_POST['number'] ) : '';
    if ( ! preg_match( '/^\d{1,3}$/D', $number_raw ) ) wp_send_json_error( array( 'message' => 'Invalid Vendo number.' ), 400 );
    $number = (int) $number_raw;
    if ( $number > 499 ) wp_send_json_error( array( 'message' => 'Invalid Vendo number.' ), 400 );
    $operation = isset( $_POST['operation'] ) && is_scalar( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : 'preview';
    if ( ! in_array( $operation, array( 'preview', 'history', 'save' ), true ) ) wp_send_json_error( array( 'message' => 'Unknown operation.' ), 400 );

    $db = afcn_vendo_collection_install();
    if ( is_wp_error( $db ) ) wp_send_json_error( array( 'message' => $db->get_error_message() ), 500 );
    global $wpdb;
    $table = afcn_vendo_collection_table();

    if ( 'history' === $operation ) {
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, collected_at, collector, mikrotik_cents, juanfi_cents, actual_cents, notes FROM $table WHERE vendo_number=%d ORDER BY id DESC LIMIT 20",
            $number
        ), ARRAY_A );
        if ( $wpdb->last_error ) wp_send_json_error( array( 'message' => 'Could not read collection history.' ), 500 );
        wp_send_json_success( array( 'items' => $rows ) );
    }

    if ( 'save' === $operation ) {
        $collector = isset( $_POST['collector'] ) && is_scalar( $_POST['collector'] ) ? sanitize_text_field( wp_unslash( $_POST['collector'] ) ) : '';
        $notes = isset( $_POST['notes'] ) && is_scalar( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ) : '';
        $amount = isset( $_POST['actual'] ) && is_scalar( $_POST['actual'] ) ? trim( (string) wp_unslash( $_POST['actual'] ) ) : '';
        $id = isset( $_POST['request_id'] ) && is_scalar( $_POST['request_id'] ) ? trim( (string) wp_unslash( $_POST['request_id'] ) ) : '';
        if ( '' === $collector || strlen( $collector ) > 120 || strlen( $notes ) > 1000 ) wp_send_json_error( array( 'message' => 'Enter a collector name (up to 120 characters); notes may contain up to 1,000 characters.' ), 400 );
        if ( ! preg_match( '/^(?:0|[1-9]\d{0,8})(?:\.\d{1,2})?$/D', $amount ) ) wp_send_json_error( array( 'message' => 'Enter a valid cash amount in pesos.' ), 400 );
        if ( ! preg_match( '/^[a-zA-Z0-9-]{16,64}$/D', $id ) ) wp_send_json_error( array( 'message' => 'Invalid request ID. Refresh the page and try again.' ), 400 );
        // Idempotency prevents duplicate records on accidental repeat requests.
        $previous = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE request_id=%s", $id ) );
        if ( $previous ) wp_send_json_success( array( 'saved' => true, 'id' => (int) $previous, 'duplicate' => true ) );
        $parts = explode( '.', $amount, 2 );
        $actual_cents = (int) $parts[0] * 100 + ( isset( $parts[1] ) ? (int) str_pad( $parts[1], 2, '0' ) : 0 );
    }

    // Read current values on the server for both preview and save.
    $snapshot = afcn_vendo_collection_snapshot( $number );
    if ( is_wp_error( $snapshot ) ) wp_send_json_error( array( 'message' => $snapshot->get_error_message() ), 502 );
    if ( 'preview' === $operation ) wp_send_json_success( $snapshot );

    $saved = $wpdb->insert( $table, array(
        'request_id' => $id,
        'vendo_number' => $number,
        'collected_at' => $snapshot['captured_at'],
        'user_id' => get_current_user_id(),
        'collector' => $collector,
        'mikrotik_cents' => $snapshot['mikrotik_cents'],
        'juanfi_cents' => $snapshot['juanfi_cents'],
        'actual_cents' => $actual_cents,
        'notes' => $notes,
    ), array( '%s', '%d', '%s', '%d', '%s', '%d', '%d', '%d', '%s' ) );
    if ( false === $saved ) wp_send_json_error( array( 'message' => 'Collection could not be saved. Nothing was reset.' ), 500 );
    // Persist the ESP8266 Total counter before any optional reset is allowed.
    // Failure to retain this baseline makes the later reset refuse to run.
    if ( null !== $snapshot['juanfi_total_cents'] ) {
        add_option( 'afcn_vendo_collection_total_' . (int) $wpdb->insert_id, (int) $snapshot['juanfi_total_cents'], '', false );
    }
    wp_send_json_success( array(
        'saved' => true,
        'id' => (int) $wpdb->insert_id,
        'snapshot' => $snapshot,
        'actual_cents' => $actual_cents,
        'difference_mikrotik_cents' => $actual_cents - $snapshot['mikrotik_cents'],
        'difference_juanfi_cents' => null === $snapshot['juanfi_cents'] ? null : $actual_cents - $snapshot['juanfi_cents'],
    ) );
} );
