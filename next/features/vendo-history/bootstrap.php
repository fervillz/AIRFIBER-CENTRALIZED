<?php
defined( 'ABSPATH' ) || exit;
// Registration only. No history class, database queries or router access on ordinary requests.
require_once __DIR__ . '/juanfi-read.php';
require_once __DIR__ . '/collections.php';
require_once __DIR__ . '/sheet-sync.php';
require_once __DIR__ . '/directory.php';
require_once __DIR__ . '/sheet-import.php';
require_once __DIR__ . '/juanfi-reset.php';
add_filter( 'cron_schedules', function ( $s ) {
	$s['afcn_vendo_five_minutes'] = array( 'interval' => 300, 'display' => 'VENDO every five minutes' );
	return $s;
} );
foreach ( array( 'afcn_vendo_capture', 'wp_ajax_afcn_vendo_history', 'wp_ajax_afcn_vendo_capture' ) as $hook ) {
	add_action( $hook, function () use ( $hook ) {
		require_once __DIR__ . '/class-vendo-history.php';
		if ( 'afcn_vendo_capture' === $hook ) \Airfiber\Next\Vendo_History::capture();
		else \Airfiber\Next\Vendo_History::ajax( 'wp_ajax_afcn_vendo_capture' === $hook );
	} );
}


add_action( 'wp_ajax_afcn_vendo_print', function () {
	require_once __DIR__ . '/class-vendo-history.php';
	\Airfiber\Next\Vendo_History::ajax_print();
} );

/**
 * Per-administrator saved VENDO date ranges; independent of sales history.
 * Saving or deleting a preset never changes historical counter records.
 */
add_action( 'wp_ajax_afcn_vendo_ranges', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Access denied.' ), 403 );
	}
	check_ajax_referer( 'afc_vendo_sales', 'nonce' );
	$uid = get_current_user_id();
	$key = 'afcn_vendo_saved_ranges';
	$list = get_user_meta( $uid, $key, true );
	if ( ! is_array( $list ) ) $list = array();
	$action = isset( $_POST['operation'] ) && is_scalar( $_POST['operation'] ) ? sanitize_key( wp_unslash( (string) $_POST['operation'] ) ) : 'list';
	if ( 'list' === $action ) {
		wp_send_json_success( array( 'items' => array_values( $list ) ) );
	}
	if ( ! in_array( $action, array( 'save', 'delete' ), true ) ) {
		wp_send_json_error( array( 'message' => 'Unknown range action.' ), 400 );
	}
	$id = isset( $_POST['id'] ) && is_scalar( $_POST['id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['id'] ) ) : '';
	$found = false;
	foreach ( $list as $index => $item ) {
		if ( isset( $item['id'] ) && hash_equals( (string) $item['id'], $id ) ) {
			$found = $index;
			break;
		}
	}
	if ( 'delete' === $action ) {
		if ( false === $found ) wp_send_json_error( array( 'message' => 'Range not found.' ), 404 );
		unset( $list[ $found ] );
		update_user_meta( $uid, $key, array_values( $list ) );
		wp_send_json_success( array( 'items' => array_values( $list ) ) );
	}
	$name = isset( $_POST['name'] ) && is_scalar( $_POST['name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['name'] ) ) : '';
	$from = isset( $_POST['from'] ) && is_scalar( $_POST['from'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['from'] ) ) : '';
	$to = isset( $_POST['to'] ) && is_scalar( $_POST['to'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['to'] ) ) : '';
	if ( '' === trim( $name ) || strlen( $name ) > 60 ) {
		wp_send_json_error( array( 'message' => 'Enter a range name (up to 60 characters).' ), 400 );
	}
	foreach ( array( $from, $to ) as $date ) {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $date ) || ! checkdate( (int) substr( $date, 5, 2 ), (int) substr( $date, 8, 2 ), (int) substr( $date, 0, 4 ) ) ) {
			wp_send_json_error( array( 'message' => 'Choose valid start and end dates.' ), 400 );
		}
	}
	$span = ( strtotime( $to . ' 12:00:00 UTC' ) - strtotime( $from . ' 12:00:00 UTC' ) ) / DAY_IN_SECONDS;
	if ( $span < 0 || $span > 366 ) wp_send_json_error( array( 'message' => 'Select a range of up to 367 days.' ), 400 );
	if ( false === $found && count( $list ) >= 30 ) wp_send_json_error( array( 'message' => 'Maximum 30 saved ranges. Delete an old range first.' ), 400 );
	$entry = array( 'id' => false !== $found ? $id : wp_generate_uuid4(), 'name' => $name, 'from' => $from, 'to' => $to );
	if ( false !== $found ) $list[ $found ] = $entry;
	else $list[] = $entry;
	update_user_meta( $uid, $key, array_values( $list ) );
	wp_send_json_success( array( 'items' => array_values( $list ), 'saved_id' => $entry['id'] ) );
} );

add_action('wp_ajax_afcn_vendo_sheet_reset', function () {
    require_once __DIR__ . '/sheet-reset.php';
    afcn_sheet_reset_ajax();
});
