<?php
namespace Airfiber\Next;
defined( 'ABSPATH' ) || exit;

/** Durable observations, not a replacement for the router's transaction ledger. */
final class Vendo_History {
	const VERSION = 1;
	const BASELINE = 1;
	const GAP = 2;
	const RESET = 4;
	const DAY_BOUNDARY = 8;
	const PARTIAL = 16;

	private static function table( $suffix ) { global $wpdb; return $wpdb->prefix . 'afcn_vendo_' . $suffix; }
	private static function fail( $message ) { return new \WP_Error( 'vendo_history', $message ); }

	public static function install() {
		global $wpdb;
		if ( (int) get_option( 'afcn_vendo_history_schema', 0 ) !== self::VERSION ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$charset = $wpdb->get_charset_collate();
			$samples = self::table( 'samples' ); $state = self::table( 'state' ); $days = self::table( 'days' );
			dbDelta( "CREATE TABLE $samples (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				bucket bigint unsigned NOT NULL,
				captured_at datetime NOT NULL,
				timezone varchar(64) NOT NULL,
				payload longtext NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY bucket (bucket)
			) ENGINE=InnoDB $charset;" );
			dbDelta( "CREATE TABLE $state (
				source varchar(24) NOT NULL,
				captured_at datetime NOT NULL,
				day date NOT NULL,
				daily bigint unsigned NULL,
				monthly bigint unsigned NULL,
				PRIMARY KEY  (source)
			) ENGINE=InnoDB $charset;" );
			dbDelta( "CREATE TABLE $days (
				source varchar(24) NOT NULL,
				day date NOT NULL,
				first_at datetime NOT NULL,
				last_at datetime NOT NULL,
				daily bigint unsigned NULL,
				monthly bigint unsigned NULL,
				increase_cents bigint unsigned NOT NULL DEFAULT 0,
				samples int unsigned NOT NULL DEFAULT 0,
				flags int unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (source,day),
				KEY day (day)
			) ENGINE=InnoDB $charset;" );
			foreach ( array( $samples, $state, $days ) as $table ) {
				$engine = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table ) );
				if ( ! $engine || 'InnoDB' !== $engine->Engine ) return self::fail( 'History tables need InnoDB; setup was not completed.' );
			}
			update_option( 'afcn_vendo_history_schema', self::VERSION, false );
		}
		if ( ! wp_next_scheduled( 'afcn_vendo_capture' ) ) {
			$result = wp_schedule_event( time() + 60, 'afcn_vendo_five_minutes', 'afcn_vendo_capture', array(), true );
			if ( is_wp_error( $result ) || ! $result ) return self::fail( 'Could not schedule snapshots.' );
		}
		return true;
	}

	/** Cents only. Initial counters are baselines, never attributed to the collection day. */
	public static function delta( $previous, $current, $timestamp, $day ) {
		$flags = 0;
		if ( ! isset( $current['daily'], $current['monthly'] ) ) $flags |= self::PARTIAL;
		if ( ! $previous ) return array( 0, $flags | self::BASELINE );
		if ( $timestamp - strtotime( $previous['captured_at'] . ' UTC' ) > 900 ) $flags |= self::GAP;
		if ( $previous['day'] !== $day ) $flags |= self::DAY_BOUNDARY;
		// Monthly counters bridge normal daily resets. Falls are ambiguous (reset or correction).
		if ( isset( $previous['monthly'], $current['monthly'] ) ) {
			if ( $current['monthly'] >= (int) $previous['monthly'] ) {
				return array( $current['monthly'] - (int) $previous['monthly'], $flags );
			}
			// Never invent revenue across a reset/correction; resume from the new baseline.
			return array( 0, $flags | self::RESET );
		}
		$flags |= self::PARTIAL;
		if ( isset( $previous['daily'], $current['daily'] ) && $current['daily'] >= (int) $previous['daily'] ) {
			return array( $current['daily'] - (int) $previous['daily'], $flags );
		}
		return array( 0, $flags | self::RESET );
	}

	public static function capture() {
		global $wpdb;
		$setup = self::install();
		if ( is_wp_error( $setup ) ) return $setup;
		$lock = 'afcn_vendo_' . md5( DB_NAME . $wpdb->prefix );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ) ) return self::fail( 'A snapshot is already running. Try again shortly.' );
		$transaction = false;
		try {
			$bucket = (int) floor( time() / 300 );
			$samples = self::table( 'samples' );
			if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $samples WHERE bucket=%d", $bucket ) ) ) return array( 'message' => 'This five-minute snapshot is already saved.' );
			$started = microtime( true );
			try { $data = \AFC_Vendo_Sales::history_snapshot(); }
			finally {
				if ( class_exists( Performance_Monitor::class ) ) Performance_Monitor::record_external( 'vendo-history', ( microtime( true ) - $started ) * 1000, 'VENDO history snapshot' );
			}
			if ( is_wp_error( $data ) ) throw new \RuntimeException( $data->get_error_message() );
			if ( empty( $data['items'] ) ) throw new \RuntimeException( 'No numeric counters returned; history was not changed.' );
			$zone = get_option( 'afcn_vendo_history_timezone', '' );
			if ( $zone && $zone !== $data['timezone'] ) throw new \RuntimeException( 'Router time zone changed; review history settings before resuming.' );
			if ( ! $zone ) { $zone = $data['timezone']; update_option( 'afcn_vendo_history_timezone', $zone, false ); }
			$at = gmdate( 'Y-m-d H:i:s', $data['captured_at'] );
			$day = wp_date( 'Y-m-d', $data['captured_at'], new \DateTimeZone( $zone ) );
			$state_table = self::table( 'state' ); $days = self::table( 'days' );
			$previous = $wpdb->get_results( "SELECT * FROM $state_table", OBJECT_K );
			if ( $wpdb->last_error ) throw new \RuntimeException( 'Could not read previous observations.' );
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) throw new \RuntimeException( 'Could not start snapshot transaction.' );
			$transaction = true;
			if ( false === $wpdb->insert( $samples, array( 'bucket' => $bucket, 'captured_at' => $at, 'timezone' => $zone, 'payload' => wp_json_encode( $data ) ) ) ) throw new \RuntimeException( 'Could not save snapshot.' );
			$day_values = array(); $state_values = array();
			foreach ( $data['items'] as $source => $values ) {
				$old = isset( $previous[$source] ) ? (array) $previous[$source] : null;
				list( $delta, $flags ) = self::delta( $old, $values, $data['captured_at'], $day );
				$d = isset( $values['daily'] ) ? (string) (int) $values['daily'] : 'NULL';
				$m = isset( $values['monthly'] ) ? (string) (int) $values['monthly'] : 'NULL';
				$day_values[] = $wpdb->prepare( "(%s,%s,%s,%s,$d,$m,%d,1,%d)", $source, $day, $at, $at, $delta, $flags );
				$state_values[] = $wpdb->prepare( "(%s,%s,%s,$d,$m)", $source, $at, $day );
			}
			$sql = "INSERT INTO $days (source,day,first_at,last_at,daily,monthly,increase_cents,samples,flags) VALUES " . implode( ',', $day_values ) . ' ON DUPLICATE KEY UPDATE last_at=VALUES(last_at),daily=VALUES(daily),monthly=VALUES(monthly),increase_cents=increase_cents+VALUES(increase_cents),samples=samples+1,flags=flags|VALUES(flags)';
			if ( false === $wpdb->query( $sql ) ) throw new \RuntimeException( 'Could not update daily history.' );
			$sql = "INSERT INTO $state_table (source,captured_at,day,daily,monthly) VALUES " . implode( ',', $state_values ) . ' ON DUPLICATE KEY UPDATE captured_at=VALUES(captured_at),day=VALUES(day),daily=VALUES(daily),monthly=VALUES(monthly)';
			if ( false === $wpdb->query( $sql ) ) throw new \RuntimeException( 'Could not update counter baseline.' );
			if ( false === $wpdb->query( 'COMMIT' ) ) throw new \RuntimeException( 'Snapshot commit failed.' );
			$transaction = false;
			$status = array( 'last_success' => $data['captured_at'], 'sources' => count( $data['items'] ), 'invalid' => $data['invalid'], 'error' => '' );
			update_option( 'afcn_vendo_history_status', $status, false );
			return array( 'message' => 'Snapshot saved for ' . count( $data['items'] ) . ' counter sources.' );
		} catch ( \Throwable $e ) {
			if ( $transaction ) $wpdb->query( 'ROLLBACK' );
			$status = get_option( 'afcn_vendo_history_status', array() );
			$status['error'] = sanitize_text_field( $e->getMessage() );
			$status['last_attempt'] = time();
			update_option( 'afcn_vendo_history_status', $status, false );
			return self::fail( $status['error'] );
		} finally { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); }
	}

	public static function source( $number ) {
		if ( 'total' === $number ) return 'total';
		if ( ! is_scalar( $number ) || ! preg_match( '/^[0-9]{1,3}$/D', (string) $number ) ) return self::fail( 'Select All Vendos or enter a number from 0 to 999.' );
		$n = (int) $number;
		return 'script_' . ( $n >= 400 && $n <= 499 ? $n - 400 : $n );
	}

	public static function report( $number, $from, $to, $group = 'day' ) {
		global $wpdb;
		$source = self::source( $number );
		if ( is_wp_error( $source ) ) return $source;
		foreach ( array( $from, $to ) as $date ) {
			if ( ! is_string( $date ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $date ) || ! checkdate( (int) substr( $date, 5, 2 ), (int) substr( $date, 8, 2 ), (int) substr( $date, 0, 4 ) ) ) return self::fail( 'Enter valid dates.' );
		}
		if ( $from > $to || ( strtotime( $to ) - strtotime( $from ) ) / DAY_IN_SECONDS > 366 ) return self::fail( 'Choose a date range of no more than 367 days.' );
		if ( ! in_array( $group, array( 'day', 'month' ), true ) ) return self::fail( 'Invalid history grouping.' );
		$table = self::table( 'days' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE source=%s AND day BETWEEN %s AND %s ORDER BY day DESC LIMIT 367", $source, $from, $to ), ARRAY_A );
		if ( $wpdb->last_error ) return self::fail( 'Could not read saved history.' );
		$all = $wpdb->get_row( $wpdb->prepare( "SELECT SUM(increase_cents) AS amount,MIN(day) AS first_day,COUNT(*) AS days FROM $table WHERE source=%s", $source ), ARRAY_A );
		$out = array(); $total = 0;
		foreach ( $rows as $r ) {
			$period = 'month' === $group ? substr( $r['day'], 0, 7 ) : $r['day'];
			if ( ! isset( $out[$period] ) ) $out[$period] = array( 'period' => $period, 'increase_cents' => 0, 'daily' => null === $r['daily'] ? null : (int) $r['daily'], 'monthly' => null === $r['monthly'] ? null : (int) $r['monthly'], 'last_at' => $r['last_at'] . 'Z', 'samples' => 0, 'flags' => 0, 'days' => 0 );
			$out[$period]['increase_cents'] += (int) $r['increase_cents'];
			$out[$period]['samples'] += (int) $r['samples'];
			$out[$period]['flags'] |= (int) $r['flags'];
			$out[$period]['days']++;
			$total += (int) $r['increase_cents'];
		}
		$status = get_option( 'afcn_vendo_history_status', array() );
		$last = isset( $status['last_success'] ) ? (int) $status['last_success'] : 0;
		return array( 'rows' => array_values( $out ), 'range_cents' => $total, 'all_time_cents' => (int) ( $all['amount'] ?? 0 ), 'first_day' => $all['first_day'] ?? null, 'days_recorded' => count( $rows ), 'days_requested' => (int) round( ( strtotime( $to ) - strtotime( $from ) ) / DAY_IN_SECONDS ) + 1, 'source' => $source, 'timezone' => get_option( 'afcn_vendo_history_timezone', 'Asia/Manila' ), 'status' => $status, 'stale' => ! $last || time() - $last > 900, 'next_capture' => wp_next_scheduled( 'afcn_vendo_capture' ) );
	}


	/**
	 * One grouped SQL query for all saved VENDO sources in the selected range.
	 * Do not add per-Vendo sums to derive All Vendos: the router's combined
	 * counter has its own source and 4xx aliases share script_N history.
	 */
	public static function print_report( $from, $to ) {
		global $wpdb;
		$combined = self::report( 'total', $from, $to, 'day' );
		if ( is_wp_error( $combined ) ) return $combined;
		$table = self::table( 'days' );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT source, SUM(increase_cents) AS increase_cents, COUNT(DISTINCT day) AS days_recorded, SUM(samples) AS samples, BIT_OR(flags) AS flags
				 FROM $table
				 WHERE day BETWEEN %s AND %s AND source LIKE %s
				 GROUP BY source ORDER BY source LIMIT 1000",
				$from, $to, 'script\_%'
			),
			ARRAY_A
		);
		if ( $wpdb->last_error ) return self::fail( 'Could not read saved Vendo sales.' );
		// Last saved daily/monthly counter values inside the requested period.
		// These are snapshot readings, not sums of sales across the date range.
		$latest = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT d.source,d.daily,d.monthly,d.day
				 FROM $table d
				 INNER JOIN (
				   SELECT source, MAX(day) AS newest_day FROM $table
				   WHERE day BETWEEN %s AND %s AND source LIKE %s GROUP BY source
				 ) recent ON recent.source=d.source AND recent.newest_day=d.day",
				$from, $to, 'script\\_%'
			),
			ARRAY_A
		);
		if ( $wpdb->last_error ) return self::fail( 'Could not read saved counter readings.' );
		$last_readings = array();
		foreach ( (array) $latest as $reading ) {
			$last_readings[ $reading['source'] ] = $reading;
		}
		$vendos = array();
		foreach ( (array) $rows as $row ) {
			if ( ! preg_match( '/^script_(\d{1,3})$/D', (string) $row['source'], $matches ) ) continue;
			$vendos[] = array(
				'number' => (int) $matches[1],
				'increase_cents' => (int) $row['increase_cents'],
				'days_recorded' => (int) $row['days_recorded'],
				'samples' => (int) $row['samples'],
				'flags' => (int) $row['flags'],
				'daily_cents' => isset( $last_readings[ $row['source'] ] ) && null !== $last_readings[ $row['source'] ]['daily'] ? (int) $last_readings[ $row['source'] ]['daily'] : null,
				'monthly_cents' => isset( $last_readings[ $row['source'] ] ) && null !== $last_readings[ $row['source'] ]['monthly'] ? (int) $last_readings[ $row['source'] ]['monthly'] : null,
			);
		}
		$last_combined = $wpdb->get_row(
			$wpdb->prepare( "SELECT daily, monthly FROM $table WHERE source=%s AND day BETWEEN %s AND %s ORDER BY day DESC LIMIT 1", 'total', $from, $to ),
			ARRAY_A
		);
		if ( $wpdb->last_error ) return self::fail( 'Could not read saved combined counters.' );
		return array(
			'from' => $from,
			'to' => $to,
			'days_requested' => $combined['days_requested'],
			'total' => array(
				'daily_cents' => $last_combined && null !== $last_combined['daily'] ? (int) $last_combined['daily'] : null,
				'monthly_cents' => $last_combined && null !== $last_combined['monthly'] ? (int) $last_combined['monthly'] : null,
				'increase_cents' => $combined['range_cents'],
				'days_recorded' => $combined['days_recorded'],
				'flags' => array_reduce( $combined['rows'], function ( $flags, $day ) { return $flags | (int) $day['flags']; }, 0 ),
			),
			'vendos' => $vendos,
			'timezone' => $combined['timezone'],
			'generated_at' => current_time( 'mysql' ),
			'stale' => $combined['stale'],
		);
	}

	public static function ajax_print() {
		if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( array( 'message' => 'Access denied.' ), 403 );
		check_ajax_referer( 'afc_vendo_sales', 'nonce' );
		$mode = isset( $_POST['mode'] ) && is_scalar( $_POST['mode'] ) ? sanitize_key( wp_unslash( (string) $_POST['mode'] ) ) : 'history';
		if ( 'live' === $mode ) {
			if ( ! class_exists( '\\AFC_Vendo_Sales' ) ) wp_send_json_error( array( 'message' => 'VENDO connection is unavailable.' ), 503 );
			$reading = \AFC_Vendo_Sales::history_snapshot();
			if ( is_wp_error( $reading ) ) wp_send_json_error( array( 'message' => $reading->get_error_message() ), 502 );
			$vendos = array();
			foreach ( $reading['items'] as $key => $values ) {
				if ( ! preg_match( '/^script_(\d{1,3})$/D', (string) $key, $match ) ) continue;
				$vendos[] = array(
					'number' => (int) $match[1],
					'daily_cents' => isset( $values['daily'] ) ? (int) $values['daily'] : null,
					'monthly_cents' => isset( $values['monthly'] ) ? (int) $values['monthly'] : null,
				);
			}
			wp_send_json_success( array(
				'mode' => 'live',
				'vendos' => $vendos,
				'total' => isset( $reading['items']['total'] ) ? $reading['items']['total'] : array(),
				'captured_at' => $reading['captured_at'],
				'timezone' => $reading['timezone'],
				'invalid' => $reading['invalid'],
			) );
		}
		if ( 'history' !== $mode ) wp_send_json_error( array( 'message' => 'Invalid print mode.' ), 400 );
		$setup = self::install();
		if ( is_wp_error( $setup ) ) wp_send_json_error( array( 'message' => $setup->get_error_message() ), 500 );
		$from = isset( $_POST['from'] ) && is_scalar( $_POST['from'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['from'] ) ) : '';
		$to = isset( $_POST['to'] ) && is_scalar( $_POST['to'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['to'] ) ) : '';
		$result = self::print_report( $from, $to );
		if ( is_wp_error( $result ) ) wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		wp_send_json_success( $result );
	}

	public static function ajax( $capture = false ) {
		if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( array( 'message' => 'Access denied.' ), 403 );
		check_ajax_referer( 'afc_vendo_sales', 'nonce' );
		$setup = self::install();
		if ( is_wp_error( $setup ) ) wp_send_json_error( array( 'message' => $setup->get_error_message() ), 500 );
		if ( $capture ) $result = self::capture();
		else {
			$fields = array();
			foreach ( array( 'number', 'from', 'to', 'group' ) as $key ) {
				$value = $_POST[$key] ?? '';
				if ( ! is_scalar( $value ) ) wp_send_json_error( array( 'message' => 'Invalid report input.' ), 400 );
				$fields[$key] = sanitize_text_field( wp_unslash( (string) $value ) );
			}
			$result = self::report( $fields['number'], $fields['from'], $fields['to'], $fields['group'] );
		}
		if ( is_wp_error( $result ) ) wp_send_json_error( array( 'message' => $result->get_error_message() ), $capture ? 502 : 400 );
		wp_send_json_success( $result );
	}
}
