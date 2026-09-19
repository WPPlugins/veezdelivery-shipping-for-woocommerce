<?php
/**
 * VeezDelivery Custom Order Status Class
 *
 * Handles registration and integration of custom WooCommerce order statuses (e.g. 'Entregado').
 *
 * @package VeezDelivery_Shipping
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class VeezDelivery_Custom_Status {

    /**
     * Initialize hooks.
     */
    public static function init() {
        add_action( 'init', array( __CLASS__, 'register_delivered_status' ) );
        add_filter( 'wc_order_statuses', array( __CLASS__, 'add_custom_order_statuses' ) );
    }

    /**
     * Register 'wc-delivered' ('Entregado') order post status.
     */
    public static function register_delivered_status() {
        register_post_status( 'wc-delivered', array(
            'label'                     => _x( 'Entregado', 'Order status', 'veezdelivery-shipping-for-woocommerce' ),
            'public'                    => true,
            'exclude_from_search'       => false,
            'show_in_admin_all_list'    => true,
            'show_in_admin_status_list' => true,
            /* translators: %s: number of orders */
            'label_count'               => _n_noop( 'Entregado <span class="count">(%s)</span>', 'Entregados <span class="count">(%s)</span>', 'veezdelivery-shipping-for-woocommerce' ),
        ) );
    }

    /**
     * Insert custom status into WooCommerce order statuses list.
     *
     * @param array $order_statuses Existing order statuses.
     * @return array
     */
    public static function add_custom_order_statuses( $order_statuses ) {
        $new_order_statuses = array();

        // Insert after 'Procesando' to maintain logical workflow order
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
}

// Backward compatibility global wrappers
if ( ! function_exists( 'veezdelivery_register_custom_order_status' ) ) {
    function veezdelivery_register_custom_order_status() {
        VeezDelivery_Custom_Status::register_delivered_status();
    }
}

if ( ! function_exists( 'veezdelivery_add_custom_order_statuses' ) ) {
    function veezdelivery_add_custom_order_statuses( $order_statuses ) {
        return VeezDelivery_Custom_Status::add_custom_order_statuses( $order_statuses );
    }
}
