<?php
/**
 * Plugin Name: VeezDelivery – Envíos y Despachos para WooCommerce
 * Plugin URI: https://veez.cl/integraciones/woocommerce
 * Description: Veez (Veez Delivery / VeezDelivery): Envíos y despachos express multi-país con cálculo de tarifas en tiempo real, validación fiscal automática por país, despacho automático y seguimiento GPS para WooCommerce.
 * Version: 2.3.1
 * Author: VeezDelivery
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

/**
 * Load plugin textdomain for translations.
 */
function veezdelivery_load_textdomain() {
    load_plugin_textdomain(
        'veezdelivery-shipping-for-woocommerce',
        false,
        dirname( plugin_basename( __FILE__ ) ) . '/languages'
    );
}
add_action( 'init', 'veezdelivery_load_textdomain' );

// Check if WooCommerce is active
$veezdelivery_active_plugins = (array) get_option( 'active_plugins', array() );
if ( is_multisite() ) {
    $veezdelivery_active_plugins = array_merge( $veezdelivery_active_plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
}
if ( ! in_array( 'woocommerce/woocommerce.php', $veezdelivery_active_plugins, true ) ) {
    return;
}

// Prevent collision or fatal error if another copy/folder is already active
if ( defined( 'VEEZDELIVERY_VERSION' ) ) {
    return;
}

define( 'VEEZDELIVERY_VERSION', '2.3.1' );
if ( ! defined( 'VEEZDELIVERY_PLUGIN_DIR' ) ) {
    define( 'VEEZDELIVERY_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
}
if ( ! defined( 'VEEZDELIVERY_PLUGIN_URL' ) ) {
    define( 'VEEZDELIVERY_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
}

// Backward-compatible alias constants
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
if ( ! function_exists( 'veezdelivery_init_modules' ) ) {
    function veezdelivery_init_modules() {
        // Verify WooCommerce is active and fully loaded
        if ( ! class_exists( 'WooCommerce' ) ) {
            return;
        }

        // Modular core classes
        require_once VEEZ_PLUGIN_DIR . 'includes/class-veezdelivery-sentry.php';
        require_once VEEZ_PLUGIN_DIR . 'includes/class-veezdelivery-country-rules.php';
        require_once VEEZ_PLUGIN_DIR . 'includes/trait-veezdelivery-api-recipients.php';
        require_once VEEZ_PLUGIN_DIR . 'includes/class-veezdelivery-api.php';
        require_once VEEZ_PLUGIN_DIR . 'includes/class-wc-integration-veezdelivery.php';
        require_once VEEZ_PLUGIN_DIR . 'includes/class-wc-shipping-veezdelivery.php';
        require_once VEEZ_PLUGIN_DIR . 'includes/class-veezdelivery-webhook.php';
        require_once VEEZ_PLUGIN_DIR . 'includes/class-veezdelivery-cron.php';
        require_once VEEZ_PLUGIN_DIR . 'includes/class-veezdelivery-tracking.php';
        require_once VEEZ_PLUGIN_DIR . 'includes/class-veezdelivery-checkout.php';
        require_once VEEZ_PLUGIN_DIR . 'includes/class-veezdelivery-order-dispatcher.php';
        require_once VEEZ_PLUGIN_DIR . 'includes/class-veezdelivery-custom-status.php';

        // Instantiate active modules & listeners
        new VeezDelivery_Webhook();
        new VeezDelivery_Cron();
        new VeezDelivery_Tracking();
        new VeezDelivery_Checkout();

        // Initialize static event dispatchers and custom statuses
        VeezDelivery_Sentry::init();
        VeezDelivery_Order_Dispatcher::init();
        VeezDelivery_Custom_Status::init();
    }
    add_action( 'plugins_loaded', 'veezdelivery_init_modules' );
}

/**
 * Register Shipping Method into WooCommerce
 */
if ( ! function_exists( 'veezdelivery_shipping_init' ) ) {
    function veezdelivery_shipping_init() {
        if ( ! class_exists( 'WC_Shipping_Method' ) ) {
            return;
        }
    }
    add_action( 'woocommerce_shipping_init', 'veezdelivery_shipping_init' );
}

if ( ! function_exists( 'veezdelivery_add_shipping_method' ) ) {
    function veezdelivery_add_shipping_method( $methods ) {
        $methods['veezdelivery_shipping'] = 'VeezDelivery_Shipping_Method';
        return $methods;
    }
    add_filter( 'woocommerce_shipping_methods', 'veezdelivery_add_shipping_method' );
}

/**
 * Register global Integration settings tab under WooCommerce -> Ajustes -> Integración
 */
if ( ! function_exists( 'veezdelivery_add_integration' ) ) {
    function veezdelivery_add_integration( $integrations ) {
        $integrations[] = 'VeezDelivery_Integration';
        return $integrations;
    }
    add_filter( 'woocommerce_integrations', 'veezdelivery_add_integration' );
}

/**
 * Deactivation Hook: Clear scheduled Cron tasks
 */
if ( ! function_exists( 'veezdelivery_deactivation_cleanup' ) ) {
    function veezdelivery_deactivation_cleanup() {
        if ( class_exists( 'VeezDelivery_Cron' ) ) {
            VeezDelivery_Cron::clear_scheduled_events();
        }
    }
    register_deactivation_hook( __FILE__, 'veezdelivery_deactivation_cleanup' );
}
