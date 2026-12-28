<?php
/**
 * VeezDelivery REST API Webhook Controller (Bidirectional Sinc)
 *
 * @package VeezDelivery_Shipping
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

class VeezDelivery_Webhook {

    /**
     * Constructor.
     */
    public function __construct() {
        add_action( 'rest_api_init', array( $this, 'register_routes' ) );
    }

    /**
     * Register REST API routes.
     */
    public function register_routes() {
        register_rest_route( 'veezdelivery/v1', '/order-status', array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => array( $this, 'handle_status_update' ),
            'permission_callback' => array( $this, 'verify_webhook_permission' ),
        ) );
    }

    /**
     * Collect valid webhook secrets (never accepting a public global vz_acc_* key).
     *
     * @return string[]
     */
    private function collect_valid_secrets() {
        $integration_settings = get_option( 'woocommerce_veezdelivery_integration_settings', array() );
        if ( ! is_array( $integration_settings ) ) {
            return array();
        }
        $secrets    = array();
        $api_secret = isset( $integration_settings['api_secret'] ) ? trim( (string) $integration_settings['api_secret'] ) : '';
        $api_key    = isset( $integration_settings['api_key'] ) ? trim( (string) $integration_settings['api_key'] ) : '';
        $test_key   = isset( $integration_settings['test_api_key'] ) ? trim( (string) $integration_settings['test_api_key'] ) : '';

        if ( ! empty( $api_secret ) ) {
            $secrets[] = $api_secret;
        }
        if ( ! empty( $api_key ) && 0 !== strpos( $api_key, 'vz_acc_' ) ) {
            $secrets[] = $api_key;
        }
        if ( ! empty( $test_key ) && 0 !== strpos( $test_key, 'vz_acc_' ) ) {
            $secrets[] = $test_key;
        }
        return $secrets;
    }

    /**
     * Verify authenticity of webhook requests (fail-closed).
     * Priority 1: HMAC-SHA256 `X-Veez-Signature` header over raw JSON body.
     * Priority 2: Constant-time `Authorization: Bearer <secret>` fallback.
     *
     * @param WP_REST_Request $request Full details about the request.
     * @return bool
     */
    public function verify_webhook_permission( $request ) {
        $secrets = $this->collect_valid_secrets();
        if ( empty( $secrets ) ) {
            return false;
        }

        $sig_header = trim( (string) $request->get_header( 'X-Veez-Signature' ) );
        if ( '' !== $sig_header ) {
            $provided_sig = strtolower( (string) preg_replace( '/^sha256=/i', '', $sig_header ) );
            $raw_body     = (string) $request->get_body();
            foreach ( $secrets as $secret ) {
                $expected_sig = hash_hmac( 'sha256', $raw_body, $secret );
                if ( hash_equals( $expected_sig, $provided_sig ) ) {
                    return true;
                }
            }
            return false;
        }

        $auth_header = $request->get_header( 'Authorization' );
        if ( empty( $auth_header ) || ! preg_match( '/Bearer\s+(.*)$/i', $auth_header, $matches ) ) {
            return false;
        }

        $token = trim( $matches[1] );
        if ( '' === $token ) {
            return false;
        }

        foreach ( $secrets as $secret ) {
            if ( hash_equals( $secret, $token ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Handle order status updates from VeezDelivery.
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response
     */
    public function handle_status_update( $request ) {
        $params = $request->get_json_params();
        $api_client = new VeezDelivery_API();

        $api_client->log( 'Received webhook update: ' . wp_json_encode( $params ), 'info' );

        $raw_id = isset( $params['raw_order_id'] ) ? $params['raw_order_id'] : ( isset( $params['order_id'] ) ? $params['order_id'] : ( isset( $params['ecommerce_order_id'] ) ? $params['ecommerce_order_id'] : '' ) );
        $wc_order_id = 0;
        if ( is_numeric( $raw_id ) ) {
            $wc_order_id = absint( $raw_id );
        } elseif ( is_string( $raw_id ) && strpos( $raw_id, '_' ) !== false ) {
            $parts = explode( '_', $raw_id );
            $wc_order_id = absint( end( $parts ) );
        }

        $booking_id          = isset( $params['booking_id'] ) ? sanitize_text_field( $params['booking_id'] ) : '';
        $status              = isset( $params['status'] ) ? sanitize_text_field( $params['status'] ) : '';
        $substatus           = isset( $params['substatus'] ) ? sanitize_text_field( $params['substatus'] ) : '';
        $internal_status     = isset( $params['internal_status'] ) ? sanitize_text_field( $params['internal_status'] ) : '';
        $failure_reason_code = isset( $params['failure_reason_code'] ) ? sanitize_text_field( $params['failure_reason_code'] ) : '';
        $driver_name         = isset( $params['driver_name'] ) ? sanitize_text_field( $params['driver_name'] ) : '';
        $tracking_url        = isset( $params['tracking_url'] ) ? esc_url_raw( $params['tracking_url'] ) : '';
        $delivery_pin        = isset( $params['pin'] ) ? sanitize_text_field( $params['pin'] ) : ( isset( $params['otp'] ) ? sanitize_text_field( $params['otp'] ) : '' );
        $pickup_pin          = isset( $params['pickup_pin'] ) ? sanitize_text_field( $params['pickup_pin'] ) : '';
        $return_pin          = isset( $params['return_pin'] ) ? sanitize_text_field( $params['return_pin'] ) : '';

        $order = null;
        if ( ! empty( $wc_order_id ) ) {
            $order = wc_get_order( $wc_order_id );
        }

        // Búsqueda de respaldo si no se encontró por ID directo pero tenemos booking_id
        if ( ! $order && ! empty( $booking_id ) ) {
            $orders = wc_get_orders( array(
                'limit'      => 1,
                'meta_key'   => '_veez_booking_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Fallback lookup by unique indexed booking ID meta.
                'meta_value' => $booking_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Fallback lookup by unique indexed booking ID meta.
            ) );
            if ( ! empty( $orders ) ) {
                $order = $orders[0];
            }
        }

        if ( ! $order ) {
            return new WP_REST_Response( array( 'success' => false, 'message' => 'Order not found in WooCommerce' ), 404 );
        }

        // Update tracking metadata in order
        if ( ! empty( $booking_id ) ) {
            $order->update_meta_data( '_veez_booking_id', $booking_id );
        }
        if ( ! empty( $status ) ) {
            $order->update_meta_data( '_veez_delivery_status', $status );
        }
        if ( ! empty( $substatus ) ) {
            $order->update_meta_data( '_veez_delivery_substatus', $substatus );
        }
        if ( ! empty( $internal_status ) ) {
            $order->update_meta_data( '_veez_internal_status', $internal_status );
        }
        if ( ! empty( $failure_reason_code ) ) {
            $order->update_meta_data( '_veez_failure_reason_code', $failure_reason_code );
        }
        if ( ! empty( $driver_name ) ) {
            $order->update_meta_data( '_veez_driver_name', $driver_name );
        }
        if ( ! empty( $tracking_url ) ) {
            $order->update_meta_data( '_veez_tracking_url', $tracking_url );
        }
        $normalized_status = strtoupper( ! empty( $internal_status ) ? $internal_status : $status );
        $terminal_statuses = array( 'COMPLETE', 'COMPLETED', 'DELIVERED', 'RETURNED_TO_SENDER', 'CANCELLED' );
        if ( in_array( $normalized_status, $terminal_statuses, true ) ) {
            $order->delete_meta_data( '_veez_pin' );
            $order->delete_meta_data( '_veez_otp' );
            $order->delete_meta_data( '_veez_pickup_pin' );
            $order->delete_meta_data( '_veez_return_pin' );
        } else {
            if ( ! empty( $delivery_pin ) ) {
                $order->update_meta_data( '_veez_pin', $delivery_pin );
                $order->update_meta_data( '_veez_otp', $delivery_pin );
            }
            if ( ! empty( $pickup_pin ) ) {
                $order->update_meta_data( '_veez_pickup_pin', $pickup_pin );
            }
            if ( ! empty( $return_pin ) ) {
                $order->update_meta_data( '_veez_return_pin', $return_pin );
            }
        }
        if ( ! empty( $params['packages'] ) && is_array( $params['packages'] ) ) {
            $order->update_meta_data( '_veez_packages', wp_json_encode( $params['packages'] ) );
        }
        $order->save();

        // Map driver info to note (sin exponer teléfono del repartidor)
        /* translators: %s: uppercase delivery status string */
        $note = sprintf( __( 'VeezDelivery: Estado de entrega actualizado a [%s].', 'veezdelivery-shipping-for-woocommerce' ), strtoupper( $status ) );
        if ( ! empty( $failure_reason_code ) ) {
            /* translators: %s: canonical failure reason code */
            $note .= sprintf( __( ' Motivo: %s.', 'veezdelivery-shipping-for-woocommerce' ), $failure_reason_code );
        }
        if ( ! empty( $driver_name ) ) {
            /* translators: %s: driver name */
            $note .= sprintf( __( ' Repartidor asignado: %s.', 'veezdelivery-shipping-for-woocommerce' ), $driver_name );
        }
        if ( ! empty( $tracking_url ) ) {
            /* translators: %s: live tracking url */
            $note .= sprintf( __( ' Enlace de seguimiento: %s', 'veezdelivery-shipping-for-woocommerce' ), $tracking_url );
        }

        $order->add_order_note( $note );

        // Integration settings
        $integration_settings = get_option( 'woocommerce_veezdelivery_integration_settings', array() );
        $auto_complete = isset( $integration_settings['auto_complete_order'] ) ? $integration_settings['auto_complete_order'] : 'yes';
        $notify_admin  = isset( $integration_settings['notify_admin_on_delivery'] ) ? $integration_settings['notify_admin_on_delivery'] : 'yes';

        // Trigger transition if delivered / COMPLETE
        if ( in_array( $normalized_status, array( 'COMPLETE', 'COMPLETED', 'DELIVERED' ), true ) || strtolower( $status ) === 'delivered' ) {
            if ( $auto_complete === 'yes' && ! $order->has_status( 'delivered' ) ) {
                $order->update_status( 'delivered', __( 'Pedido entregado exitosamente por VeezDelivery.', 'veezdelivery-shipping-for-woocommerce' ) );
            }

            if ( $notify_admin === 'yes' ) {
                $this->send_admin_delivery_email( $order, $driver_name );
            }
        }

        // Trigger hook for custom integrations
        do_action( 'veezdelivery_webhook_status_updated', $order, $status, $params );

        return new WP_REST_Response( array( 'success' => true, 'message' => 'Status updated successfully' ), 200 );
    }

    /**
     * Send email notification to store admin upon delivery.
     *
     * @param WC_Order $order WooCommerce Order object.
     * @param string   $driver_name Driver name.
     */
    private function send_admin_delivery_email( $order, $driver_name ) {
        $to      = get_option( 'admin_email' );
        /* translators: %s: WooCommerce order number */
        $subject = sprintf( __( '[VeezDelivery] Pedido #%s ha sido Entregado', 'veezdelivery-shipping-for-woocommerce' ), $order->get_order_number() );
        
        $body = sprintf(
            /* translators: 1: order number, 2: customer full name, 3: driver name, 4: shipping destination address */
            __( "Hola Admin,\n\nQueremos informarte que el pedido #%1\$s para el cliente %2\$s ha sido entregado exitosamente.\n\nChofer: %3\$s\nDirección de destino: %4\$s\n\nSaludos,\nEquipo VeezDelivery", 'veezdelivery-shipping-for-woocommerce' ),
            $order->get_order_number(),
            $order->get_formatted_billing_full_name(),
            ! empty( $driver_name ) ? $driver_name : 'No asignado',
            $order->get_formatted_shipping_address()
        );

        wp_mail( $to, $subject, $body );
    }
}
