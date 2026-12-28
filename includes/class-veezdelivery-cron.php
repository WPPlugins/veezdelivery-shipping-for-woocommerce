<?php
/**
 * VeezDelivery Background Sinc Fallback (WP Cron)
 *
 * @package VeezDelivery_Shipping
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

class VeezDelivery_Cron {

    /**
     * Constructor.
     */
    public function __construct() {
        // Register custom schedule interval
        add_filter( 'cron_schedules', array( $this, 'add_cron_intervals' ) );

        // Hook cron action
        add_action( 'veezdelivery_cron_sync_event', array( $this, 'sync_pending_deliveries' ) );
        add_action( 'veezdelivery_cron_sync_event', array( $this, 'refresh_warehouses_cache' ) );

        // Setup/teardown scheduling on plugin activation/deactivation
        add_action( 'wp', array( $this, 'schedule_sync_events' ) );
    }

    /**
     * Define custom 30-minute interval for background synchronization.
     *
     * @param array $schedules Existing schedules.
     * @return array
     */
    public function add_cron_intervals( $schedules ) {
        $schedules['veez_thirty_minutes'] = array(
            'interval' => 1800, // 30 minutes in seconds
            'display'  => esc_html__( 'Cada 30 Minutos (VeezDelivery)', 'veezdelivery-shipping-for-woocommerce' ),
        );
        return $schedules;
    }

    /**
     * Schedule background sync task if not already scheduled.
     */
    public function schedule_sync_events() {
        if ( ! wp_next_scheduled( 'veezdelivery_cron_sync_event' ) ) {
            wp_schedule_event( time(), 'veez_thirty_minutes', 'veezdelivery_cron_sync_event' );
        }
    }

    /**
     * Clear scheduled sync event (typically on deactivation).
     */
    public static function clear_scheduled_events() {
        $timestamp = wp_next_scheduled( 'veezdelivery_cron_sync_event' );
        if ( $timestamp ) {
            wp_unschedule_event( $timestamp, 'veezdelivery_cron_sync_event' );
        }
    }

    /**
     * Loop through processing orders and query their latest delivery status to recover from webhook loss.
     */
    public function sync_pending_deliveries() {
        $api_client = new VeezDelivery_API();
        $api_client->log( 'Executing periodic background delivery synchronization...', 'info' );

        // Fetch WooCommerce orders in 'processing' status with an active booking
        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Batch reconciliation of pending dispatched deliveries.
        $orders = wc_get_orders( array(
            'status'     => array( 'processing' ),
            'limit'      => 30, // limit to 30 orders per run to prevent memory timeout
            'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Batch reconciliation of active dispatched deliveries; no alternative without HPOS meta query.
                'relation' => 'AND',
                array(
                    'key'     => '_veez_booking_id',
                    'compare' => 'EXISTS',
                ),
                array(
                    'relation' => 'OR',
                    array(
                        'key'     => '_veez_delivery_status',
                        'value'   => array( 'delivered', 'DELIVERED', 'COMPLETE', 'COMPLETED', 'RETURNED_TO_SENDER', 'CANCELLED' ),
                        'compare' => 'NOT IN',
                    ),
                    array(
                        'key'     => '_veez_delivery_status',
                        'compare' => 'NOT EXISTS',
                    ),
                ),
            ),
        ) );

        if ( empty( $orders ) ) {
            $api_client->log( 'No pending VeezDelivery orders found for synchronization.', 'info' );
            return;
        }

        foreach ( $orders as $order ) {
            $booking_id = $order->get_meta( '_veez_booking_id' );
            if ( empty( $booking_id ) ) {
                continue;
            }

            $api_client->log( sprintf( 'Syncing status for Order #%d (Booking %s)', $order->get_id(), $booking_id ), 'info' );

            $response = $api_client->get_order_status( $order->get_id() );

            if ( is_wp_error( $response ) ) {
                $api_client->log( sprintf( 'Sync query failed for Order #%d: %s', $order->get_id(), $response->get_error_message() ), 'warning' );
                continue;
            }

            if ( empty( $response['success'] ) || empty( $response['status'] ) ) {
                continue;
            }

            $server_status = strtoupper( trim( (string) $response['status'] ) );
            $local_status  = strtoupper( trim( (string) $order->get_meta( '_veez_delivery_status' ) ) );

            // If status changed or PINs arrived, update the order (sin exponer teléfono del repartidor)
            $delivery_pin = ! empty( $response['pin'] ) ? sanitize_text_field( $response['pin'] ) : ( ! empty( $response['otp'] ) ? sanitize_text_field( $response['otp'] ) : '' );
            $pickup_pin   = ! empty( $response['pickup_pin'] ) ? sanitize_text_field( $response['pickup_pin'] ) : '';
            $return_pin   = ! empty( $response['return_pin'] ) ? sanitize_text_field( $response['return_pin'] ) : '';
            $pin_changed  = ( ! empty( $delivery_pin ) && $delivery_pin !== $order->get_meta( '_veez_pin' ) )
                || ( ! empty( $pickup_pin ) && $pickup_pin !== $order->get_meta( '_veez_pickup_pin' ) )
                || ( ! empty( $return_pin ) && $return_pin !== $order->get_meta( '_veez_return_pin' ) );

            if ( $server_status !== $local_status || $pin_changed ) {
                $driver_name  = isset( $response['driver_name'] ) ? sanitize_text_field( $response['driver_name'] ) : '';
                $tracking_url = isset( $response['tracking_url'] ) ? esc_url_raw( $response['tracking_url'] ) : '';

                $order->update_meta_data( '_veez_delivery_status', $server_status );
                if ( ! empty( $driver_name ) ) {
                    $order->update_meta_data( '_veez_driver_name', $driver_name );
                }
                if ( ! empty( $tracking_url ) ) {
                    $order->update_meta_data( '_veez_tracking_url', $tracking_url );
                }
                if ( ! empty( $response['failure_reason_code'] ) ) {
                    $order->update_meta_data( '_veez_failure_reason_code', sanitize_text_field( $response['failure_reason_code'] ) );
                }
                if ( ! empty( $response['packages'] ) && is_array( $response['packages'] ) ) {
                    $order->update_meta_data( '_veez_packages', wp_json_encode( $response['packages'] ) );
                }

                $terminal_statuses = array( 'COMPLETE', 'COMPLETED', 'DELIVERED', 'RETURNED_TO_SENDER', 'CANCELLED' );
                if ( in_array( $server_status, $terminal_statuses, true ) ) {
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
                $order->save();

                /* translators: %s: uppercase delivery status string */
                $note = sprintf( __( 'VeezDelivery Cron: Sincronizado estado a [%s].', 'veezdelivery-shipping-for-woocommerce' ), $server_status );
                if ( ! empty( $driver_name ) ) {
                    /* translators: %s: driver name */
                    $note .= sprintf( __( ' Repartidor: %s.', 'veezdelivery-shipping-for-woocommerce' ), $driver_name );
                }
                $order->add_order_note( $note );

                // Auto-complete order if delivered / COMPLETE
                $integration_settings = get_option( 'woocommerce_veezdelivery_integration_settings', array() );
                $auto_complete = isset( $integration_settings['auto_complete_order'] ) ? $integration_settings['auto_complete_order'] : 'yes';

                if ( in_array( $server_status, array( 'COMPLETE', 'COMPLETED', 'DELIVERED' ), true ) && $auto_complete === 'yes' && ! $order->has_status( 'delivered' ) ) {
                    $order->update_status( 'delivered', __( 'Pedido entregado mediante conciliación de cron VeezDelivery.', 'veezdelivery-shipping-for-woocommerce' ) );
                }
            }
        }
    }

    /**
     * Pre-cargar y calentar asíncronamente en segundo plano el caché de bodegas (transient + wp_options)
     * asegurando correspondencia con la API Key activa.
     */
    public function refresh_warehouses_cache() {
        if ( class_exists( 'VeezDelivery_API' ) ) {
            $api_client = new VeezDelivery_API();
            $api_client->log( 'Background cron: Iniciando refresco automático de caché de bodegas...', 'info' );

            VeezDelivery_API::ensure_account_context_fresh();
            $sync = VeezDelivery_API::sync_warehouses_and_cartypes( true );

            if ( ! empty( $sync['success'] ) ) {
                $api_client->log(
                    sprintf( 'Background cron: El caché de bodegas de VeezDelivery se actualizó exitosamente (%d bodegas).', intval( $sync['count'] ) ),
                    'info'
                );
            } else {
                $error_msg = ! empty( $sync['error'] ) ? $sync['error'] : 'Respuesta inválida';
                $api_client->log( 'Background cron: Fallo en el refresco automático de bodegas. Motivo: ' . $error_msg, 'warning' );
            }
        }
    }
}
