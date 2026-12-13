<?php
defined( 'ABSPATH' ) || exit;
// Registration only. No history class, database queries or router access on ordinary requests.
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
