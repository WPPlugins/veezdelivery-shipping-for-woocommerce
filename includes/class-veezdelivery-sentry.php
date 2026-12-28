<?php
/**
 * VeezDelivery Lightweight Isolated Sentry Reporter (Zero Dependencies)
 *
 * Full-signal Sentry Envelope reporter for WordPress/WooCommerce:
 * - Errors & Exceptions (type: event)
 * - Structured Logs (type: log)
 * - Distributed Tracing & Spans (type: transaction + sentry-trace header)
 * - Application Metrics (type: trace_metric — counters & distributions)
 * - Optional PHP Excimer Profiling (type: profile when excimer extension is loaded)
 *
 * Opt-in only (WordPress.org compliant, no PII or API keys sent).
 *
 * @package VeezDelivery_Shipping
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VeezDelivery_Sentry {

	/**
	 * Default Sentry DSN for the veez-woocommerce project.
	 */
	const DEFAULT_DSN = 'https://a8a18d602a63f28e18cf029484faea47@o4512495924543488.ingest.us.sentry.io/4512498855444480';

	/**
	 * Whether shutdown handler has been registered.
	 *
	 * @var bool
	 */
	private static $initialized = false;

	/**
	 * Severity numbers per OpenTelemetry / Sentry Logs spec.
	 *
	 * @var array
	 */
	private static $severity_map = array(
		'trace' => 1,
		'debug' => 5,
		'info'  => 9,
		'warn'  => 13,
		'error' => 17,
		'fatal' => 21,
	);

	/**
	 * Register isolated shutdown fatal-error listener (only fires for files inside this plugin).
	 */
	public static function init() {
		if ( self::$initialized ) {
			return;
		}
		self::$initialized = true;

		register_shutdown_function( array( __CLASS__, 'handle_shutdown' ) );
	}

	/**
	 * Check whether telemetry reporting is explicitly enabled by the store admin (opt-in).
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		if ( defined( 'VEEZDELIVERY_SENTRY_ENABLED' ) ) {
			return (bool) VEEZDELIVERY_SENTRY_ENABLED;
		}
		$settings = get_option( 'woocommerce_veezdelivery_integration_settings', array() );
		return isset( $settings['enable_telemetry'] ) && 'yes' === $settings['enable_telemetry'];
	}

	/**
	 * Generate a 32-hex-char trace/event ID.
	 *
	 * @return string
	 */
	public static function generate_id( $bytes = 16 ) {
		try {
			return bin2hex( random_bytes( $bytes ) );
		} catch ( \Throwable $e ) {
			return substr( str_replace( '-', '', wp_generate_uuid4() ), 0, $bytes * 2 );
		}
	}

	/**
	 * Start a lightweight transaction (plus optional Excimer profiler if available).
	 *
	 * @param string $name Transaction name (e.g. "POST woocommerce/shipping-quote").
	 * @param string $op   Operation name (e.g. "http.client").
	 * @return array Transaction context handle.
	 */
	public static function start_transaction( $name, $op = 'http.client' ) {
		$trace_id = self::generate_id( 16 );
		$span_id  = self::generate_id( 8 );
		$profiler = null;

		if ( self::is_enabled() && extension_loaded( 'excimer' ) && class_exists( 'ExcimerProfiler' ) ) {
			try {
				$profiler = new \ExcimerProfiler();
				$profiler->setPeriod( 0.01 );
				$profiler->setEventType( EXCIMER_REAL );
				$profiler->start();
			} catch ( \Throwable $e ) {
				$profiler = null;
			}
		}

		return array(
			'name'         => (string) $name,
			'op'           => (string) $op,
			'trace_id'     => $trace_id,
			'span_id'      => $span_id,
			'start_ts'     => microtime( true ),
			'sentry_trace' => sprintf( '%s-%s-1', $trace_id, $span_id ),
			'profiler'     => $profiler,
		);
	}

	/**
	 * Finish and transmit a transaction, its metrics, and optional Excimer profile.
	 *
	 * @param array  $tx          Transaction handle from start_transaction().
	 * @param string $status      Span status ('ok', 'internal_error', 'invalid_argument', etc.).
	 * @param array  $tags        Key-value tags (no PII).
	 * @param array  $data        Span data attributes.
	 */
	public static function finish_transaction( $tx, $status = 'ok', $tags = array(), $data = array() ) {
		if ( ! self::is_enabled() || ! is_array( $tx ) || empty( $tx['trace_id'] ) ) {
			return;
		}

		$end_ts      = microtime( true );
		$start_ts    = isset( $tx['start_ts'] ) ? (float) $tx['start_ts'] : $end_ts;
		$duration_ms = round( max( 0, ( $end_ts - $start_ts ) * 1000 ), 2 );
		$event_id    = self::generate_id( 16 );
		$env         = self::get_environment();
		$release     = self::get_release();
		$base_tags   = self::get_base_tags();

		$transaction = array(
			'event_id'        => $event_id,
			'type'            => 'transaction',
			'transaction'     => $tx['name'],
			'start_timestamp' => $start_ts,
			'timestamp'       => $end_ts,
			'platform'        => 'php',
			'environment'     => $env,
			'release'         => $release,
			'sdk'             => self::get_sdk_meta(),
			'contexts'        => array(
				'trace' => array(
					'trace_id' => $tx['trace_id'],
					'span_id'  => $tx['span_id'],
					'op'       => $tx['op'],
					'status'   => (string) $status,
					'data'     => $data,
				),
			),
			'spans'           => array(),
			'tags'            => array_merge( $base_tags, is_array( $tags ) ? $tags : array() ),
			'measurements'    => array(
				'duration_ms' => array(
					'value' => $duration_ms,
					'unit'  => 'millisecond',
				),
			),
		);

		$items = array(
			array(
				'header' => array( 'type' => 'transaction' ),
				'body'   => $transaction,
			),
		);

		// Attach PHP Excimer profile if captured
		if ( ! empty( $tx['profiler'] ) && is_object( $tx['profiler'] ) ) {
			try {
				$tx['profiler']->stop();
				$excimer_log = $tx['profiler']->getLog();
				$profile     = self::build_excimer_profile( $excimer_log, $tx, $event_id, $env, $release );
				if ( $profile ) {
					$items[] = array(
						'header' => array( 'type' => 'profile' ),
						'body'   => $profile,
					);
				}
			} catch ( \Throwable $e ) {
				// Gracefully skip profile on error
			}
		}

		// Attach trace-connected Application Metrics (count + duration distribution)
		$metric_attrs = self::format_attributes(
			array_merge(
				array(
					'sentry.environment' => $env,
					'sentry.release'     => $release,
					'op'                 => $tx['op'],
					'status'             => (string) $status,
				),
				is_array( $tags ) ? $tags : array()
			)
		);

		$metrics_payload = array(
			'items' => array(
				array(
					'timestamp'  => $end_ts,
					'trace_id'   => $tx['trace_id'],
					'span_id'    => $tx['span_id'],
					'name'       => 'veez.wc.api.requests',
					'type'       => 'counter',
					'value'      => 1,
					'attributes' => $metric_attrs,
				),
				array(
					'timestamp'  => $end_ts,
					'trace_id'   => $tx['trace_id'],
					'span_id'    => $tx['span_id'],
					'name'       => 'veez.wc.api.duration_ms',
					'type'       => 'distribution',
					'unit'       => 'millisecond',
					'value'      => $duration_ms,
					'attributes' => $metric_attrs,
				),
			),
		);

		$items[] = array(
			'header' => array(
				'type'         => 'trace_metric',
				'item_count'   => 2,
				'content_type' => 'application/vnd.sentry.items.trace-metric+json',
			),
			'body'   => $metrics_payload,
		);

		self::send_envelope( $items, $event_id, $tx['trace_id'] );
	}

	/**
	 * Emit a Sentry Structured Log item (Logs in Sentry).
	 *
	 * @param string      $level      Log level ('trace', 'debug', 'info', 'warn', 'error', 'fatal').
	 * @param string      $body       Log message (no PII or API keys).
	 * @param array       $attributes Structured key-value attributes.
	 * @param string|null $trace_id   Optional trace_id to correlate log with a trace.
	 */
	public static function capture_log( $level, $body, $attributes = array(), $trace_id = null ) {
		if ( ! self::is_enabled() ) {
			return;
		}

		$norm_level = strtolower( (string) $level );
		if ( 'warning' === $norm_level ) {
			$norm_level = 'warn';
		}
		if ( ! isset( self::$severity_map[ $norm_level ] ) ) {
			$norm_level = 'info';
		}

		$env     = self::get_environment();
		$release = self::get_release();
		$attrs   = self::format_attributes(
			array_merge(
				array(
					'sentry.environment' => $env,
					'sentry.release'     => $release,
					'plugin_version'     => defined( 'VEEZDELIVERY_VERSION' ) ? VEEZDELIVERY_VERSION : 'unknown',
				),
				is_array( $attributes ) ? $attributes : array()
			)
		);

		$log_item = array(
			'timestamp'       => microtime( true ),
			'level'           => $norm_level,
			'severity_number' => self::$severity_map[ $norm_level ],
			'body'            => (string) $body,
			'attributes'      => $attrs,
		);
		if ( ! empty( $trace_id ) ) {
			$log_item['trace_id'] = (string) $trace_id;
		}

		self::send_envelope(
			array(
				array(
					'header' => array(
						'type'         => 'log',
						'item_count'   => 1,
						'content_type' => 'application/vnd.sentry.items.log+json',
					),
					'body'   => array(
						'items' => array( $log_item ),
					),
				),
			)
		);
	}

	/**
	 * Emit a standalone Sentry Application Metric item.
	 *
	 * @param string      $name       Metric name.
	 * @param float|int   $value      Metric numeric value.
	 * @param string      $type       Metric type ('counter', 'gauge', 'distribution').
	 * @param string|null $unit       Optional unit (e.g. 'millisecond').
	 * @param array       $attributes Optional attributes.
	 * @param string|null $trace_id   Optional trace_id.
	 */
	public static function capture_metric( $name, $value, $type = 'counter', $unit = null, $attributes = array(), $trace_id = null ) {
		if ( ! self::is_enabled() ) {
			return;
		}

		$env     = self::get_environment();
		$release = self::get_release();
		$item    = array(
			'timestamp'  => microtime( true ),
			'name'       => (string) $name,
			'type'       => (string) $type,
			'value'      => is_numeric( $value ) ? (float) $value : 1,
			'attributes' => self::format_attributes(
				array_merge(
					array(
						'sentry.environment' => $env,
						'sentry.release'     => $release,
					),
					is_array( $attributes ) ? $attributes : array()
				)
			),
		);
		if ( ! empty( $unit ) ) {
			$item['unit'] = (string) $unit;
		}
		if ( ! empty( $trace_id ) ) {
			$item['trace_id'] = (string) $trace_id;
		}

		self::send_envelope(
			array(
				array(
					'header' => array(
						'type'         => 'trace_metric',
						'item_count'   => 1,
						'content_type' => 'application/vnd.sentry.items.trace-metric+json',
					),
					'body'   => array( 'items' => array( $item ) ),
				),
			)
		);
	}

	/**
	 * Capture fatal PHP errors originating strictly inside this plugin directory.
	 */
	public static function handle_shutdown() {
		if ( ! self::is_enabled() ) {
			return;
		}

		$error = error_get_last();
		if ( ! $error || ! in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true ) ) {
			return;
		}

		$plugin_dir = defined( 'VEEZDELIVERY_PLUGIN_DIR' ) ? wp_normalize_path( VEEZDELIVERY_PLUGIN_DIR ) : '';
		$error_file = isset( $error['file'] ) ? wp_normalize_path( $error['file'] ) : '';

		if ( empty( $plugin_dir ) || empty( $error_file ) || false === strpos( $error_file, $plugin_dir ) ) {
			return;
		}

		self::send_event(
			array(
				'level'     => 'fatal',
				'exception' => array(
					'values' => array(
						array(
							'type'       => 'FatalError',
							'value'      => $error['message'],
							'stacktrace' => array(
								'frames' => array(
									array(
										'filename' => basename( $error_file ),
										'abs_path' => $error_file,
										'lineno'   => isset( $error['line'] ) ? (int) $error['line'] : 0,
										'in_app'   => true,
									),
								),
							),
						),
					),
				),
			)
		);
	}

	/**
	 * Capture an exception thrown within the plugin.
	 *
	 * @param \Throwable $exception Exception instance.
	 * @param array      $tags      Optional key-value tags.
	 * @param array      $extra     Optional extra metadata (no PII).
	 */
	public static function capture_exception( $exception, $tags = array(), $extra = array() ) {
		if ( ! self::is_enabled() || ! ( $exception instanceof \Throwable ) ) {
			return;
		}

		$frames = array();
		foreach ( array_reverse( $exception->getTrace() ) as $trace ) {
			$file     = isset( $trace['file'] ) ? $trace['file'] : '';
			$frames[] = array(
				'filename' => $file ? basename( $file ) : '<internal>',
				'abs_path' => $file,
				'function' => isset( $trace['function'] ) ? $trace['function'] : null,
				'lineno'   => isset( $trace['line'] ) ? (int) $trace['line'] : 0,
				'in_app'   => defined( 'VEEZDELIVERY_PLUGIN_DIR' ) && false !== strpos( wp_normalize_path( $file ), wp_normalize_path( VEEZDELIVERY_PLUGIN_DIR ) ),
			);
		}
		$frames[] = array(
			'filename' => basename( $exception->getFile() ),
			'abs_path' => $exception->getFile(),
			'lineno'   => (int) $exception->getLine(),
			'in_app'   => true,
		);

		self::send_event(
			array(
				'level'     => 'error',
				'exception' => array(
					'values' => array(
						array(
							'type'       => get_class( $exception ),
							'value'      => $exception->getMessage(),
							'stacktrace' => array( 'frames' => $frames ),
						),
					),
				),
				'tags'      => $tags,
				'extra'     => $extra,
			)
		);
	}

	/**
	 * Capture an error or warning message from the plugin.
	 *
	 * @param string $message Message text (must not contain PII or secrets).
	 * @param string $level   Sentry level ('warning', 'error', 'fatal').
	 * @param array  $tags    Optional key-value tags.
	 * @param array  $extra   Optional extra metadata.
	 */
	public static function capture_message( $message, $level = 'error', $tags = array(), $extra = array() ) {
		if ( ! self::is_enabled() ) {
			return;
		}

		self::send_event(
			array(
				'level'   => $level,
				'message' => array( 'formatted' => (string) $message ),
				'tags'    => $tags,
				'extra'   => $extra,
			)
		);
	}

	/**
	 * Convert ExcimerLog to Sentry profile payload when Excimer is installed.
	 */
	private static function build_excimer_profile( $excimer_log, $tx, $tx_event_id, $env, $release ) {
		if ( ! $excimer_log || ! is_iterable( $excimer_log ) ) {
			return null;
		}

		$frames    = array();
		$frame_map = array();
		$stacks    = array();
		$samples   = array();

		foreach ( $excimer_log as $entry ) {
			$trace = $entry->getTrace();
			if ( empty( $trace ) ) {
				continue;
			}
			$stack_indices = array();
			foreach ( $trace as $frame ) {
				$file = isset( $frame['file'] ) ? (string) $frame['file'] : '<internal>';
				$func = isset( $frame['function'] ) ? (string) $frame['function'] : '<anonymous>';
				$line = isset( $frame['line'] ) ? (int) $frame['line'] : 0;
				$key  = $file . '|' . $func . '|' . $line;
				if ( ! isset( $frame_map[ $key ] ) ) {
					$frame_map[ $key ] = count( $frames );
					$frames[]          = array(
						'filename' => basename( $file ),
						'abs_path' => $file,
						'function' => $func,
						'lineno'   => $line,
						'in_app'   => defined( 'VEEZDELIVERY_PLUGIN_DIR' ) && false !== strpos( wp_normalize_path( $file ), wp_normalize_path( VEEZDELIVERY_PLUGIN_DIR ) ),
					);
				}
				$stack_indices[] = $frame_map[ $key ];
			}
			$stack_id  = count( $stacks );
			$stacks[]  = $stack_indices;
			$samples[] = array(
				'elapsed_since_start_ns' => (string) (int) ( $entry->getTimestamp() * 1e9 ),
				'stack_id'               => $stack_id,
				'thread_id'              => '0',
			);
		}

		if ( empty( $samples ) ) {
			return null;
		}

		return array(
			'event_id'    => self::generate_id( 16 ),
			'version'     => '1',
			'platform'    => 'php',
			'environment' => $env,
			'release'     => $release,
			'timestamp'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'os'          => array( 'name' => PHP_OS_FAMILY, 'version' => php_uname( 'r' ) ),
			'runtime'     => array( 'name' => 'php', 'version' => PHP_VERSION ),
			'transaction' => array(
				'id'               => $tx_event_id,
				'name'             => $tx['name'],
				'trace_id'         => $tx['trace_id'],
				'active_thread_id' => '0',
			),
			'profile'     => array(
				'frames'          => $frames,
				'stacks'          => $stacks,
				'samples'         => $samples,
				'thread_metadata' => array( '0' => array( 'name' => 'main' ) ),
			),
		);
	}

	private static function format_attributes( $attrs ) {
		$formatted = array();
		foreach ( $attrs as $k => $v ) {
			if ( null === $v ) {
				continue;
			}
			if ( is_bool( $v ) ) {
				$formatted[ $k ] = array( 'value' => $v, 'type' => 'boolean' );
			} elseif ( is_int( $v ) ) {
				$formatted[ $k ] = array( 'value' => $v, 'type' => 'integer' );
			} elseif ( is_float( $v ) ) {
				$formatted[ $k ] = array( 'value' => $v, 'type' => 'double' );
			} else {
				$formatted[ $k ] = array( 'value' => (string) $v, 'type' => 'string' );
			}
		}
		return $formatted;
	}

	private static function get_environment() {
		$settings = get_option( 'woocommerce_veezdelivery_integration_settings', array() );
		return ( isset( $settings['test_mode'] ) && 'yes' === $settings['test_mode'] ) ? 'sandbox' : 'production';
	}

	private static function get_release() {
		return 'veezdelivery-woocommerce@' . ( defined( 'VEEZDELIVERY_VERSION' ) ? VEEZDELIVERY_VERSION : '2.3.2' );
	}

	private static function get_sdk_meta() {
		return array(
			'name'    => 'veezdelivery.wp.sentry',
			'version' => defined( 'VEEZDELIVERY_VERSION' ) ? VEEZDELIVERY_VERSION : '2.3.2',
		);
	}

	private static function get_base_tags() {
		return array(
			'plugin_version' => defined( 'VEEZDELIVERY_VERSION' ) ? VEEZDELIVERY_VERSION : 'unknown',
			'php_version'    => PHP_VERSION,
			'wp_version'     => function_exists( 'get_bloginfo' ) ? get_bloginfo( 'version' ) : 'unknown',
			'wc_version'     => defined( 'WC_VERSION' ) ? WC_VERSION : 'unknown',
		);
	}

	/**
	 * Send a standard Sentry error event envelope.
	 */
	private static function send_event( $payload ) {
		$event_id = self::generate_id( 16 );
		$event    = array_merge(
			array(
				'event_id'    => $event_id,
				'timestamp'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'platform'    => 'php',
				'environment' => self::get_environment(),
				'release'     => self::get_release(),
				'sdk'         => self::get_sdk_meta(),
			),
			$payload
		);

		$event['tags'] = array_merge( self::get_base_tags(), isset( $payload['tags'] ) && is_array( $payload['tags'] ) ? $payload['tags'] : array() );

		self::send_envelope(
			array(
				array(
					'header' => array( 'type' => 'event' ),
					'body'   => $event,
				),
			),
			$event_id
		);
	}

	/**
	 * Transmit a multi-item Sentry Envelope via non-blocking WordPress HTTP API.
	 *
	 * @param array       $items    List of ['header' => array, 'body' => array].
	 * @param string|null $event_id Optional event_id for envelope header.
	 * @param string|null $trace_id Optional trace_id for DSC.
	 */
	private static function send_envelope( $items, $event_id = null, $trace_id = null ) {
		$dsn    = defined( 'VEEZDELIVERY_SENTRY_DSN' ) ? VEEZDELIVERY_SENTRY_DSN : self::DEFAULT_DSN;
		$parsed = wp_parse_url( $dsn );
		if ( empty( $parsed['host'] ) || empty( $parsed['user'] ) || empty( $parsed['path'] ) ) {
			return;
		}

		$project_id = ltrim( $parsed['path'], '/' );
		$scheme     = ! empty( $parsed['scheme'] ) ? $parsed['scheme'] : 'https';
		$endpoint   = sprintf( '%s://%s/api/%s/envelope/', $scheme, $parsed['host'], $project_id );

		$env_header = array(
			'dsn'     => $dsn,
			'sent_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'sdk'     => self::get_sdk_meta(),
		);
		if ( ! empty( $event_id ) ) {
			$env_header['event_id'] = $event_id;
		}
		if ( ! empty( $trace_id ) ) {
			$env_header['trace'] = array(
				'trace_id'    => $trace_id,
				'public_key'  => $parsed['user'],
				'release'     => self::get_release(),
				'environment' => self::get_environment(),
			);
		}

		$lines = array( wp_json_encode( $env_header ) );
		foreach ( $items as $item ) {
			$lines[] = wp_json_encode( $item['header'] );
			$lines[] = wp_json_encode( $item['body'] );
		}

		wp_remote_post(
			$endpoint,
			array(
				'timeout'   => 2,
				'blocking'  => false,
				'sslverify' => true,
				'headers'   => array(
					'Content-Type'  => 'application/x-sentry-envelope',
					'X-Sentry-Auth' => sprintf( 'Sentry sentry_version=7, sentry_key=%s, sentry_client=veezdelivery-wp/%s', $parsed['user'], defined( 'VEEZDELIVERY_VERSION' ) ? VEEZDELIVERY_VERSION : '2.3.2' ),
				),
				'body'      => implode( "\n", $lines ),
			)
		);
	}
}
