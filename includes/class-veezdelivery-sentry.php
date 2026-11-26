<?php
/**
 * VeezDelivery Lightweight Isolated Sentry Reporter (Zero Dependencies)
 *
 * Sends errors belonging exclusively to this plugin to Sentry using WordPress HTTP API
 * without registering global handlers that could capture third-party plugin errors.
 * Opt-in only (WordPress.org compliant, no PII sent).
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
	 * Send a Sentry envelope via non-blocking WordPress HTTP API.
	 *
	 * @param array $payload Event payload.
	 */
	private static function send_event( $payload ) {
		$dsn    = defined( 'VEEZDELIVERY_SENTRY_DSN' ) ? VEEZDELIVERY_SENTRY_DSN : self::DEFAULT_DSN;
		$parsed = wp_parse_url( $dsn );
		if ( empty( $parsed['host'] ) || empty( $parsed['user'] ) || empty( $parsed['path'] ) ) {
			return;
		}

		$project_id = ltrim( $parsed['path'], '/' );
		$scheme     = ! empty( $parsed['scheme'] ) ? $parsed['scheme'] : 'https';
		$endpoint   = sprintf( '%s://%s/api/%s/envelope/', $scheme, $parsed['host'], $project_id );

		$event_id = str_replace( '-', '', wp_generate_uuid4() );
		$settings = get_option( 'woocommerce_veezdelivery_integration_settings', array() );
		$env      = ( isset( $settings['test_mode'] ) && 'yes' === $settings['test_mode'] ) ? 'sandbox' : 'production';

		$base_tags = array(
			'plugin_version' => defined( 'VEEZDELIVERY_VERSION' ) ? VEEZDELIVERY_VERSION : 'unknown',
			'php_version'    => PHP_VERSION,
			'wp_version'     => get_bloginfo( 'version' ),
			'wc_version'     => defined( 'WC_VERSION' ) ? WC_VERSION : 'unknown',
		);

		$event = array_merge(
			array(
				'event_id'    => $event_id,
				'timestamp'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'platform'    => 'php',
				'environment' => $env,
				'release'     => 'veezdelivery-woocommerce@' . ( defined( 'VEEZDELIVERY_VERSION' ) ? VEEZDELIVERY_VERSION : '0.0.0' ),
				'sdk'         => array(
					'name'    => 'veezdelivery.wp.sentry',
					'version' => defined( 'VEEZDELIVERY_VERSION' ) ? VEEZDELIVERY_VERSION : '2.1.0',
				),
			),
			$payload
		);

		$event['tags'] = array_merge( $base_tags, isset( $payload['tags'] ) && is_array( $payload['tags'] ) ? $payload['tags'] : array() );

		$envelope_header = wp_json_encode(
			array(
				'event_id' => $event_id,
				'dsn'      => $dsn,
			)
		);
		$item_header     = wp_json_encode( array( 'type' => 'event' ) );
		$item_body       = wp_json_encode( $event );
		$envelope        = $envelope_header . "\n" . $item_header . "\n" . $item_body;

		wp_remote_post(
			$endpoint,
			array(
				'timeout'   => 2,
				'blocking'  => false,
				'sslverify' => true,
				'headers'   => array(
					'Content-Type'  => 'application/x-sentry-envelope',
					'X-Sentry-Auth' => sprintf( 'Sentry sentry_version=7, sentry_key=%s, sentry_client=veezdelivery-wp/2.1.0', $parsed['user'] ),
				),
				'body'      => $envelope,
			)
		);
	}
}
