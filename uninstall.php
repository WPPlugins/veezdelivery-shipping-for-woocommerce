<?php
/**
 * Uninstall routine for VeezDelivery – Envíos y Despachos para WooCommerce.
 *
 * Removes plugin credentials, warehouse/vehicle caches, snapshots, and shipping zone
 * plugin options while preserving historical WooCommerce order metadata (_veez_*).
 *
 * @package VeezDelivery_Shipping
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

// Clear scheduled background cron events.
$veezdelivery_next_cron = wp_next_scheduled( 'veezdelivery_cron_sync_event' );
if ( $veezdelivery_next_cron ) {
    wp_unschedule_event( $veezdelivery_next_cron, 'veezdelivery_cron_sync_event' );
}
wp_clear_scheduled_hook( 'veezdelivery_cron_sync_event' );

// Delete fixed plugin options and transients.
$veezdelivery_fixed_options = array(
    'woocommerce_veezdelivery_integration_settings',
    'woocommerce_veezdelivery_shipping_settings',
    'veezdelivery_warehouses_list',
    'veezdelivery_cartypes_list',
    'veezdelivery_connection_status',
    'veezdelivery_api_key_fingerprint',
    'veezdelivery_needs_warehouse_reconfig',
    'veezdelivery_system_logs',
);

foreach ( $veezdelivery_fixed_options as $veezdelivery_option_name ) {
    delete_option( $veezdelivery_option_name );
}

delete_transient( 'veezdelivery_warehouses_cache' );
delete_transient( 'veezdelivery_cartypes_cache' );

// Delete dynamic per-instance, selected-warehouse, and zone shipping settings options.
global $wpdb;
if ( isset( $wpdb ) && is_object( $wpdb ) ) {
    $veezdelivery_patterns = array(
        $wpdb->esc_like( 'veezdelivery_instance_' ) . '%',
        $wpdb->esc_like( 'veezdelivery_selected_warehouse_' ) . '%',
        $wpdb->esc_like( 'woocommerce_veezdelivery_shipping_' ) . '%' . $wpdb->esc_like( '_settings' ),
    );

    foreach ( $veezdelivery_patterns as $veezdelivery_like ) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin uninstall cleanup of dynamic option keys.
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                $veezdelivery_like
            )
        );
    }
}
