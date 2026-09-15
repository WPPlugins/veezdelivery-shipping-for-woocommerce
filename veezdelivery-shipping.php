<?php
/**
 * Plugin Name: VeezDelivery Shipping for WooCommerce
 * Plugin URI: https://veez.cl/integraciones/woocommerce
 * Description: Integración bidireccional fiable para cálculo de tarifas en tiempo real en el checkout, SandBox/Test integrado, despacho automatizado de repartidores, visor de logs del sistema integrado, y conciliación de entregas mediante webhook y cron.
 * Version: 2.0.2
 * Author: VeezDelivery Team
 * Author URI: https://veez.cl
 * Text Domain: veezdelivery-shipping-for-woocommerce
 * Domain Path: /languages
 * Requires Plugins: woocommerce
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * WC requires at least: 5.0
 * WC tested up to: 9.3
 * License: GPLv2 or later
 * License URI: http://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

// Check if WooCommerce is active
$veezdelivery_active_plugins = (array) get_option( 'active_plugins', array() );
if ( is_multisite() ) {
    $veezdelivery_active_plugins = array_merge( $veezdelivery_active_plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
}
if ( ! in_array( 'woocommerce/woocommerce.php', $veezdelivery_active_plugins, true ) ) {
    return;
}

if ( ! defined( 'VEEZDELIVERY_VERSION' ) ) {
    define( 'VEEZDELIVERY_VERSION', '2.0.2' );
}
if ( ! defined( 'VEEZDELIVERY_PLUGIN_DIR' ) ) {
    define( 'VEEZDELIVERY_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
}
if ( ! defined( 'VEEZDELIVERY_PLUGIN_URL' ) ) {
    define( 'VEEZDELIVERY_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
}

// Backward-compatible alias constants — intentional short-prefix aliases for add-ons.
if ( ! defined( 'VEEZ_VERSION' ) ) {
    define( 'VEEZ_VERSION', VEEZDELIVERY_VERSION ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
}
if ( ! defined( 'VEEZ_PLUGIN_DIR' ) ) {
    define( 'VEEZ_PLUGIN_DIR', VEEZDELIVERY_PLUGIN_DIR ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
}
if ( ! defined( 'VEEZ_PLUGIN_URL' ) ) {
    define( 'VEEZ_PLUGIN_URL', VEEZDELIVERY_PLUGIN_URL ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
}

/**
 * Declare High-Performance Order Storage (HPOS / Custom Order Tables) compatibility.
 */
add_action( 'before_woocommerce_init', function() {
    if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
    }
} );

/**
 * Initialize and load VeezDelivery modules on plugins_loaded
 */
function veezdelivery_init_modules() {
    // Verify WooCommerce is active and fully loaded
    if ( ! class_exists( 'WooCommerce' ) ) {
        return;
    }

    // Load classes only when WooCommerce is initialized to prevent 'Class WC_Integration not found'
    require_once VEEZ_PLUGIN_DIR . 'includes/class-veezdelivery-api.php';
    require_once VEEZ_PLUGIN_DIR . 'includes/class-wc-integration-veezdelivery.php';
    require_once VEEZ_PLUGIN_DIR . 'includes/class-wc-shipping-veezdelivery.php';
    require_once VEEZ_PLUGIN_DIR . 'includes/class-veezdelivery-webhook.php';
    require_once VEEZ_PLUGIN_DIR . 'includes/class-veezdelivery-cron.php';
    require_once VEEZ_PLUGIN_DIR . 'includes/class-veezdelivery-tracking.php';
    require_once VEEZ_PLUGIN_DIR . 'includes/class-veezdelivery-checkout.php';

    // Instantiate active modules
    new VeezDelivery_Webhook();
    new VeezDelivery_Cron();
    new VeezDelivery_Tracking();
    new VeezDelivery_Checkout();
}
add_action( 'plugins_loaded', 'veezdelivery_init_modules' );

/**
 * Register Shipping Method into WooCommerce
 */
function veezdelivery_shipping_init() {
    if ( ! class_exists( 'WC_Shipping_Method' ) ) {
        return;
    }
}
add_action( 'woocommerce_shipping_init', 'veezdelivery_shipping_init' );

function veezdelivery_add_shipping_method( $methods ) {
    $methods['veezdelivery_shipping'] = 'VeezDelivery_Shipping_Method';
    return $methods;
}
add_filter( 'woocommerce_shipping_methods', 'veezdelivery_add_shipping_method' );

/**
 * Register global Integration settings tab under WooCommerce -> Ajustes -> Integración
 */
function veezdelivery_add_integration( $integrations ) {
    $integrations[] = 'VeezDelivery_Integration';
    return $integrations;
}
add_filter( 'woocommerce_integrations', 'veezdelivery_add_integration' );

/**
 * Deactivation Hook: Clear scheduled Cron tasks
 */
function veezdelivery_deactivation_cleanup() {
    if ( class_exists( 'VeezDelivery_Cron' ) ) {
        VeezDelivery_Cron::clear_scheduled_events();
    }
}
register_deactivation_hook( __FILE__, 'veezdelivery_deactivation_cleanup' );

/**
 * Reacciona a cambios de estado en WooCommerce para despachar o cancelar pedidos en VeezDelivery
 *
 * @param int      $order_id   WooCommerce Order ID.
 * @param string   $old_status Status prior to transition.
 * @param string   $new_status Status transitioned to.
 * @param WC_Order $order      WooCommerce Order object.
 */
function veezdelivery_on_order_status_changed( $order_id, $old_status, $new_status, $order ) {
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
    $auto_dispatch     = isset( $shipping_settings['auto_dispatch'] ) ? $shipping_settings['auto_dispatch'] : 'yes';

    if ( $auto_dispatch !== 'yes' ) {
        return;
    }

    // Prevent duplicate dispatch
    if ( $order->get_meta( '_veez_dispatched' ) === 'yes' ) {
        return;
    }

    // Compile dropoff address
    $shipping_address = $order->get_formatted_shipping_address();
    if ( empty( $shipping_address ) ) {
        $shipping_address = $order->get_formatted_billing_address();
    }

    // Customer Name
    $customer_name = $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name();
    if ( trim( $customer_name ) === '' ) {
        $customer_name = $order->get_billing_first_name() . ' ' . $order->get_billing_last_name();
    }

    $customer_phone = $order->get_billing_phone();
    $customer_email = $order->get_billing_email();

    // Get custom Billing RUT
    $customer_rut = $order->get_meta( '_billing_rut' );
    if ( empty( $customer_rut ) ) {
        $customer_rut = $order->get_meta( 'billing_rut' );
    }
    if ( empty( $customer_rut ) ) {
        $customer_rut = $order->get_meta( 'veezdelivery/billing-rut' );
    }

    // Compile line items & weight
    $line_items   = array();
    $total_weight = 0;
    foreach ( $order->get_items() as $item ) {
        $product = $item->get_product();
        $weight  = $product ? floatval( $product->get_weight() ?: 0 ) : 0;
        $qty     = $item->get_quantity();
        $total_weight += ( $weight * $qty );

        $line_items[] = array(
            'name'           => $item->get_name(),
            'quantity'       => $qty,
            'weight'         => $weight,
            'shipping_class' => $product ? $product->get_shipping_class() : '',
        );
    }

    // Retrieve shipping method instance settings for pickup address fallback
    $warehouse_id    = isset( $shipping_settings['warehouse_id'] ) ? $shipping_settings['warehouse_id'] : '';

    // Determine pickup/origin address (always uses WooCommerce store settings as fallback)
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
    $pickup_lat = 0;
    $pickup_lng = 0;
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

    // Si se eligió una bodega o dirección y aún faltan coordenadas, buscar en la lista local de bodegas en base de datos
    if ( empty( $pickup_lat ) || empty( $pickup_lng ) ) {
        $cached_warehouses = get_option( 'veezdelivery_warehouses_list', array() );
        if ( is_array( $cached_warehouses ) && ! empty( $cached_warehouses ) ) {
            foreach ( $cached_warehouses as $wh ) {
                $wh_id = is_array( $wh ) ? ( $wh['id'] ?? '' ) : ( $wh->id ?? '' );
                $wh_addr = is_array( $wh ) ? ( $wh['address'] ?? '' ) : ( $wh->address ?? '' );
                if ( ( ! empty( $warehouse_id ) && strval( $wh_id ) === strval( $warehouse_id ) ) ||
                     ( ! empty( $origin_address ) && ! empty( $wh_addr ) && stripos( $wh_addr, $origin_address ) !== false ) ) {
                    $pickup_lat = floatval( is_array( $wh ) ? ( $wh['lat'] ?? $wh['latitude'] ?? 0 ) : ( $wh->lat ?? $wh->latitude ?? 0) );
                    $pickup_lng = floatval( is_array( $wh ) ? ( $wh['lng'] ?? $wh['longitude'] ?? 0 ) : ( $wh->lng ?? $wh->longitude ?? 0) );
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
        $api_client = new VeezDelivery_API();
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

    $api_secret = isset( $integration_settings['api_secret'] ) ? trim( $integration_settings['api_secret'] ) : '';

    $payload = array(
        'ecommerce_order_id' => strval( $order_id ),
        'source'             => 'woocommerce',
        'customer_name'      => $customer_name,
        'customer_phone'     => $customer_phone,
        'customer_email'     => $customer_email,
        'customer_rut'       => ! empty( $customer_rut ) ? $customer_rut : null,
        'pickup_address'     => ! empty( $origin_address ) ? $origin_address : null,
        'pickup_lat'         => ! empty( $pickup_lat ) ? $pickup_lat : null,
        'pickup_lng'         => ! empty( $pickup_lng ) ? $pickup_lng : null,
        'pickup_coords'      => ( ! empty( $pickup_lat ) && ! empty( $pickup_lng ) ) ? array(
            'lat' => $pickup_lat,
            'lng' => $pickup_lng,
        ) : null,
        'warehouse_id'       => ! empty( $warehouse_id ) ? $warehouse_id : null,
        'dropoff_address'    => $shipping_address,
        'order_notes'        => 'Pedido WooCommerce #' . $order_id . ( $order->get_customer_note() ? ' | Nota: ' . $order->get_customer_note() : '' ),
        'order_total'        => floatval( $order->get_total() ),
        'payment_mode'       => $order->get_payment_method() === 'cod' ? 'cash_on_delivery' : 'prepaid',
        'selected_rate_id'   => $selected_rate_id,
        'total_weight_kg'    => $total_weight,
        'line_items'         => $line_items,
        'test_mode'          => ( $test_mode === 'yes' ),
        'dispatch_mode'      => 'immediate',
        'webhook_url'        => function_exists( 'get_rest_url' ) ? get_rest_url( null, 'veezdelivery/v1/order-status' ) : null,
        'api_secret'         => ! empty( $api_secret ) ? $api_secret : null,
    );

    $api_client->log( sprintf( 'Triggering auto-dispatch for Order #%d...', $order_id ), 'info' );

    $response = $api_client->create_dispatch_order( $payload );

    if ( ! is_wp_error( $response ) ) {
        if ( ! empty( $response['success'] ) && ! empty( $response['booking_id'] ) ) {
            $is_test_resp = ! empty( $response['is_test'] ) || ( $test_mode === 'yes' );
            $test_tag     = $is_test_resp ? '🧪 [MODO PRUEBAS] ' : '📦 ';

            $order->update_meta_data( '_veez_dispatched', 'yes' );
            $order->update_meta_data( '_veez_booking_id', $response['booking_id'] );
            $order->update_meta_data( '_veez_otp', $response['otp'] ?? '' );
            $order->update_meta_data( '_veez_is_test', $is_test_resp ? 'yes' : 'no' );
            $order->update_meta_data( '_veez_delivery_status', 'pending' );
            $order->update_meta_data( '_veez_tracking_url', $response['tracking_url'] ?? '' );

            $note = $test_tag . sprintf(
                /* translators: 1: order reference, 2: delivery PIN, 3: tracking url */
                __( 'VeezDelivery: Despacho creado con éxito. Ref: %1$s. Código PIN de Entrega: %2$s. Enlace de seguimiento: %3$s', 'veezdelivery-shipping-for-woocommerce' ),
                ( $response['reference'] ?? $response['booking_id'] ),
                ( $response['otp'] ?? 'No disponible' ),
                ( $response['tracking_url'] ?? 'No disponible' )
            );
            if ( $is_test_resp ) {
                $note .= __( ' (Simulado en Sandbox: NO despacha repartidores reales)', 'veezdelivery-shipping-for-woocommerce' );
            }

            $order->add_order_note( $note );
            $order->save();

            $api_client->log( sprintf( 'Auto-dispatch successful for Order #%d. Booking ID: %s', $order_id, $response['booking_id'] ), 'info' );
        } else {
            $error_message = isset( $response['error']['message'] ) ? $response['error']['message'] : ( $response['error'] ?? __( 'Unknown API response error', 'veezdelivery-shipping-for-woocommerce' ) );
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
add_action( 'woocommerce_order_status_changed', 'veezdelivery_on_order_status_changed', 10, 4 );

/**
 * Registra el estado de pedido personalizado 'Entregado' (wc-delivered) en WooCommerce.
 */
function veezdelivery_register_custom_order_status() {
    register_post_status( 'wc-delivered', array(
        'label'                     => _x( 'Entregado', 'Order status', 'veezdelivery-shipping-for-woocommerce' ),
        'public'                    => true,
        'exclude_from_search'       => false,
        'show_in_admin_all_list'    => true,
        'show_in_admin_status_list' => true,
        /* translators: %s: number of orders */
        'label_count'               => _n_noop( 'Entregado <span class="count">(%s)</span>', 'Entregados <span class="count">(%s)</span>', 'veezdelivery-shipping-for-woocommerce' )
    ) );
}
add_action( 'init', 'veezdelivery_register_custom_order_status' );

/**
 * Añade el estado personalizado a la lista oficial de estados de WooCommerce.
 */
function veezdelivery_add_custom_order_statuses( $order_statuses ) {
    $new_order_statuses = array();

    // Insertar el nuevo estado después de 'Procesando' para mantener un orden lógico
    foreach ( $order_statuses as $key => $status ) {
        $new_order_statuses[ $key ] = $status;
        if ( 'wc-processing' === $key ) {
            $new_order_statuses['wc-delivered'] = _x( 'Entregado', 'Order status', 'veezdelivery-shipping-for-woocommerce' );
        }
    }

    if ( ! isset( $new_order_statuses['wc-delivered'] ) ) {
        $new_order_statuses['wc-delivered'] = _x( 'Entregado', 'Order status', 'veezdelivery-shipping-for-woocommerce' );
    }

    return $new_order_statuses;
}
add_filter( 'wc_order_statuses', 'veezdelivery_add_custom_order_statuses' );
