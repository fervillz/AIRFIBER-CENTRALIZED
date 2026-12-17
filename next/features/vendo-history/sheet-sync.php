<?php
/**
 * VENDO collection -> existing "Vendo 2026" Google Sheet, Original (column B).
 * Never changes sales counters, formulas, or other columns.
 */
defined( 'ABSPATH' ) || exit;

function afcn_vendo_sheet_id() {
    $id = get_option( 'afcn_vendo_sheet_id', '' );
    return is_string( $id ) && preg_match( '/^[A-Za-z0-9_-]{20,}$/D', $id ) ? $id : '';
}
function afcn_vendo_sheet_api( $method, $id, $range = '', $body = null, $query = array() ) {
    if ( ! class_exists( 'AFC_Google_Sheets_Sync' ) || ! method_exists( 'AFC_Google_Sheets_Sync', 'vendo_sheet_request' ) ) {
        return new WP_Error( 'afcn_sheet_integration', 'AIRFIBER Google Sheets integration is unavailable.' );
    }
    $suffix = '' === $range ? '' : '/values/' . rawurlencode( $range );
    return AFC_Google_Sheets_Sync::vendo_sheet_request( $method, $id, $suffix, $body, $query );
}
function afcn_vendo_sheet_values( $id, $range ) {
    $reply = afcn_vendo_sheet_api( 'GET', $id, $range, null, array( 'valueRenderOption' => 'UNFORMATTED_VALUE' ) );
    return is_wp_error( $reply ) ? $reply : ( isset( $reply['values'] ) && is_array( $reply['values'] ) ? $reply['values'] : array() );
}
function afcn_vendo_sheet_owner( $number ) {
    $file = AFC_PATH . 'data/vendo-owners.txt';
    if ( ! is_readable( $file ) ) return new WP_Error( 'afcn_sheet_directory', 'Vendo owner directory is missing.' );
    $matches = array();
    foreach ( (array) file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
        $parts = explode( '|', $line, 3 );
        if ( count( $parts ) !== 3 || ! ctype_digit( trim( $parts[0] ) ) || (int) trim( $parts[0] ) !== $number ) continue;
        $name = trim( $parts[2] );
        if ( '' !== $name && '---' !== $name ) $matches[] = $name;
    }
    if ( count( $matches ) !== 1 ) return new WP_Error( 'afcn_sheet_owner', 'Vendo has no unique owner mapping; Google sync was skipped.' );
    return $matches[0];
}
function afcn_vendo_sheet_tab( $metadata, $date ) {
    $day = DateTimeImmutable::createFromFormat( '!Y-m-d', substr( $date, 0, 10 ), new DateTimeZone( 'Asia/Manila' ) );
    if ( ! $day ) return new WP_Error( 'afcn_sheet_date', 'Invalid collection date.' );
    $best = null;
    $best_time = -1;
    foreach ( $metadata['sheets'] ?? array() as $sheet ) {
        $title = $sheet['properties']['title'] ?? '';
        if ( ! preg_match( '~^(\d{1,2})/(\d{1,2})/(\d{2})$~D', $title, $m ) ) continue;
        $dt = DateTimeImmutable::createFromFormat( '!n/j/y', $title, new DateTimeZone( 'Asia/Manila' ) );
        if ( ! $dt || $dt->format( 'n/j/y' ) !== ( (int) $m[1] . '/' . (int) $m[2] . '/' . $m[3] ) ) continue;
        $timestamp = $dt->getTimestamp();
        if ( $timestamp <= $day->getTimestamp() && $timestamp > $best_time ) {
            $best = $title;
            $best_time = $timestamp;
        }
    }
    return $best ?: new WP_Error( 'afcn_sheet_tab_missing', 'No suitable monthly VENDO sheet tab exists for this collection date.' );
}
function afcn_vendo_sheet_sync( $id, $entry_tab = '', $entry_owner = '' ) {
    global $wpdb;
    $table = afcn_vendo_collection_table();
    $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id=%d", $id ), ARRAY_A );
    if ( ! $row ) return new WP_Error( 'afcn_sheet_collection_missing', 'Collection record not found.' );
    $status_key = 'afcn_vendo_sheet_sync_' . $id;
    $prior = get_option( $status_key, array() );
    if ( is_array( $prior ) && ! empty( $prior['verified'] ) ) return $prior;

    $sheet_id = afcn_vendo_sheet_id();
    if ( '' === $sheet_id ) return new WP_Error( 'afcn_sheet_not_configured', 'Connect the Vendo 2026 Google Sheet in Quick Entry first.' );
    $meta = afcn_vendo_sheet_api( 'GET', $sheet_id, '', null, array( 'fields' => 'properties.title,sheets.properties.title' ) );
    if ( is_wp_error( $meta ) ) return $meta;
    if ( ( $meta['properties']['title'] ?? '' ) !== 'Vendo 2026' ) {
        return new WP_Error( 'afcn_sheet_wrong_workbook', 'Connected Google spreadsheet is not named Vendo 2026.' );
    }
    $tab = afcn_vendo_sheet_tab( $meta, $row['collected_at'] );
    if ( is_wp_error( $tab ) ) return $tab;
    $owner = afcn_vendo_sheet_owner( (int) $row['vendo_number'] );
    if ($entry_tab !== '') {
        if ($entry_tab !== $tab) return new WP_Error('wrong_tab','Collection tab changed. Review the queued entry.');
        if (is_wp_error($owner) || strcasecmp($entry_owner,$owner) !== 0) {
            require_once __DIR__.'/sheet-reset.php';
            $plan = afcn_reset_plan($tab);
            if (is_wp_error($plan)) return $plan;
            $owner = new WP_Error('changed_owner','Sheet mapping changed. Review this entry.');
            foreach ($plan['entries'] as $entry) {
                if ($entry['number'] === (int)$row['vendo_number'] && $entry['owner'] === $entry_owner) {
                    $owner = $entry_owner;
                    break;
                }
            }
        }
    }
    if ( is_wp_error( $owner ) ) return $owner;

    $prefix = "'" . str_replace( "'", "''", $tab ) . "'!";
    $header = afcn_vendo_sheet_values( $sheet_id, $prefix . 'A1:B1' );
    if ( is_wp_error( $header ) ) return $header;
    if ( trim( (string) ( $header[0][1] ?? '' ) ) !== 'Original' ) {
        return new WP_Error( 'afcn_sheet_header', 'Column B is not named Original. Nothing was written.' );
    }
    // 1,091 rows currently in the live 2026 tab; allow growth with a bounded scan.
    $values = afcn_vendo_sheet_values( $sheet_id, $prefix . 'A2:B1500' );
    if ( is_wp_error( $values ) ) return $values;
    $matches = array();
    $normalized_owner = strtolower( trim( $owner ) );
    foreach ( $values as $index => $cells ) {
        if ( strtolower( trim( (string) ( $cells[0] ?? '' ) ) ) === $normalized_owner ) {
            $matches[] = array( 'row' => $index + 2, 'old' => $cells[1] ?? '' );
        }
    }
    if ( count( $matches ) !== 1 ) {
        return new WP_Error( 'afcn_sheet_ambiguous', 'Google sheet owner "' . $owner . '" must match exactly one row. Found ' . count( $matches ) . '.' );
    }
    $sheet_row = $matches[0]['row'];
    $cash = (int) $row['actual_cents'] / 100;
    $old = trim( (string) $matches[0]['old'] );
    $existing = str_replace( array( ',', '₱', ' ' ), '', $old );
    if ( $old !== '' && ( ! is_numeric( $existing ) || abs( (float) $existing - $cash ) > 0.001 ) ) {
        return new WP_Error( 'afcn_sheet_conflict', 'Original already has a different value in ' . $tab . '!B' . $sheet_row . '. Existing: ' . $old . '. Nothing was overwritten.' );
    }
    $range = $prefix . 'B' . $sheet_row;
    if ( '' === $old ) {
        $write = afcn_vendo_sheet_api( 'PUT', $sheet_id, $range, array(
            'range' => $range, 'majorDimension' => 'ROWS', 'values' => array( array( $cash ) ),
        ), array( 'valueInputOption' => 'RAW' ) );
        if ( is_wp_error( $write ) ) return $write;
    }
    $verified = afcn_vendo_sheet_values( $sheet_id, $range );
    if ( is_wp_error( $verified ) ) return $verified;
    if ( abs( (float) ( $verified[0][0] ?? -1 ) - $cash ) > 0.001 ) {
        return new WP_Error( 'afcn_sheet_verify', 'Google Sheets did not return the saved cash amount. Reset remains disabled.' );
    }
    $state = array(
        'verified' => true, 'sheet_id' => $sheet_id, 'tab' => $tab, 'row' => $sheet_row,
        'owner' => $owner, 'amount_cents' => (int) $row['actual_cents'],
        'synced_at' => current_time( 'mysql' ),
    );
    update_option( $status_key, $state, false );
    return $state;
}

add_action( 'wp_ajax_afcn_vendo_sheet', function () {
    if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( array( 'message' => 'Access denied.' ), 403 );
    check_ajax_referer( 'afc_vendo_sales', 'nonce' );
    $op = isset( $_POST['operation'] ) && is_scalar( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : 'status';
    if ( 'status' === $op ) {
        wp_send_json_success( array( 'connected' => '' !== afcn_vendo_sheet_id() ) );
    }
    if ( 'connect' === $op ) {
        $url = isset( $_POST['url'] ) && is_scalar( $_POST['url'] ) ? trim( wp_unslash( (string) $_POST['url'] ) ) : '';
        $id = '';
        if ( preg_match( '~^https://docs\.google\.com/spreadsheets/d/([A-Za-z0-9_-]{20,})(?:/|$)~', $url, $m ) ) $id = $m[1];
        elseif ( preg_match( '/^[A-Za-z0-9_-]{20,}$/D', $url ) ) $id = $url;
        if ( '' === $id ) wp_send_json_error( array( 'message' => 'Paste the editable /d/ spreadsheet URL, not the published pubhtml link.' ), 400 );
        $meta = afcn_vendo_sheet_api( 'GET', $id, '', null, array( 'fields' => 'properties.title' ) );
        if ( is_wp_error( $meta ) ) wp_send_json_error( array( 'message' => $meta->get_error_message() ), 502 );
        if ( ( $meta['properties']['title'] ?? '' ) !== 'Vendo 2026' ) wp_send_json_error( array( 'message' => 'This is not the Vendo 2026 spreadsheet.' ), 400 );
        update_option( 'afcn_vendo_sheet_id', $id, false );
        wp_send_json_success( array( 'connected' => true ) );
    }
    if ( 'sync' === $op ) {
        $id = isset( $_POST['collection_id'] ) && is_scalar( $_POST['collection_id'] ) ? absint( $_POST['collection_id'] ) : 0;
        if ( ! $id ) wp_send_json_error( array( 'message' => 'Missing collection ID.' ), 400 );
        $result = afcn_vendo_sheet_sync( $id, sanitize_text_field(wp_unslash($_POST['entry_tab'] ?? '')),
            sanitize_text_field(wp_unslash($_POST['entry_owner'] ?? '')) );
        if ( is_wp_error( $result ) ) wp_send_json_error( array( 'message' => $result->get_error_message() ), 409 );
        wp_send_json_success( $result );
    }
    wp_send_json_error( array( 'message' => 'Unknown sheet operation.' ), 400 );
} );
