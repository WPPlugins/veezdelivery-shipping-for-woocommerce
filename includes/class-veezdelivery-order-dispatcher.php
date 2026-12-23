<?php
/**
 * VeezDelivery Order Dispatcher Class
 *
 * Handles order status transitions, automated dispatching to VeezDelivery API,
 * and order cancellation synchronization.
 *
 * @package VeezDelivery_Shipping
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class VeezDelivery_Order_Dispatcher {

    /**
     * Initialize hooks.
     */
    public static function init() {
        add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_order_status_changed' ), 10, 4 );
    }

    /**
     * Reacciona a cambios de estado en WooCommerce para despachar o cancelar pedidos en VeezDelivery.
     *
     * @param int           $order_id   WooCommerce Order ID.
     * @param string        $old_status Status prior to transition.
     * @param string        $new_status Status transitioned to.
     * @param WC_Order|null $order      WooCommerce Order object.
     */
    public static function on_order_status_changed( $order_id, $old_status, $new_status, $order = null ) {
        if ( ! $order ) {
            $order = wc_get_order( $order_id );
        }
        if ( ! $order ) {
            return;
        }

        // Verify if VeezDelivery was selected as the shipping method
        $shipping_methods = $order->get_shipping_methods();
        $used_veez        = false;
        $selected_rate_id = '';
        $instance_id      = 0;

        foreach ( $shipping_methods as $shipping_method ) {
            if ( $shipping_method->get_method_id() === 'veezdelivery_shipping' ) {
                $used_veez        = true;
                $selected_rate_id = $shipping_method->get_meta( 'rate_id' );
                $instance_id      = $shipping_method->get_instance_id();
                break;
            }
        }

        if ( ! $used_veez ) {
            return;
        }

        // Read global integration settings
        $integration_settings = get_option( 'woocommerce_veezdelivery_integration_settings', array() );
        $enabled              = isset( $integration_settings['enabled'] ) ? $integration_settings['enabled'] : 'yes';
        $test_mode            = isset( $integration_settings['test_mode'] ) ? $integration_settings['test_mode'] : 'no';

        if ( $enabled !== 'yes' ) {
            return;
        }

        $api_client = new VeezDelivery_API();

        // 1. SI EL PEDIDO SE CANCELA: CANCELAR EN EL PANEL DE VEEZ
        if ( $new_status === 'cancelled' ) {
            $booking_id = $order->get_meta( '_veez_booking_id' );
            if ( ! empty( $booking_id ) ) {
                $api_client->log( sprintf( 'Order #%d cancelled in WooCommerce. Requesting cancellation for Veez Booking ID: %s...', $order_id, $booking_id ), 'info' );
                $cancel_response = $api_client->request( 'orders/' . $booking_id . '/cancel', 'POST', array( 'reason' => __( 'Pedido cancelado en WooCommerce', 'veezdelivery-shipping-for-woocommerce' ) ) );

                if ( ! is_wp_error( $cancel_response ) ) {
                    /* translators: %s: VeezDelivery booking ID */
                    $order->add_order_note( sprintf( __( 'VeezDelivery: Solicitud de despacho cancelada con éxito (Booking ID: %s) tras cancelarse el pedido en WooCommerce.', 'veezdelivery-shipping-for-woocommerce' ), $booking_id ) );
                    $order->update_meta_data( '_veez_delivery_status', 'cancelled' );
                    $order->save();
                    $api_client->log( sprintf( 'Cancelled Veez booking #%s successfully.', $booking_id ), 'info' );
                } else {
                    /* translators: %s: Error message details */
                    $order->add_order_note( sprintf( __( '⚠️ VeezDelivery: Error al intentar cancelar el despacho en el panel: %s', 'veezdelivery-shipping-for-woocommerce' ), $cancel_response->get_error_message() ) );
                    $order->save();
                    $api_client->log( sprintf( 'Failed to cancel Veez booking #%s: %s', $booking_id, $cancel_response->get_error_message() ), 'error' );
                }
            }
            return;
        }

        // 2. DISPARO DE DESPACHO AUTOMÁTICO SEGÚN EL ESTADO CONFIGURADO
        $trigger_status     = isset( $integration_settings['trigger_status'] ) ? $integration_settings['trigger_status'] : 'wc-processing';
        $normalized_trigger = str_replace( 'wc-', '', $trigger_status );

        if ( $new_status !== $normalized_trigger ) {
            return;
        }

        // Check if auto-dispatch is enabled on shipping method instance
        $shipping_settings = array();
        if ( ! empty( $instance_id ) ) {
            $shipping_settings = get_option( 'woocommerce_veezdelivery_shipping_' . $instance_id . '_settings', array() );
        }
        if ( empty( $shipping_settings ) ) {
            $shipping_settings = get_option( 'woocommerce_veezdelivery_shipping_settings', array() );
        }
        $auto_dispatch = isset( $shipping_settings['auto_dispatch'] ) ? $shipping_settings['auto_dispatch'] : 'yes';

        if ( $auto_dispatch !== 'yes' ) {
            return;
        }

        // Prevent duplicate dispatch
        if ( $order->get_meta( '_veez_dispatched' ) === 'yes' ) {
            return;
        }

        // Compile clean geocodable dropoff address (sin HTML <br/> ni nombre del cliente)
        $dest_country = $order->get_shipping_country() ?: $order->get_billing_country();
        $dest_state   = $order->get_shipping_state() ?: $order->get_billing_state();
        $state_name   = $dest_state;
        if ( ! empty( $dest_state ) && ! empty( $dest_country ) && function_exists( 'WC' ) && WC()->countries ) {
            $states = WC()->countries->get_states( $dest_country );
            if ( is_array( $states ) && isset( $states[ $dest_state ] ) ) {
                $state_name = $states[ $dest_state ];
            }
        }
        $addr_1           = $order->get_shipping_address_1() ?: $order->get_billing_address_1();
        $addr_2           = $order->get_shipping_address_2() ?: $order->get_billing_address_2();
        $dest_city        = $order->get_shipping_city() ?: $order->get_billing_city();
        $dest_postcode    = $order->get_shipping_postcode() ?: $order->get_billing_postcode();
        $shipping_address = implode( ', ', array_filter( array( $addr_1, $addr_2, $dest_city, $state_name, $dest_postcode, $dest_country ) ) );

        // Customer Name
        $customer_name = trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() );
        if ( '' === $customer_name ) {
            $customer_name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
        }

        $active_country = class_exists( 'VeezDelivery_Country_Rules' )
            ? VeezDelivery_Country_Rules::get_active_country_code()
            : ( $dest_country ?: 'CL' );
        $raw_phone      = $order->get_shipping_phone() ?: $order->get_billing_phone();
        $customer_phone = class_exists( 'VeezDelivery_Country_Rules' )
            ? VeezDelivery_Country_Rules::normalize_phone( $raw_phone, $active_country )
            : $raw_phone;
        $customer_email = $order->get_billing_email();

        // Get customer tax ID / RUT across multi-country meta keys
        $tax_meta_keys = array(
            '_billing_tax_id', 'billing_tax_id', '_billing_rut', 'billing_rut',
            'veezdelivery/billing-rut', '_billing_dni', 'billing_dni',
            '_billing_ruc', 'billing_ruc', '_billing_cuit', 'billing_cuit',
            '_billing_rfc', 'billing_rfc', '_billing_cpf', 'billing_cpf',
            '_billing_nit', 'billing_nit'
        );
        $customer_rut = '';
        foreach ( $tax_meta_keys as $meta_key ) {
            $candidate = $order->get_meta( $meta_key );
            if ( ! empty( $candidate ) ) {
                $customer_rut = $candidate;
                break;
            }
        }

        // Compile line items & weight normalized to KG
        $line_items   = array();
        $total_weight = 0;
        foreach ( $order->get_items() as $item ) {
            $product    = $item->get_product();
            $raw_weight = $product ? floatval( $product->get_weight() ?: 0 ) : 0;
            $weight     = ( $raw_weight > 0 && function_exists( 'wc_get_weight' ) )
                ? floatval( wc_get_weight( $raw_weight, 'kg' ) )
                : $raw_weight;
            $qty        = $item->get_quantity();
            $total_weight += ( $weight * $qty );

            $line_items[] = array(
                'name'           => $item->get_name(),
                'quantity'       => $qty,
                'weight'         => $weight,
                'shipping_class' => $product ? $product->get_shipping_class() : '',
            );
        }

        // Retrieve shipping method instance settings for warehouse address
        $warehouse_id = isset( $shipping_settings['warehouse_id'] ) ? $shipping_settings['warehouse_id'] : '';

        // Default WooCommerce store address
        $address_1 = get_option( 'woocommerce_store_address', '' );
        $address_2 = get_option( 'woocommerce_store_address_2', '' );
        $city      = get_option( 'woocommerce_store_city', '' );
        $postcode  = get_option( 'woocommerce_store_postcode', '' );
        $country   = get_option( 'woocommerce_store_country', '' );

        $state = '';
        if ( strpos( $country, ':' ) !== false ) {
            list( $country, $state ) = explode( ':', $country );
        }

        $address_parts  = array_filter( array( $address_1, $address_2, $city, $state, $postcode, $country ) );
        $origin_address = implode( ', ', $address_parts );

        // Recuperar la dirección física exacta y coordenadas de la bodega directamente desde la base de datos de WordPress
        if ( class_exists( 'VeezDelivery_API' ) ) {
            VeezDelivery_API::ensure_account_context_fresh();
        }
        $pickup_lat    = 0;
        $pickup_lng    = 0;
        $db_wh_address = '';

        if ( ! empty( $instance_id ) ) {
            $db_wh_address = get_option( 'veezdelivery_instance_' . $instance_id . '_warehouse_address', '' );
            $db_wh_lat     = floatval( get_option( 'veezdelivery_instance_' . $instance_id . '_warehouse_lat', 0 ) );
            $db_wh_lng     = floatval( get_option( 'veezdelivery_instance_' . $instance_id . '_warehouse_lng', 0 ) );
            if ( ! empty( $db_wh_address ) ) {
                $origin_address = $db_wh_address;
            }
            if ( ! empty( $db_wh_lat ) && ! empty( $db_wh_lng ) ) {
                $pickup_lat = $db_wh_lat;
                $pickup_lng = $db_wh_lng;
            }
        }

        if ( empty( $db_wh_address ) && ! empty( $shipping_settings['warehouse_address'] ) ) {
            $origin_address = $shipping_settings['warehouse_address'];
        }
        if ( empty( $pickup_lat ) && ! empty( $shipping_settings['warehouse_lat'] ) ) {
            $pickup_lat = floatval( $shipping_settings['warehouse_lat'] );
            $pickup_lng = floatval( $shipping_settings['warehouse_lng'] );
        }

        // Si faltan coordenadas, buscar en la lista local de bodegas en base de datos
        if ( empty( $pickup_lat ) || empty( $pickup_lng ) ) {
            $cached_warehouses = get_option( 'veezdelivery_warehouses_list', array() );
            if ( is_array( $cached_warehouses ) && ! empty( $cached_warehouses ) ) {
                foreach ( $cached_warehouses as $wh ) {
                    $wh_id   = is_array( $wh ) ? ( $wh['id'] ?? '' ) : ( $wh->id ?? '' );
                    $wh_addr = is_array( $wh ) ? ( $wh['address'] ?? '' ) : ( $wh->address ?? '' );
                    if ( ( ! empty( $warehouse_id ) && strval( $wh_id ) === strval( $warehouse_id ) ) ||
                         ( ! empty( $origin_address ) && ! empty( $wh_addr ) && stripos( $wh_addr, $origin_address ) !== false ) ) {
                        $pickup_lat = floatval( is_array( $wh ) ? ( $wh['lat'] ?? $wh['latitude'] ?? 0 ) : ( $wh->lat ?? $wh->latitude ?? 0 ) );
                        $pickup_lng = floatval( is_array( $wh ) ? ( $wh['lng'] ?? $wh['longitude'] ?? 0 ) : ( $wh->lng ?? $wh->longitude ?? 0 ) );
                        if ( empty( $origin_address ) && ! empty( $wh_addr ) ) {
                            $origin_address = $wh_addr;
                        }
                        break;
                    }
                }
            }
        }

        // Si aún no tenemos los datos y hay warehouse_id, consultar API
        if ( ! empty( $warehouse_id ) && ( empty( $db_wh_address ) || empty( $pickup_lat ) ) ) {
            $wh_response = $api_client->request( 'woocommerce/warehouses', 'GET' );
            if ( ! is_wp_error( $wh_response ) && ! empty( $wh_response['success'] ) && ! empty( $wh_response['warehouses'] ) ) {
                update_option( 'veezdelivery_warehouses_list', $wh_response['warehouses'], false );
                foreach ( $wh_response['warehouses'] as $wh ) {
                    if ( strval( $wh['id'] ) === strval( $warehouse_id ) ) {
                        if ( ! empty( $wh['address'] ) ) {
                            $origin_address = $wh['address'];
                        }
                        if ( ! empty( $wh['lat'] ) || ! empty( $wh['latitude'] ) ) {
                            $pickup_lat = floatval( isset( $wh['lat'] ) ? $wh['lat'] : $wh['latitude'] );
                            $pickup_lng = floatval( isset( $wh['lng'] ) ? $wh['lng'] : $wh['longitude'] );
                        }
                        break;
                    }
                }
            }
        }

        $auto_save_recipients = isset( $integration_settings['auto_save_recipients'] ) && 'yes' === $integration_settings['auto_save_recipients'];
        $total_pieces         = max( 1, intval( $order->get_meta( '_veez_total_pieces' ) ?: 1 ) );

        $payload = array(
            'id'                  => intval( $order_id ),
            'order_id'            => strval( $order_id ),
            'ecommerce_order_id'  => strval( $order_id ),
            'source'              => 'woocommerce',
            'customer_name'       => $customer_name,
            'customer_phone'      => $customer_phone,
            'customer_email'      => $customer_email,
            'customer_rut'        => ! empty( $customer_rut ) ? $customer_rut : null,
            'customer_tax_id'     => ! empty( $customer_rut ) ? $customer_rut : null,
            'save_recipient'      => $auto_save_recipients,
            'pickup_address'      => ! empty( $origin_address ) ? $origin_address : null,
            'pickup_lat'          => ! empty( $pickup_lat ) ? $pickup_lat : null,
            'pickup_lng'          => ! empty( $pickup_lng ) ? $pickup_lng : null,
            'pickup_coords'       => ( ! empty( $pickup_lat ) && ! empty( $pickup_lng ) ) ? array(
                'lat' => $pickup_lat,
                'lng' => $pickup_lng,
            ) : null,
            'warehouse_id'        => ! empty( $warehouse_id ) ? $warehouse_id : null,
            'dropoff_address'     => $shipping_address,
            'dropoff_unit_number' => $addr_2,
            'unit_number'         => $addr_2,
            'order_notes'         => 'Pedido WooCommerce #' . $order_id . ( $order->get_customer_note() ? ' | Nota: ' . $order->get_customer_note() : '' ),
            'order_total'         => floatval( $order->get_total() ),
            'payment_mode'        => $order->get_payment_method() === 'cod' ? 'cash_on_delivery' : 'prepaid',
            'selected_rate_id'    => $selected_rate_id,
            'total_weight_kg'     => $total_weight,
            'total_pieces'        => $total_pieces,
            'line_items'          => $line_items,
            'test_mode'           => ( $test_mode === 'yes' ),
            'dispatch_mode'       => 'immediate',
            'webhook_url'         => function_exists( 'get_rest_url' ) ? get_rest_url( null, 'veezdelivery/v1/order-status' ) : null,
        );

        $api_client->log( sprintf( 'Triggering auto-dispatch for Order #%d...', $order_id ), 'info' );

        $response = $api_client->create_dispatch_order( $payload );

        if ( ! is_wp_error( $response ) ) {
            if ( ! empty( $response['success'] ) && ! empty( $response['booking_id'] ) ) {
                $is_test_resp = ! empty( $response['is_test'] ) || ( $test_mode === 'yes' );
                $test_tag     = $is_test_resp ? '🧪 [MODO PRUEBAS] ' : '📦 ';

                $pin_code      = $response['pin'] ?? $response['delivery_pin'] ?? $response['otp'] ?? '';
                $tracking_link = $response['tracking_url'] ?? ( 'https://rastreo.veez.cl/track/' . ( $response['reference'] ?? $response['booking_id'] ) );

                $order->update_meta_data( '_veez_dispatched', 'yes' );
                $order->update_meta_data( '_veez_booking_id', $response['booking_id'] );
                $order->update_meta_data( '_veez_pin', $pin_code );
                $order->update_meta_data( '_veez_otp', $pin_code );
                if ( ! empty( $response['org_id'] ) ) {
                    $order->update_meta_data( '_veez_org_id', sanitize_text_field( $response['org_id'] ) );
                }
                if ( ! empty( $response['packages'] ) && is_array( $response['packages'] ) ) {
                    $order->update_meta_data( '_veez_packages', wp_json_encode( $response['packages'] ) );
                }
                $order->update_meta_data( '_veez_is_test', $is_test_resp ? 'yes' : 'no' );
                $order->update_meta_data( '_veez_delivery_status', strtoupper( $response['status'] ?? 'NEW' ) );
                $order->update_meta_data( '_veez_tracking_url', $tracking_link );

                $note = $test_tag . sprintf(
                    /* translators: 1: order reference, 2: delivery PIN, 3: tracking url */
                    __( 'VeezDelivery: Despacho creado con éxito. Ref: %1$s. Código PIN de Entrega: %2$s. Enlace de seguimiento: %3$s', 'veezdelivery-shipping-for-woocommerce' ),
                    ( $response['reference'] ?? $response['booking_id'] ),
                    ( ! empty( $pin_code ) ? $pin_code : 'No disponible' ),
                    $tracking_link
                );
                if ( $is_test_resp ) {
                    $note .= __( ' (Simulado en Sandbox: NO despacha repartidores reales)', 'veezdelivery-shipping-for-woocommerce' );
                }

                $order->add_order_note( $note );
                $order->save();

                $api_client->log( sprintf( 'Auto-dispatch successful for Order #%d. Booking ID: %s', $order_id, $response['booking_id'] ), 'info' );

            } else {
                $error_message = isset( $response['error']['message'] ) ? $response['error']['message'] : ( $response['error'] ?? __( 'Error de respuesta desconocido de la API', 'veezdelivery-shipping-for-woocommerce' ) );
                /* translators: %s: error message details */
                $order->add_order_note( '⚠️ VeezDelivery: ' . sprintf( __( 'Error al crear despacho automático: %s', 'veezdelivery-shipping-for-woocommerce' ), $error_message ) );
                $order->save();
                $api_client->log( sprintf( 'Auto-dispatch API error for Order #%d: %s', $order_id, wp_json_encode( $response ) ), 'error' );
            }
        } else {
            /* translators: %s: connection error message */
            $order->add_order_note( '⚠️ VeezDelivery: ' . sprintf( __( 'Fallo en la comunicación con la API de despacho: %s', 'veezdelivery-shipping-for-woocommerce' ), $response->get_error_message() ) );
            $order->save();
            $api_client->log( sprintf( 'Auto-dispatch HTTP connection failure for Order #%d: %s', $order_id, $response->get_error_message() ), 'error' );
        }
    }
}

// Backward compatibility global wrapper
if ( ! function_exists( 'veezdelivery_on_order_status_changed' ) ) {
    function veezdelivery_on_order_status_changed( $order_id, $old_status, $new_status, $order = null ) {
        VeezDelivery_Order_Dispatcher::on_order_status_changed( $order_id, $old_status, $new_status, $order );
    }
}
