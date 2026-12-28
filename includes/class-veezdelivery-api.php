<?php
/**
 * VeezDelivery API Client
 *
 * @package VeezDelivery_Shipping
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

class VeezDelivery_API {
    use VeezDelivery_API_Recipients_Trait;

    /**
     * Base API URL (overridable via `veezdelivery_api_base_url` filter).
     *
     * @var string
     */
    private $api_url = 'https://api.veez.cl/api/v1';

    /**
     * Instance of WC_Logger.
     *
     * @var WC_Logger
     */
    private $logger;

    /**
     * Constructor.
     */
    public function __construct() {
        $this->logger = class_exists( 'WC_Logger' ) ? wc_get_logger() : null;
        if ( function_exists( 'apply_filters' ) ) {
            $filtered = apply_filters( 'veezdelivery_api_base_url', $this->api_url );
            if ( is_string( $filtered ) && '' !== trim( $filtered ) ) {
                $this->api_url = rtrim( trim( $filtered ), '/' );
            }
        }
    }

    /**
     * Redacta secretos antes de registrar trazas en wp_options o WC_Logger.
     *
     * @param mixed $data Payload a sanitizar.
     * @return mixed
     */
    private function redact_sensitive_payload( $data ) {
        if ( ! is_array( $data ) ) {
            return $data;
        }
        $sensitive = array( 'api_secret', 'api_key', 'test_api_key', 'authorization', 'password', 'secret' );
        $clean     = array();
        foreach ( $data as $k => $v ) {
            if ( in_array( strtolower( (string) $k ), $sensitive, true ) ) {
                $clean[ $k ] = '[REDACTED]';
            } elseif ( is_array( $v ) ) {
                $clean[ $k ] = $this->redact_sensitive_payload( $v );
            } else {
                $clean[ $k ] = $v;
            }
        }
        return $clean;
    }

    /**
     * Log debug or error messages.
     *
     * @param string $message Log message.
     * @param string $level   Log level ('debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency').
     */
    public function log( $message, $level = 'info' ) {
        if ( $this->logger ) {
            $context = array( 'source' => 'veezdelivery-api' );
            $this->logger->log( $level, $message, $context );
        }

        // Also save to a rolling option array for easy viewing in the admin panel
        $logs = get_option( 'veezdelivery_system_logs', array() );
        if ( ! is_array( $logs ) ) {
            $logs = array();
        }

        // Add new log entry
        $logs[] = array(
            'timestamp' => current_time( 'mysql' ),
            'level'     => $level,
            'message'   => $message,
        );

        // Keep only the last 100 entries to prevent option bloat
        if ( count( $logs ) > 100 ) {
            $logs = array_slice( $logs, -100 );
        }

        update_option( 'veezdelivery_system_logs', $logs, false );
    }

    /**
     * Send a request to VeezDelivery Core API.
     *
     * @param string $endpoint End point path (e.g. 'woocommerce/shipping-quote').
     * @param string $method   HTTP method ('GET', 'POST', etc.).
     * @param array  $body     Request body data.
     * @return array|WP_Error  Decoded JSON response or WP_Error.
     */
    public function request( $endpoint, $method = 'POST', $body = array() ) {
        $creds        = self::get_active_credentials();
        $is_test_mode = $creds['is_test_mode'];
        $api_key      = $creds['api_key'];
        $api_secret   = $creds['api_secret'];

        if ( empty( $api_key ) ) {
            return new WP_Error( 'missing_api_key', __( 'No se ha configurado la API Key. Por favor verifica los ajustes de integración de VeezDelivery.', 'veezdelivery-shipping-for-woocommerce' ) );
        }
        if ( 0 === strpos( $api_key, 'vz_acc_' ) && empty( $api_secret ) ) {
            return new WP_Error( 'missing_api_secret', __( 'Las claves globales vz_acc_... requieren configurar la Clave Secreta (API Secret) de esta conexión.', 'veezdelivery-shipping-for-woocommerce' ) );
        }

        $url = rtrim( $this->api_url, '/' ) . '/' . ltrim( $endpoint, '/' );

        $site_url       = function_exists( 'home_url' ) ? home_url() : '';
        $plugin_version = defined( 'VEEZDELIVERY_WC_VERSION' ) ? VEEZDELIVERY_WC_VERSION : ( defined( 'VEEZDELIVERY_VERSION' ) ? VEEZDELIVERY_VERSION : '' );

        $sentry_tx = class_exists( 'VeezDelivery_Sentry' )
            ? VeezDelivery_Sentry::start_transaction( sprintf( '%s %s', strtoupper( $method ), ltrim( $endpoint, '/' ) ), 'http.client' )
            : null;

        $headers = array(
            'Content-Type'  => 'application/json',
            'Authorization' => 'Bearer ' . $api_key,
            'X-API-Key'     => $api_key,
            'X-Platform'    => 'woocommerce',
        );

        if ( ! empty( $sentry_tx['sentry_trace'] ) ) {
            $headers['sentry-trace'] = $sentry_tx['sentry_trace'];
        }
        if ( ! empty( $site_url ) ) {
            $headers['X-Store-Url'] = $site_url;
        }
        if ( ! empty( $plugin_version ) ) {
            $headers['X-Plugin-Version'] = $plugin_version;
        }

        if ( ! empty( $api_secret ) ) {
            $headers['X-API-Secret'] = $api_secret;
        }

        if ( $is_test_mode ) {
            $headers['X-Test-Mode'] = 'true';
            if ( in_array( $method, array( 'POST', 'PUT', 'PATCH' ), true ) ) {
                $body['test_mode'] = true;
            }
        }

        $method_upper = strtoupper( (string) $method );

        $args = array(
            'method'      => $method_upper,
            'headers'     => $headers,
            'timeout'     => 15,
            'redirection' => 5,
            'httpversion' => '1.1',
            'blocking'    => true,
            'sslverify'   => true,
        );

        if ( ! empty( $body ) && in_array( $method_upper, array( 'POST', 'PUT', 'PATCH' ), true ) ) {
            $args['body'] = wp_json_encode( $body );
        }

        $this->log( sprintf( 'Sending %s request to URL: %s. Payload: %s', $method_upper, $url, wp_json_encode( $this->redact_sensitive_payload( $body ) ) ), 'debug' );

        $max_attempts = ( 'GET' === $method_upper ) ? 2 : 1;
        $response     = null;
        $response_code = 0;
        $response_body = '';

        for ( $attempt = 1; $attempt <= $max_attempts; $attempt++ ) {
            $response = wp_remote_request( $url, $args );

            if ( is_wp_error( $response ) ) {
                break;
            }

            $response_code = (int) wp_remote_retrieve_response_code( $response );
            $response_body = (string) wp_remote_retrieve_body( $response );

            if ( $attempt < $max_attempts && in_array( $response_code, array( 500, 502, 503, 504 ), true ) ) {
                $decoded_retry = json_decode( $response_body, true );
                $has_domain_error = is_array( $decoded_retry ) && isset( $decoded_retry['error']['code'] );
                if ( ! $has_domain_error ) {
                    $this->log( sprintf( 'Transient HTTP %d on GET %s (attempt %d/%d); retrying once...', $response_code, $endpoint, $attempt, $max_attempts ), 'warning' );
                    usleep( 350000 );
                    continue;
                }
            }

            break;
        }

        if ( is_wp_error( $response ) ) {
            $this->log( 'HTTP Request failed: ' . $response->get_error_message(), 'error' );
            if ( class_exists( 'VeezDelivery_Sentry' ) ) {
                $tx_tags = array(
                    'endpoint'  => $endpoint,
                    'method'    => $method_upper,
                    'test_mode' => $is_test_mode ? 'true' : 'false',
                );
                VeezDelivery_Sentry::capture_message(
                    'WooCommerce API request failed: ' . $response->get_error_message(),
                    'error',
                    $tx_tags
                );
                VeezDelivery_Sentry::capture_log(
                    'error',
                    'WooCommerce API request failed: ' . $response->get_error_message(),
                    $tx_tags,
                    $sentry_tx ? $sentry_tx['trace_id'] : null
                );
                VeezDelivery_Sentry::finish_transaction( $sentry_tx, 'internal_error', $tx_tags );
            }
            return $response;
        }

        $this->log( sprintf( 'Received HTTP Response %d. Body: %s', $response_code, $response_body ), 'debug' );

        if ( $response_code < 200 || $response_code >= 300 ) {
            $error_data = json_decode( $response_body, true );
            if ( is_array( $error_data ) && ! empty( $error_data['error']['message'] ) ) {
                $error_msg = (string) $error_data['error']['message'];
            } elseif ( is_array( $error_data ) && ! empty( $error_data['message'] ) ) {
                $error_msg = (string) $error_data['message'];
            } else {
                $error_msg = __( 'Error en el servidor de VeezDelivery.', 'veezdelivery-shipping-for-woocommerce' );
            }
            if ( class_exists( 'VeezDelivery_Sentry' ) ) {
                $err_tags = array(
                    'endpoint'    => $endpoint,
                    'method'      => $method,
                    'http_status' => (string) $response_code,
                    'test_mode'   => $is_test_mode ? 'true' : 'false',
                );
                if ( $response_code >= 500 ) {
                    VeezDelivery_Sentry::capture_message(
                        sprintf( 'WooCommerce API HTTP %d on %s: %s', $response_code, $endpoint, $error_msg ),
                        'error',
                        $err_tags
                    );
                }
                VeezDelivery_Sentry::capture_log(
                    $response_code >= 500 ? 'error' : 'warn',
                    sprintf( 'WooCommerce API HTTP %d on %s: %s', $response_code, $endpoint, $error_msg ),
                    $err_tags,
                    $sentry_tx ? $sentry_tx['trace_id'] : null
                );
                VeezDelivery_Sentry::finish_transaction( $sentry_tx, $response_code >= 500 ? 'internal_error' : 'invalid_argument', $err_tags );
            }
            return new WP_Error( 'api_error', $error_msg, array( 'status' => $response_code ) );
        }

        $data = json_decode( $response_body, true );
        if ( json_last_error() !== JSON_ERROR_NONE ) {
            if ( class_exists( 'VeezDelivery_Sentry' ) ) {
                $json_tags = array(
                    'endpoint'    => $endpoint,
                    'method'      => $method,
                    'http_status' => (string) $response_code,
                );
                VeezDelivery_Sentry::capture_message(
                    sprintf( 'Invalid JSON response on %s: %s', $endpoint, json_last_error_msg() ),
                    'error',
                    $json_tags
                );
                VeezDelivery_Sentry::finish_transaction( $sentry_tx, 'data_loss', $json_tags );
            }
            return new WP_Error( 'invalid_json', __( 'Respuesta JSON inválida de la API de VeezDelivery.', 'veezdelivery-shipping-for-woocommerce' ) );
        }

        if ( class_exists( 'VeezDelivery_Sentry' ) && $sentry_tx ) {
            $ok_tags = array(
                'endpoint'    => $endpoint,
                'method'      => $method,
                'http_status' => (string) $response_code,
                'test_mode'   => $is_test_mode ? 'true' : 'false',
            );
            VeezDelivery_Sentry::capture_log(
                'info',
                sprintf( 'WooCommerce API %s %s -> HTTP %d', $method, $endpoint, $response_code ),
                $ok_tags,
                $sentry_tx['trace_id']
            );
            VeezDelivery_Sentry::finish_transaction( $sentry_tx, 'ok', $ok_tags );
        }

        return $data;
    }

    /**
     * Fetch shipping rates quote.
     *
     * @param array $quote_data Quote arguments.
     * @return array|WP_Error
     */
    public function get_shipping_quote( $quote_data ) {
        return $this->request( 'woocommerce/shipping-quote', 'POST', $quote_data );
    }

    /**
     * Dispatch booking order.
     *
     * @param array $order_data Order details.
     * @return array|WP_Error
     */
    public function create_dispatch_order( $order_data ) {
        return $this->request( 'woocommerce/order-webhook', 'POST', $order_data );
    }

    /**
     * Get real-time order status.
     *
     * @param string $order_or_booking_id WooCommerce order ID or VeezDelivery booking ID.
     * @return array|WP_Error
     */
    public function get_order_status( $order_or_booking_id ) {
        return $this->request( 'woocommerce/order-status', 'POST', array( 'order_id' => $order_or_booking_id ) );
    }

    /**
     * Fetch registered warehouses for the merchant.
     *
     * @return array|WP_Error
     */
    public function get_warehouses() {
        return $this->request( 'woocommerce/warehouses', 'GET' );
    }

    /**
     * Register and auto-activate this WordPress/WooCommerce hosting as an independent connection.
     *
     * @return array|WP_Error
     */
    public function activate_connection() {
        $site_url       = function_exists( 'home_url' ) ? home_url() : '';
        $site_name      = function_exists( 'get_bloginfo' ) ? get_bloginfo( 'name' ) : '';
        $plugin_version = defined( 'VEEZDELIVERY_VERSION' ) ? VEEZDELIVERY_VERSION : '';

        $payload = array(
            'site_url'       => $site_url,
            'platform'       => 'woocommerce',
            'plugin_version' => $plugin_version,
        );
        if ( ! empty( $site_name ) ) {
            $payload['name'] = substr( sanitize_text_field( $site_name ), 0, 120 );
        }

        return $this->request( 'merchants/connections/activate', 'POST', $payload );
    }

    /**
     * Fetch active platform vehicle types (cartypes).
     *
     * @return array|WP_Error
     */
    public function get_cartypes() {
        return $this->request( 'woocommerce/cartypes', 'GET' );
    }

    /**
     * Retrieve the currently active API credentials and deterministic fingerprint.
     *
     * Supports the unified global key model (vz_acc_... + vz_sec_live_.../vz_sec_test_...)
     * as well as legacy keys (vz_live_.../vz_test_...).
     *
     * @return array{is_test_mode: bool, api_key: string, api_secret: string, fingerprint: string}
     */
    public static function get_active_credentials() {
        $integration_settings = get_option( 'woocommerce_veezdelivery_integration_settings', array() );
        if ( ! is_array( $integration_settings ) ) {
            $integration_settings = array();
        }

        $is_test_mode = isset( $integration_settings['test_mode'] ) && 'yes' === $integration_settings['test_mode'];
        $api_secret   = isset( $integration_settings['api_secret'] ) ? trim( (string) $integration_settings['api_secret'] ) : '';

        if ( $is_test_mode ) {
            $api_key = isset( $integration_settings['test_api_key'] ) ? trim( (string) $integration_settings['test_api_key'] ) : '';
            if ( empty( $api_key ) ) {
                $primary_key = isset( $integration_settings['api_key'] ) ? trim( (string) $integration_settings['api_key'] ) : '';
                if ( ! empty( $primary_key ) && ( 0 === strpos( $primary_key, 'vz_acc_' ) || 0 === strpos( $api_secret, 'vz_sec_test_' ) ) ) {
                    $api_key = $primary_key;
                }
            }
        } else {
            $api_key = isset( $integration_settings['api_key'] ) ? trim( (string) $integration_settings['api_key'] ) : '';
        }

        // Legacy fallback to shipping method settings if not present in integration settings.
        if ( empty( $api_key ) ) {
            $shipping_settings = get_option( 'woocommerce_veezdelivery_shipping_settings', array() );
            if ( is_array( $shipping_settings ) ) {
                if ( $is_test_mode ) {
                    $api_key = isset( $shipping_settings['test_api_key'] ) ? trim( (string) $shipping_settings['test_api_key'] ) : '';
                    if ( empty( $api_key ) ) {
                        $legacy_primary = isset( $shipping_settings['api_key'] ) ? trim( (string) $shipping_settings['api_key'] ) : '';
                        if ( ! empty( $legacy_primary ) && ( 0 === strpos( $legacy_primary, 'vz_acc_' ) || 0 === strpos( $api_secret, 'vz_sec_test_' ) ) ) {
                            $api_key = $legacy_primary;
                        }
                    }
                } else {
                    $api_key = isset( $shipping_settings['api_key'] ) ? trim( (string) $shipping_settings['api_key'] ) : '';
                }
            }
        }

        $fingerprint = empty( $api_key )
            ? ''
            : hash( 'sha256', ( $is_test_mode ? 'test:' : 'live:' ) . $api_key . ':' . $api_secret );

        return array(
            'is_test_mode' => $is_test_mode,
            'api_key'      => $api_key,
            'api_secret'   => $api_secret,
            'fingerprint'  => $fingerprint,
        );
    }

    /**
     * Ensure cached warehouses, cartypes, and shipping zone assignments belong to the active API Key.
     *
     * Handles both:
     * - Switching API keys or Live/Sandbox mode (full purge of caches + zone warehouses).
     * - Upgrading from older versions without a stored fingerprint (reconciles against API and
     *   only clears zone warehouses that no longer exist on the active account).
     *
     * @return bool True if account context changed and caches were invalidated, false otherwise.
     */
    public static function ensure_account_context_fresh() {
        static $checked_this_request = false;
        if ( $checked_this_request ) {
            return false;
        }
        $checked_this_request = true;

        $creds      = self::get_active_credentials();
        $current_fp = $creds['fingerprint'];
        $stored_fp  = get_option( 'veezdelivery_api_key_fingerprint', false );

        if ( false !== $stored_fp && (string) $stored_fp === $current_fp ) {
            return false;
        }

        // First-time upgrade from a version without fingerprint tracking:
        // Do not blindly wipe valid zones; reconcile against live API instead.
        if ( false === $stored_fp ) {
            if ( empty( $current_fp ) ) {
                self::purge_account_caches_and_zones( true );
                update_option( 'veezdelivery_api_key_fingerprint', '', false );
                return true;
            }

            delete_transient( 'veezdelivery_warehouses_cache' );
            delete_transient( 'veezdelivery_cartypes_cache' );
            $sync = self::sync_warehouses_and_cartypes( true );

            if ( ! empty( $sync['success'] ) ) {
                $valid_ids = array();
                foreach ( $sync['warehouses'] as $wh ) {
                    if ( is_array( $wh ) && isset( $wh['id'] ) ) {
                        $valid_ids[] = strval( $wh['id'] );
                    }
                }
                self::prune_invalid_zone_warehouses( $valid_ids );
                update_option( 'veezdelivery_api_key_fingerprint', $current_fp, false );
                return true;
            }

            // If API was temporarily unreachable during upgrade, still record fingerprint on next successful sync.
            return false;
        }

        // Fingerprint explicitly changed (new API key, cleared key, or switched Live <-> Sandbox).
        self::purge_account_caches_and_zones( true );
        update_option( 'veezdelivery_api_key_fingerprint', $current_fp, false );

        if ( ! empty( $current_fp ) ) {
            self::sync_warehouses_and_cartypes( true );
        }

        return true;
    }

    /**
     * Purge global warehouse/cartype caches and optionally reset warehouse selections across all shipping zones.
     *
     * @param bool $reset_zone_warehouses Whether to clear warehouse assignments in WooCommerce shipping zones.
     * @return int Number of shipping zone instances whose warehouse assignment was cleared.
     */
    public static function purge_account_caches_and_zones( $reset_zone_warehouses = true ) {
        global $wpdb;

        delete_option( 'veezdelivery_warehouses_list' );
        delete_transient( 'veezdelivery_warehouses_cache' );
        delete_option( 'veezdelivery_cartypes_list' );
        delete_transient( 'veezdelivery_cartypes_cache' );
        delete_option( 'veezdelivery_connection_status' );

        if ( isset( $wpdb ) && is_object( $wpdb ) ) {
            // Delete all cached selected warehouse snapshots.
            $like_selected = $wpdb->esc_like( 'veezdelivery_selected_warehouse_' ) . '%';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk cleanup of dynamic plugin option keys on API key change.
            $wpdb->query(
                $wpdb->prepare(
                    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                    $like_selected
                )
            );
        }

        $cleared_instances = 0;

        if ( $reset_zone_warehouses ) {
            $cleared_instances = self::clear_all_zone_warehouses();
        }

        return $cleared_instances;
    }

    /**
     * Clear warehouse assignments and snapshots across all VeezDelivery shipping zone instances
     * while preserving handling_fee, auto_dispatch, and allowed_cartypes.
     *
     * @return int Number of zone instances affected or existing that require reconfiguration.
     */
    public static function clear_all_zone_warehouses() {
        global $wpdb;

        $warehouse_fields = array(
            'warehouse_id',
            'warehouse_name',
            'warehouse_address',
            'warehouse_lat',
            'warehouse_lng',
            'prep_time_mins',
            'cutoff_time',
            'warehouse_snapshot',
        );

        $affected_count = 0;

        if ( isset( $wpdb ) && is_object( $wpdb ) ) {
            // 1. Delete per-instance standalone warehouse options.
            $instance_suffixes = array(
                '_warehouse_id',
                '_warehouse_name',
                '_warehouse_address',
                '_warehouse_lat',
                '_warehouse_lng',
                '_prep_time_mins',
                '_cutoff_time',
                '_warehouse_snapshot',
            );

            foreach ( $instance_suffixes as $suffix ) {
                $pattern = $wpdb->esc_like( 'veezdelivery_instance_' ) . '%' . $wpdb->esc_like( $suffix );
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk cleanup of per-instance warehouse options on API key change.
                $wpdb->query(
                    $wpdb->prepare(
                        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                        $pattern
                    )
                );
            }

            // 2. Clear warehouse keys inside woocommerce_veezdelivery_shipping_*_settings.
            $like_wc_inst = $wpdb->esc_like( 'woocommerce_veezdelivery_shipping_' ) . '%' . $wpdb->esc_like( '_settings' );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lookup of WooCommerce shipping instance settings options.
            $option_names = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
                    $like_wc_inst
                )
            );

            if ( is_array( $option_names ) ) {
                foreach ( $option_names as $opt_name ) {
                    $settings = get_option( $opt_name, array() );
                    if ( ! is_array( $settings ) ) {
                        continue;
                    }
                    $had_warehouse = ! empty( $settings['warehouse_id'] );
                    foreach ( $warehouse_fields as $field ) {
                        if ( 'warehouse_id' === $field || 'warehouse_name' === $field || 'warehouse_address' === $field || 'cutoff_time' === $field ) {
                            $settings[ $field ] = '';
                        } elseif ( 'warehouse_lat' === $field || 'warehouse_lng' === $field ) {
                            $settings[ $field ] = 0;
                        } else {
                            unset( $settings[ $field ] );
                        }
                    }
                    update_option( $opt_name, $settings );
                    if ( $had_warehouse ) {
                        $affected_count++;
                    }
                }
            }

            // 3. Check active shipping zone methods for veezdelivery_shipping.
            $zone_methods_table = $wpdb->prefix . 'woocommerce_shipping_zone_methods';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check existing WooCommerce shipping zone methods.
            $active_instances = (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$zone_methods_table} WHERE method_id = %s AND is_enabled = 1",
                    'veezdelivery_shipping'
                )
            );

            if ( $active_instances > 0 || $affected_count > 0 ) {
                update_option( 'veezdelivery_needs_warehouse_reconfig', 'yes', false );
                $affected_count = max( $affected_count, $active_instances );
            } else {
                delete_option( 'veezdelivery_needs_warehouse_reconfig' );
            }
        }

        // 4. Also clear warehouse keys from global fallback shipping settings.
        $global_settings = get_option( 'woocommerce_veezdelivery_shipping_settings', array() );
        if ( is_array( $global_settings ) && ! empty( $global_settings ) ) {
            foreach ( $warehouse_fields as $field ) {
                unset( $global_settings[ $field ] );
            }
            update_option( 'woocommerce_veezdelivery_shipping_settings', $global_settings );
        }

        return $affected_count;
    }

    /**
     * Prune only zone warehouse assignments whose warehouse_id is not in the given valid IDs list.
     * Used when upgrading from plugin versions prior to fingerprint tracking.
     *
     * @param array $valid_warehouse_ids List of valid warehouse ID strings for the active account.
     * @return void
     */
    public static function prune_invalid_zone_warehouses( $valid_warehouse_ids ) {
        global $wpdb;

        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return;
        }

        $valid_map = array_flip( array_map( 'strval', (array) $valid_warehouse_ids ) );

        $like_id = $wpdb->esc_like( 'veezdelivery_instance_' ) . '%' . $wpdb->esc_like( '_warehouse_id' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time upgrade reconciliation of zone warehouses.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
                $like_id
            ),
            ARRAY_A
        );

        $invalid_found = false;
        if ( is_array( $rows ) ) {
            foreach ( $rows as $row ) {
                $wh_id = trim( (string) $row['option_value'] );
                if ( '' !== $wh_id && ! isset( $valid_map[ $wh_id ] ) ) {
                    if ( preg_match( '/^veezdelivery_instance_(\d+)_warehouse_id$/', $row['option_name'], $m ) ) {
                        $instance_id = absint( $m[1] );
                        self::clear_single_zone_warehouse( $instance_id );
                        $invalid_found = true;
                    }
                }
            }
        }

        if ( $invalid_found ) {
            update_option( 'veezdelivery_needs_warehouse_reconfig', 'yes', false );
        }
    }

    /**
     * Clear warehouse fields for a single shipping zone instance.
     *
     * @param int $instance_id WooCommerce shipping zone instance ID.
     * @return void
     */
    public static function clear_single_zone_warehouse( $instance_id ) {
        $instance_id = absint( $instance_id );
        if ( ! $instance_id ) {
            return;
        }

        $suffixes = array(
            '_warehouse_id',
            '_warehouse_name',
            '_warehouse_address',
            '_warehouse_lat',
            '_warehouse_lng',
            '_prep_time_mins',
            '_cutoff_time',
            '_warehouse_snapshot',
        );
        foreach ( $suffixes as $suffix ) {
            delete_option( 'veezdelivery_instance_' . $instance_id . $suffix );
        }

        $opt_key  = 'woocommerce_veezdelivery_shipping_' . $instance_id . '_settings';
        $settings = get_option( $opt_key, array() );
        if ( is_array( $settings ) && ! empty( $settings ) ) {
            $settings['warehouse_id']      = '';
            $settings['warehouse_name']    = '';
            $settings['warehouse_address'] = '';
            $settings['warehouse_lat']     = 0;
            $settings['warehouse_lng']     = 0;
            $settings['cutoff_time']       = '';
            unset( $settings['prep_time_mins'], $settings['warehouse_snapshot'] );
            update_option( $opt_key, $settings );
        }
    }

    /**
     * Force-sync warehouses and cartypes from the VeezDelivery API for the active account.
     *
     * @param bool $force Clear transients before syncing.
     * @return array{success: bool, warehouses: array, count: int, error: string}
     */
    public static function sync_warehouses_and_cartypes( $force = true ) {
        if ( $force ) {
            delete_transient( 'veezdelivery_warehouses_cache' );
            delete_transient( 'veezdelivery_cartypes_cache' );
        }

        $api_client = new self();
        $result     = array(
            'success'    => false,
            'warehouses' => array(),
            'count'      => 0,
            'error'      => '',
        );

        $wh_response = $api_client->get_warehouses();
        if ( is_wp_error( $wh_response ) ) {
            $result['error'] = $wh_response->get_error_message();
        } elseif ( ! empty( $wh_response['success'] ) ) {
            $warehouses = isset( $wh_response['warehouses'] ) && is_array( $wh_response['warehouses'] )
                ? $wh_response['warehouses']
                : array();

            update_option( 'veezdelivery_warehouses_list', $warehouses, false );
            set_transient( 'veezdelivery_warehouses_cache', $warehouses, 12 * HOUR_IN_SECONDS );

            if ( ! empty( $wh_response['organization'] ) || ! empty( $wh_response['country_rules'] ) ) {
                $stored_org = get_option( 'veezdelivery_org_profile', array() );
                if ( ! is_array( $stored_org ) ) {
                    $stored_org = array();
                }
                if ( ! empty( $wh_response['organization'] ) && is_array( $wh_response['organization'] ) ) {
                    $stored_org = array_merge( $stored_org, $wh_response['organization'] );
                }
                if ( ! empty( $wh_response['country_rules'] ) && is_array( $wh_response['country_rules'] ) ) {
                    $stored_org['country_rules'] = $wh_response['country_rules'];
                }
                update_option( 'veezdelivery_org_profile', $stored_org, false );
                set_transient( 'veezdelivery_org_profile_cache', $stored_org, 6 * HOUR_IN_SECONDS );
            }

            $creds = self::get_active_credentials();
            update_option( 'veezdelivery_api_key_fingerprint', $creds['fingerprint'], false );

            $result['success']    = true;
            $result['warehouses'] = $warehouses;
            $result['count']      = count( $warehouses );
        } else {
            $result['error'] = isset( $wh_response['error'] ) ? (string) $wh_response['error'] : __( 'No se pudieron sincronizar las bodegas.', 'veezdelivery-shipping-for-woocommerce' );
        }

        // Refresh vehicle types in the same pass.
        $ct_response = $api_client->get_cartypes();
        if ( ! is_wp_error( $ct_response ) && ! empty( $ct_response['success'] ) ) {
            $cartypes = isset( $ct_response['cartypes'] ) && is_array( $ct_response['cartypes'] )
                ? $ct_response['cartypes']
                : array();
            update_option( 'veezdelivery_cartypes_list', $cartypes, false );
            set_transient( 'veezdelivery_cartypes_cache', $cartypes, 12 * HOUR_IN_SECONDS );
        }

        return $result;
    }

    /**
     * Dismiss the persistent warehouse reconfiguration notice once all enabled
     * VeezDelivery shipping zone instances have a warehouse selected.
     *
     * @return void
     */
    public static function refresh_reconfig_notice_flag() {
        if ( 'yes' !== get_option( 'veezdelivery_needs_warehouse_reconfig', 'no' ) ) {
            return;
        }

        global $wpdb;
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return;
        }

        $zone_methods_table = $wpdb->prefix . 'woocommerce_shipping_zone_methods';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify remaining unconfigured VeezDelivery zone instances.
        $instance_ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT instance_id FROM {$zone_methods_table} WHERE method_id = %s AND is_enabled = 1",
                'veezdelivery_shipping'
            )
        );

        if ( empty( $instance_ids ) ) {
            delete_option( 'veezdelivery_needs_warehouse_reconfig' );
            return;
        }

        foreach ( $instance_ids as $inst_id ) {
            $inst_id = absint( $inst_id );
            $wh_id   = trim( (string) get_option( 'veezdelivery_instance_' . $inst_id . '_warehouse_id', '' ) );
            if ( '' === $wh_id ) {
                $inst_settings = get_option( 'woocommerce_veezdelivery_shipping_' . $inst_id . '_settings', array() );
                $wh_id         = ( is_array( $inst_settings ) && ! empty( $inst_settings['warehouse_id'] ) ) ? trim( (string) $inst_settings['warehouse_id'] ) : '';
            }
            if ( '' === $wh_id ) {
                return; // Still at least one enabled zone without a warehouse.
            }
        }

        delete_option( 'veezdelivery_needs_warehouse_reconfig' );
    }
}
