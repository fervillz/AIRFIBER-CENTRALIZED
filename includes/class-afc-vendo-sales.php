<?php
/**
 * Read-only VENDO sales viewer for Classic Basic Payment.
 *
 * Only numeric values from explicitly named MikroTik scripts are exposed.
 * All RouterOS access happens server-side using a saved BETA connection.
 */
defined( 'ABSPATH' ) || exit;

final class AFC_Vendo_Sales {
	const HOST = '10.13.88.254';
	const NONCE = 'afc_vendo_sales';
	const MAX_NUMBER = 999;
	const CACHE_TTL = 20;
	private static $capture_deadline = 0;

	public static function init() {
		add_action( 'wp_ajax_afc_vendo_sales', array( __CLASS__, 'ajax_sales' ) );
		add_action( 'wp_ajax_afc_vendo_sales_batch', array( __CLASS__, 'ajax_sales_batch' ) );
		add_action( 'wp_ajax_afc_vendo_netwatch', array( __CLASS__, 'ajax_netwatch' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin' ), 55 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_frontend' ), 55 );
	}

	public static function enqueue_admin( $hook ) {
		if ( 'toplevel_page_airfiber-centralized' !== $hook ) return;
		self::enqueue();
	}

	public static function enqueue_frontend() {
		if ( ! class_exists( 'AFC_Frontend_Page' ) || ! AFC_Frontend_Page::is_app_request() ) return;
		self::enqueue();
	}

	private static function enqueue() {
		if ( ! current_user_can( 'manage_options' ) ) return;
		wp_enqueue_style( 'afc-vendo-sales', AFC_URL . 'assets/css/vendo-sales.css', array(), AFC_VERSION );
		wp_enqueue_script( 'afc-vendo-sales', AFC_URL . 'assets/js/vendo-sales.js', array( 'jquery', 'afc-basic-payments' ), AFC_VERSION, true );
		wp_enqueue_style( 'afcn-vendo-history', AFC_URL . 'next/features/vendo-history/history.css', array( 'afc-vendo-sales' ), AFC_VERSION );
		wp_enqueue_script( 'afcn-vendo-history', AFC_URL . 'next/features/vendo-history/history.js', array( 'afc-vendo-sales' ), AFC_VERSION, true );
		wp_enqueue_script( 'afcn-vendo-ranges', AFC_URL . 'next/features/vendo-history/ranges.js', array( 'afcn-vendo-history' ), AFC_VERSION, true );
		wp_enqueue_script( 'afcn-vendo-print', AFC_URL . 'next/features/vendo-history/print.js', array( 'afcn-vendo-ranges' ), AFC_VERSION, true );
		wp_enqueue_script( 'afcn-vendo-collections', AFC_URL . 'next/features/vendo-history/collections.js', array( 'afc-vendo-sales' ), AFC_VERSION, true );
		wp_enqueue_style( 'afcn-vendo-collections', AFC_URL . 'next/features/vendo-history/collections.css', array( 'afc-vendo-sales' ), AFC_VERSION );
		wp_enqueue_script( 'afcn-vendo-quick-entry', AFC_URL . 'next/features/vendo-history/quick-entry.js', array( 'afcn-vendo-collections' ), AFC_VERSION, true );
		wp_enqueue_style( 'afcn-vendo-quick-entry', AFC_URL . 'next/features/vendo-history/quick-entry.css', array( 'afcn-vendo-collections' ), AFC_VERSION );
		wp_localize_script( 'afc-vendo-sales', 'afcVendoSales', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( self::NONCE ),
			'owners' => self::owner_rows(),
			'host' => self::HOST,
			'currentUser' => wp_get_current_user()->display_name,
			'historyToday' => wp_date( 'Y-m-d', null, new DateTimeZone( get_option( 'afcn_vendo_history_timezone', 'Asia/Manila' ) ) ),
			'reset' => array( 'daily' => 'Router schedule', 'monthly' => 'Router schedule' ),
		) );
	}

	private static function owner_rows() {
		if ( function_exists( 'afcn_directory_option' ) ) {
			$data = get_option( afcn_directory_option(), array() );
			if ( isset( $data['rows'] ) ) return afcn_directory_search_rows( $data );
		}
		$file = AFC_PATH . 'data/vendo-owners.txt';
		if ( ! is_readable( $file ) ) return array();
		$rows = array();
		$lines = file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		foreach ( (array) $lines as $line ) {
			if ( 0 === strpos( trim( $line ), '#' ) ) continue;
			$parts = explode( '|', $line, 3 );
			if ( 3 !== count( $parts ) || ! ctype_digit( trim( $parts[0] ) ) ) continue;
			$number = (int) trim( $parts[0] );
			if ( $number > self::MAX_NUMBER ) continue;
			$rows[] = array(
				'number' => $number,
				'owner' => sanitize_text_field( trim( $parts[2] ) ),
				'location' => sanitize_text_field( trim( $parts[1] ) ),
			);
		}
		return $rows;
	}

	private static function connection() {
		if ( ! class_exists( '\Airfiber\Next\Connection_Store' ) || ! class_exists( '\Airfiber\Next\Secret_Store' ) ) {
			return new WP_Error( 'afc_vendo_connections', 'BETA Connections is unavailable. Save a RouterOS connection for ' . self::HOST . ' first.' );
		}
		foreach ( \Airfiber\Next\Connection_Store::all() as $record ) {
			$config = isset( $record['config'] ) && is_array( $record['config'] ) ? $record['config'] : array();
			$host = isset( $config['host'] ) ? trim( (string) $config['host'] ) : '';
			if ( self::HOST !== $host || empty( $record['id'] ) ) continue;
			$user = isset( $config['username'] ) ? trim( (string) $config['username'] ) : '';
			$password = \Airfiber\Next\Secret_Store::get( $record['id'], 'password', '' );
			if ( is_wp_error( $password ) ) return $password;
			if ( '' === $user || '' === (string) $password ) continue;
			$protocol = isset( $config['protocol'] ) && 'api-ssl' === $config['protocol'] ? 'api-ssl' : 'api';
			$port = isset( $config['port'] ) ? (int) $config['port'] : 0;
			if ( $port < 1 || $port > 65535 ) $port = 'api-ssl' === $protocol ? 8729 : 8728;
			return array(
				'host' => self::HOST,
				'username' => $user,
				'password' => (string) $password,
				'protocol' => $protocol,
				'port' => $port,
				'verify_ssl' => ! empty( $config['verify_ssl'] ) && '0' !== (string) $config['verify_ssl'],
			);
		}
		return new WP_Error( 'afc_vendo_missing_connection', 'Save a MikroTik RouterOS API connection to 10.13.88.254 in BETA → Connections, including a username and password with read access to System → Scripts.' );
	}

	private static function exact_read( $socket, $size ) {
		$data = '';
		if ( $size < 0 || $size > 16384 ) return false;
		while ( strlen( $data ) < $size && ! feof( $socket ) ) {
			if ( self::$capture_deadline ) {
				$remaining = self::$capture_deadline - microtime( true );
				if ( $remaining <= 0 ) return false;
				stream_set_timeout( $socket, (int) $remaining, (int) ( ( $remaining - floor( $remaining ) ) * 1000000 ) );
			}
			$part = fread( $socket, $size - strlen( $data ) );
			if ( false === $part || '' === $part ) return false;
			$data .= $part;
		}
		return strlen( $data ) === $size ? $data : false;
	}

	private static function read_word( $socket ) {
		$first = self::exact_read( $socket, 1 );
		if ( false === $first ) return false;
		$head = ord( $first );
		if ( 0 === $head ) return '';
		if ( $head < 0x80 ) {
			$size = $head;
		} elseif ( $head < 0xC0 ) {
			$x = self::exact_read( $socket, 1 ); if ( false === $x ) return false;
			$size = ( ( $head & 0x3F ) << 8 ) + ord( $x );
		} elseif ( $head < 0xE0 ) {
			$x = self::exact_read( $socket, 2 ); if ( false === $x ) return false;
			$n = unpack( 'n', $x ); $size = ( ( $head & 0x1F ) << 16 ) + $n[1];
		} elseif ( $head < 0xF0 ) {
			$x = self::exact_read( $socket, 3 ); if ( false === $x ) return false;
			$n = unpack( 'N', chr( $head & 0x0F ) . $x ); $size = $n[1];
		} else {
			$x = self::exact_read( $socket, 4 ); if ( false === $x ) return false;
			$n = unpack( 'N', $x ); $size = $n[1];
		}
		return self::exact_read( $socket, $size );
	}

	private static function sentence( $socket, $words ) {
		foreach ( $words as $word ) {
			$length = strlen( $word );
			if ( $length > 8192 ) return false;
			if ( $length < 0x80 ) $head = chr( $length );
			elseif ( $length < 0x4000 ) $head = pack( 'n', $length | 0x8000 );
			else $head = chr( ( $length >> 16 ) | 0xC0 ) . pack( 'n', $length & 0xFFFF );
			$bytes = $head . $word;
			$offset = 0;
			while ( $offset < strlen( $bytes ) ) {
				$sent = fwrite( $socket, substr( $bytes, $offset ) );
				if ( ! is_int( $sent ) || $sent < 1 ) return false;
				$offset += $sent;
			}
		}
		return 1 === fwrite( $socket, chr( 0 ) );
	}

	private static function response( $socket, $row_limit = 2 ) {
		$rows = array();
		$current = array();
		for ( $n = 0; $n < max( 160, $row_limit * 12 ); $n++ ) {
			$word = self::read_word( $socket );
			if ( false === $word ) return new WP_Error( 'afc_vendo_timeout', 'RouterOS connection timed out or returned an oversized response.' );
			if ( '' === $word ) {
				$type = isset( $current[0] ) ? $current[0] : '';
				if ( '!trap' === $type || '!fatal' === $type ) {
					return new WP_Error( 'afc_vendo_trap', isset( $current['message'] ) ? sanitize_text_field( $current['message'] ) : 'RouterOS rejected the request.' );
				}
				if ( '!re' === $type ) {
					unset( $current[0] );
					if ( count( $rows ) >= $row_limit ) return new WP_Error( 'afc_vendo_reply_limit', 'RouterOS returned more Netwatch/script records than the safe response limit.' );
					$rows[] = $current;
				}
				if ( '!done' === $type ) return $rows;
				$current = array();
				continue;
			}
			if ( '=' === substr( $word, 0, 1 ) ) {
				$parts = explode( '=', substr( $word, 1 ), 2 );
				$current[ $parts[0] ] = isset( $parts[1] ) ? $parts[1] : '';
			} else {
				$current[] = $word;
			}
		}
		return new WP_Error( 'afc_vendo_reply_limit', 'RouterOS response exceeded the allowed reply size.' );
	}


	/**
	 * Map 10.0.N.251 to N and 10.3.N.251 to 300+N, including operator exceptions. Other hosts are
	 * intentionally ignored; they might monitor unrelated equipment.
	 * Netwatch state is refreshed in one read-only API call.
	 */
	private static function netwatch_rows() {
		$credentials = self::connection();
		if ( is_wp_error( $credentials ) ) return $credentials;
		$ssl = 'api-ssl' === $credentials['protocol'];
		$context = stream_context_create( array( 'ssl' => array(
			'verify_peer' => $ssl && $credentials['verify_ssl'],
			'verify_peer_name' => $ssl && $credentials['verify_ssl'],
		) ) );
		$socket = @stream_socket_client(
			( $ssl ? 'tls://' : 'tcp://' ) . self::HOST . ':' . $credentials['port'],
			$error_no, $error_text, 5, STREAM_CLIENT_CONNECT, $context
		);
		if ( ! is_resource( $socket ) ) return new WP_Error( 'afc_vendo_netwatch_connect', 'Cannot reach VENDO core RouterOS Netwatch. Check the API connection.' );
		stream_set_timeout( $socket, 8 );
		if ( ! self::sentence( $socket, array( '/login', '=name=' . $credentials['username'], '=password=' . $credentials['password'] ) ) ) {
			fclose( $socket );
			return new WP_Error( 'afc_vendo_netwatch_login', 'RouterOS login could not be sent.' );
		}
		$login = self::response( $socket );
		if ( is_wp_error( $login ) ) {
			fclose( $socket );
			return $login;
		}
		if ( ! self::sentence( $socket, array( '/tool/netwatch/print', '=.proplist=host,status,since,disabled' ) ) ) {
			fclose( $socket );
			return new WP_Error( 'afc_vendo_netwatch_read', 'Netwatch request could not be sent.' );
		}
		$rows = self::response( $socket, 600 );
		fclose( $socket );
		if ( is_wp_error( $rows ) ) return $rows;
		if ( empty( $rows ) ) return new WP_Error( 'afc_vendo_netwatch_empty', 'Netwatch returned no entries from ' . self::HOST . '. Check the saved router connection and Netwatch read permissions.' );
		$output = array();
		$conflicts = array();
		$matched_hosts = 0;
		foreach ( $rows as $row ) {
			$host = isset( $row['host'] ) ? trim( (string) $row['host'] ) : '';
			// RouterOS can append @vrf to a Netwatch host. Match its address.
			$host = explode( '@', $host, 2 )[0];
			if ( ! preg_match( '/^10\.(0|3)\.(\d{1,3})\.251$/', $host, $match ) ) continue;
			$octet = (int) $match[2];
			if ( $octet > 255 ) continue;
			$matched_hosts++;
			$number = '3' === $match[1] ? 300 + $octet : $octet;
			// Operator-supplied exception: 10.3.23.251 identifies Vendo 332.
			if ( '10.3.23.251' === $host ) $number = 332;
			if ( ! empty( $row['disabled'] ) && in_array( strtolower( (string) $row['disabled'] ), array( 'true', 'yes', '1' ), true ) ) continue;
			$status = isset( $row['status'] ) ? strtolower( trim( (string) $row['status'] ) ) : '';
			if ( ! in_array( $status, array( 'up', 'down' ), true ) ) $status = 'unknown';
			if ( isset( $output[ $number ] ) ) {
				$conflicts[ $number ] = true;
				continue;
			}
			$output[ $number ] = array(
				'number' => $number,
				'host' => $host,
				'status' => $status,
				'since' => isset( $row['since'] ) ? substr( sanitize_text_field( $row['since'] ), 0, 40 ) : '',
			);
		}
		foreach ( array_keys( $conflicts ) as $number ) {
			$output[ $number ]['status'] = 'unknown';
			$output[ $number ]['since'] = '';
		}
		if ( empty( $output ) ) {
			if ( 0 === $matched_hosts ) return new WP_Error( 'afc_vendo_netwatch_no_match', 'Netwatch returned ' . count( $rows ) . ' entries, but none match VENDO hosts 10.0.N.251 or 10.3.N.251.' );
			return new WP_Error( 'afc_vendo_netwatch_disabled', 'Netwatch returned matching VENDO hosts, but all matching entries are disabled.' );
		}
		ksort( $output, SORT_NUMERIC );
		return array_values( $output );
	}

	public static function ajax_netwatch() {
		if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( array( 'message' => 'Access denied.' ), 403 );
		check_ajax_referer( self::NONCE, 'nonce' );
		$key = 'afc_vendo_netwatch_v3';
		$items = get_transient( $key );
		if ( ! is_array( $items ) ) {
			$items = self::netwatch_rows();
			if ( is_wp_error( $items ) ) wp_send_json_error( array( 'message' => $items->get_error_message() ), 502 );
			set_transient( $key, $items, self::CACHE_TTL );
		}
		wp_send_json_success( array(
			'items' => $items,
			'captured_at' => current_time( 'mysql' ),
			'cache_seconds' => self::CACHE_TTL,
		) );
	}

	private static function parse_amount( $source ) {
		$source = trim( (string) $source );
		// Values are written directly into script Source, never executed.
		if ( ! preg_match( '/^(?:PHP|₱)?\s*([0-9]+(?:,[0-9]{3})*(?:\.[0-9]{1,2})?)\s*$/u', $source, $matches ) ) return null;
		return (float) str_replace( ',', '', $matches[1] );
	}

	/** Bounded collector; discovers counter names, reads only matching sources, never runs scripts. */
	public static function history_snapshot() {
		$c = self::connection();
		if ( is_wp_error( $c ) ) return $c;
		$ssl = 'api-ssl' === $c['protocol'];
		$context = stream_context_create( array( 'ssl' => array( 'verify_peer' => $ssl && $c['verify_ssl'], 'verify_peer_name' => $ssl && $c['verify_ssl'] ) ) );
		$s = @stream_socket_client( ( $ssl ? 'tls://' : 'tcp://' ) . self::HOST . ':' . $c['port'], $errno, $error, 5, STREAM_CLIENT_CONNECT, $context );
		if ( ! is_resource( $s ) ) return new WP_Error( 'history_connect', 'VENDO API is unreachable; previous history is preserved.' );
		self::$capture_deadline = microtime( true ) + 25;
		try {
			self::sentence( $s, array( '/login', '=name=' . $c['username'], '=password=' . $c['password'] ) );
			$login = self::response( $s );
			if ( is_wp_error( $login ) ) return $login;
			self::sentence( $s, array( '/system/clock/print', '=.proplist=time-zone-name,date,time' ) );
			$clock = self::response( $s );
			if ( is_wp_error( $clock ) || empty( $clock[0]['time-zone-name'] ) ) return new WP_Error( 'history_clock', 'Cannot verify router time zone.' );
			$zone = $clock[0]['time-zone-name'];
			try {
				$router_time = new DateTimeImmutable( $clock[0]['date'] . ' ' . $clock[0]['time'], new DateTimeZone( $zone ) );
			} catch ( Exception $e ) { return new WP_Error( 'history_clock', 'Router clock is invalid.' ); }
			if ( abs( $router_time->getTimestamp() - time() ) > 120 ) return new WP_Error( 'history_clock', 'Router and server clocks differ by more than two minutes.' );
			self::sentence( $s, array( '/system/script/print', '=.proplist=name' ) );
			$inventory = self::response( $s, 2500 );
			if ( is_wp_error( $inventory ) ) return $inventory;
			$names = array();
			foreach ( $inventory as $row ) {
				$name = isset( $row['name'] ) ? $row['name'] : '';
				if ( preg_match( '/^AirFiber - Centralize ([0-9]{1,3}) - (Daily|Monthly)$/D', $name ) || in_array( $name, array( 'TotalDailySales', 'TotalMonthlySales' ), true ) ) {
					if ( isset( $names[$name] ) ) return new WP_Error( 'history_duplicate', 'Duplicate VENDO counter names; capture skipped.' );
					$names[$name] = true;
				}
			}
			if ( ! $names || count( $names ) > 2002 ) return new WP_Error( 'history_inventory', 'Counter inventory is empty or exceeds the limit.' );
			$items = array(); $invalid = 0;
			foreach ( array_chunk( array_keys( $names ), 80 ) as $chunk ) {
				$words = array( '/system/script/print', '=.proplist=name,source' );
				foreach ( $chunk as $i => $name ) { $words[] = '?name=' . $name; if ( $i ) $words[] = '?#|'; }
				if ( ! self::sentence( $s, $words ) ) return new WP_Error( 'history_write', 'Counter read failed.' );
				$rows = self::response( $s, count( $chunk ) );
				if ( is_wp_error( $rows ) ) return $rows;
				foreach ( $rows as $row ) {
					if ( ! isset( $row['name'], $names[$row['name']] ) ) continue;
					$name = $row['name'];
					$amount = isset( $row['source'] ) ? self::parse_amount( $row['source'] ) : null;
					if ( null === $amount || $amount > 9999999999.99 ) { $invalid++; continue; }
					if ( preg_match( '/^AirFiber - Centralize ([0-9]{1,3}) - (Daily|Monthly)$/D', $name, $m ) ) { $key = 'script_' . (int) $m[1]; $period = strtolower( $m[2] ); }
					else { $key = 'total'; $period = 'TotalDailySales' === $name ? 'daily' : 'monthly'; }
					if ( isset( $items[$key][$period] ) ) return new WP_Error( 'history_duplicate', 'Multiple counter names resolve to the same VENDO source.' );
					$items[$key][$period] = (int) round( $amount * 100 );
				}
			}
			return array( 'items' => $items, 'timezone' => $zone, 'invalid' => $invalid, 'captured_at' => time() );
		} finally { fclose( $s ); self::$capture_deadline = 0; }
	}

	private static function read_scripts( $names ) {
		$credentials = self::connection();
		if ( is_wp_error( $credentials ) ) return $credentials;
		$ssl = 'api-ssl' === $credentials['protocol'];
		$context = stream_context_create( array( 'ssl' => array(
			'verify_peer' => $ssl && $credentials['verify_ssl'],
			'verify_peer_name' => $ssl && $credentials['verify_ssl'],
		) ) );
		$target = ( $ssl ? 'tls://' : 'tcp://' ) . self::HOST . ':' . $credentials['port'];
		$socket = @stream_socket_client( $target, $error_no, $error_text, 5, STREAM_CLIENT_CONNECT, $context );
		if ( ! is_resource( $socket ) ) return new WP_Error( 'afc_vendo_unreachable', 'Could not connect to 10.13.88.254. Verify the WordPress server can reach the router API port.' );
		stream_set_timeout( $socket, 7 );
		if ( ! self::sentence( $socket, array( '/login', '=name=' . $credentials['username'], '=password=' . $credentials['password'] ) ) ) {
			fclose( $socket ); return new WP_Error( 'afc_vendo_login_write', 'Could not send the RouterOS login.' );
		}
		$login = self::response( $socket );
		if ( is_wp_error( $login ) ) { fclose( $socket ); return $login; }
		$out = array();
		foreach ( $names as $name ) {
			if ( ! self::sentence( $socket, array( '/system/script/print', '=.proplist=name,source', '?name=' . $name ) ) ) {
				fclose( $socket ); return new WP_Error( 'afc_vendo_read_write', 'RouterOS script request failed.' );
			}
			$rows = self::response( $socket );
			if ( is_wp_error( $rows ) ) { fclose( $socket ); return $rows; }
			$matched = array_values( array_filter( $rows, function ( $row ) use ( $name ) {
				return isset( $row['name'] ) && (string) $row['name'] === $name;
			} ) );
			$raw = count( $matched ) === 1 && isset( $matched[0]['source'] ) ? (string) $matched[0]['source'] : null;
			$out[ $name ] = array( 'found' => count( $matched ) === 1, 'amount' => null === $raw ? null : self::parse_amount( $raw ) );
		}
		fclose( $socket );
		return $out;
	}



	/**
	 * Uncached monthly counter for a collection audit. Never executes or resets scripts.
	 * Returns a decimal peso amount or WP_Error.
	 */
	public static function collection_monthly( $number ) {
		$number = (int) $number;
		if ( $number < 0 || $number > self::MAX_NUMBER ) {
			return new WP_Error( 'afc_vendo_number', 'Invalid Vendo number.' );
		}
		$script = $number >= 400 && $number <= 499 ? $number - 400 : $number;
		$name = 'AirFiber - Centralize ' . $script . ' - Monthly';
		$rows = self::read_scripts( array( $name ) );
		if ( is_wp_error( $rows ) ) return $rows;
		if ( empty( $rows[$name]['found'] ) || ! isset( $rows[$name]['amount'] ) || ! is_numeric( $rows[$name]['amount'] ) ) {
			return new WP_Error( 'afc_vendo_monthly_missing', 'MikroTik monthly counter is unavailable or invalid.' );
		}
		return (float) $rows[$name]['amount'];
	}

	/**
	 * Fetch up to 30 visible Vendo rows in one AJAX call. All uncached script
	 * reads reuse the same authenticated RouterOS connection; only numeric
	 * amounts are returned to the browser.
	 */
	public static function ajax_sales_batch() {
		if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( array( 'message' => 'Access denied.' ), 403 );
		check_ajax_referer( self::NONCE, 'nonce' );
		$raw = isset( $_POST['numbers'] ) ? (array) wp_unslash( $_POST['numbers'] ) : array();
		if ( ! $raw || count( $raw ) > 30 ) wp_send_json_error( array( 'message' => 'Request 1–30 Vendo numbers.' ), 400 );
		$numbers = array();
		foreach ( $raw as $value ) {
			if ( ! is_scalar( $value ) || ! preg_match( '/^\d{1,3}$/', (string) $value ) || (int) $value > self::MAX_NUMBER ) {
				wp_send_json_error( array( 'message' => 'Invalid Vendo number.' ), 400 );
			}
			$numbers[] = (int) $value;
		}
		$numbers = array_values( array_unique( $numbers ) );
		$pairs = array();
		$missing_names = array();
		foreach ( $numbers as $number ) {
			$script = $number >= 400 && $number <= 499 ? $number - 400 : $number;
			$names = array( 'AirFiber - Centralize ' . $script . ' - Daily', 'AirFiber - Centralize ' . $script . ' - Monthly' );
			$cache_key = 'afc_vendo_' . md5( self::HOST . '|' . implode( '|', $names ) );
			$cached = get_transient( $cache_key );
			$pairs[ $number ] = array( 'names' => $names, 'key' => $cache_key, 'data' => is_array( $cached ) ? $cached : null );
			if ( ! is_array( $cached ) ) $missing_names = array_merge( $missing_names, $names );
		}
		if ( $missing_names ) {
			$read = self::read_scripts( array_values( array_unique( $missing_names ) ) );
			if ( is_wp_error( $read ) ) wp_send_json_error( array( 'message' => $read->get_error_message() ), 502 );
			foreach ( $pairs as $number => &$pair ) {
				if ( null !== $pair['data'] ) continue;
				$pair['data'] = array(
					$pair['names'][0] => $read[ $pair['names'][0] ],
					$pair['names'][1] => $read[ $pair['names'][1] ],
				);
				set_transient( $pair['key'], $pair['data'], self::CACHE_TTL );
			}
			unset( $pair );
		}
		$results = array();
		foreach ( $pairs as $number => $pair ) {
			$data = $pair['data'];
			$results[ (string) $number ] = array(
				'daily' => $data[ $pair['names'][0] ],
				'monthly' => $data[ $pair['names'][1] ],
			);
		}
		wp_send_json_success( array( 'items' => $results, 'updated_at' => current_time( 'mysql' ) ) );
	}

	public static function ajax_sales() {
		if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( array( 'message' => 'Access denied.' ), 403 );
		check_ajax_referer( self::NONCE, 'nonce' );
		$number = isset( $_POST['number'] ) ? trim( (string) wp_unslash( $_POST['number'] ) ) : '';
		$totals_only = isset( $_POST['totals'] ) && '1' === (string) $_POST['totals'];
		if ( ! $totals_only && ( ! preg_match( '/^\d{1,3}$/', $number ) || (int) $number > self::MAX_NUMBER ) ) {
			wp_send_json_error( array( 'message' => 'Enter a Vendo number from 0 to 999.' ), 400 );
		}
		$script_number = $totals_only ? null : (int) $number;
		if ( null !== $script_number && $script_number >= 400 && $script_number <= 499 ) $script_number -= 400;
		$names = $totals_only
			? array( 'TotalDailySales', 'TotalMonthlySales' )
			: array( 'AirFiber - Centralize ' . $script_number . ' - Daily', 'AirFiber - Centralize ' . $script_number . ' - Monthly' );
		$cache_key = 'afc_vendo_' . md5( self::HOST . '|' . implode( '|', $names ) );
		$data = get_transient( $cache_key );
		if ( ! is_array( $data ) ) {
			$data = self::read_scripts( $names );
			if ( is_wp_error( $data ) ) wp_send_json_error( array( 'message' => $data->get_error_message() ), 502 );
			set_transient( $cache_key, $data, self::CACHE_TTL );
		}
		$result = array(
			'daily' => $data[ $names[0] ],
			'monthly' => $data[ $names[1] ],
			'updated_at' => current_time( 'mysql' ),
			'period' => array( 'reset_schedule' => 'Router-managed; may differ by counter.' ),
		);
		if ( ! $totals_only ) {
			$result['number'] = (int) $number;
			$result['script_number'] = $script_number;
			$owners = self::owner_rows();
			foreach ( $owners as $entry ) {
				if ( $entry['number'] === (int) $number ) {
					$result['owner'] = $entry['owner'];
					$result['location'] = $entry['location'];
					break;
				}
			}
			if ( ! isset( $result['owner'] ) ) {
				$result['owner'] = 'Not mapped';
				$result['location'] = '';
			}
		}
		wp_send_json_success( $result );
	}
}
