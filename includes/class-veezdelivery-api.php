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

    /**
     * Hardcoded base API URL.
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
        $integration_settings = get_option( 'woocommerce_veezdelivery_integration_settings', array() );
        
        $is_test_mode = isset( $integration_settings['test_mode'] ) && $integration_settings['test_mode'] === 'yes';
        
        $api_key = '';
        if ( $is_test_mode ) {
            $api_key = isset( $integration_settings['test_api_key'] ) ? trim( $integration_settings['test_api_key'] ) : '';
        } else {
            $api_key = isset( $integration_settings['api_key'] ) ? trim( $integration_settings['api_key'] ) : '';
        }

        // If the main key is still in the shipping method settings, fetch it as fallback
        if ( empty( $api_key ) ) {
            $shipping_settings = get_option( 'woocommerce_veezdelivery_shipping_settings', array() );
            if ( $is_test_mode ) {
                $api_key = isset( $shipping_settings['test_api_key'] ) ? trim( $shipping_settings['test_api_key'] ) : '';
            } else {
                $api_key = isset( $shipping_settings['api_key'] ) ? trim( $shipping_settings['api_key'] ) : '';
            }
        }

        if ( empty( $api_key ) ) {
            return new WP_Error( 'missing_api_key', __( 'No se ha configurado la API Key. Por favor verifica los ajustes de integración de VeezDelivery.', 'veezdelivery-shipping-for-woocommerce' ) );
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

        if ( $is_test_mode ) {
            $headers['X-Test-Mode'] = 'true';
            $body['test_mode'] = true;
        }

        $args = array(
            'method'      => $method,
            'headers'     => $headers,
            'timeout'     => 15,
            'redirection' => 5,
            'httpversion' => '1.0',
            'blocking'    => true,
            'sslverify'   => true,
        );

        if ( ! empty( $body ) && in_array( $method, array( 'POST', 'PUT', 'PATCH' ), true ) ) {
            $args['body'] = wp_json_encode( $body );
        }

        $this->log( sprintf( 'Sending %s request to URL: %s. Payload: %s', $method, $url, wp_json_encode( $body ) ), 'debug' );

        $response = wp_remote_request( $url, $args );

        if ( is_wp_error( $response ) ) {
            $this->log( 'HTTP Request failed: ' . $response->get_error_message(), 'error' );
            if ( class_exists( 'VeezDelivery_Sentry' ) ) {
                $tx_tags = array(
                    'endpoint'  => $endpoint,
                    'method'    => $method,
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

        $response_code = wp_remote_retrieve_response_code( $response );
        $response_body = wp_remote_retrieve_body( $response );

        $this->log( sprintf( 'Received HTTP Response %d. Body: %s', $response_code, $response_body ), 'debug' );

        if ( $response_code < 200 || $response_code >= 300 ) {
            $error_data = json_decode( $response_body, true );
            $error_msg  = isset( $error_data['error']['message'] ) ? $error_data['error']['message'] : __( 'Error en el servidor de VeezDelivery.', 'veezdelivery-shipping-for-woocommerce' );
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
}
