<?php
/**
 * VeezDelivery Shipping Method Class
 *
 * Clean Architecture modularized shipping method class composing:
 * - VeezDelivery_Shipping_Warehouse_Trait (Warehouse & address resolution)
 * - VeezDelivery_Shipping_Admin_Trait (Admin form fields & options persistence)
 * - VeezDelivery_Shipping_Calculator_Trait (Rate quoting & shipping calculations)
 *
 * @package VeezDelivery_Shipping
 */

if (!defined('ABSPATH')) {
    exit;
}

// Load modular traits
require_once __DIR__ . '/trait-veezdelivery-shipping-warehouse.php';
require_once __DIR__ . '/trait-veezdelivery-shipping-admin.php';
require_once __DIR__ . '/trait-veezdelivery-shipping-calculator.php';

class VeezDelivery_Shipping_Method extends WC_Shipping_Method {

    use VeezDelivery_Shipping_Warehouse_Trait;
    use VeezDelivery_Shipping_Admin_Trait;
    use VeezDelivery_Shipping_Calculator_Trait;

    /**
     * Test mode status.
     * @var string
     */
    public $test_mode;

    /**
     * API Key.
     * @var string
     */
    public $api_key;

    /**
     * API Secret.
     * @var string
     */
    public $api_secret;

    /**
     * Test API Key.
     * @var string
     */
    public $test_api_key;

    /**
     * API URL.
     * @var string
     */
    public $api_url;

    /**
     * Warehouse ID.
     * @var string
     */
    public $warehouse_id;

    /**
     * Warehouse Name.
     * @var string
     */
    public $warehouse_name;

    /**
     * Warehouse Address.
     * @var string
     */
    public $warehouse_address;

    /**
     * Warehouse Latitude.
     * @var float
     */
    public $warehouse_lat;

    /**
     * Warehouse Longitude.
     * @var float
     */
    public $warehouse_lng;

    /**
     * Handling fee.
     * @var float
     */
    public $handling_fee;

    /**
     * Preparation time in minutes.
     * @var int
     */
    public $prep_time_mins;

    /**
     * Auto dispatch status.
     * @var string
     */
    public $auto_dispatch;

    /**
     * Whether to display estimated delivery minutes next to shipping rate labels.
     * @var string
     */
    public $show_estimated_time;

    /**
     * Allowed vehicle types for this zone.
     * @var array
     */
    public $allowed_cartypes = array();

    /**
     * Cutoff time for same-day delivery.
     * @var string
     */
    public $cutoff_time = '';

    /**
     * Error message during warehouse load.
     * @var string
     */
    public $warehouse_error = '';

    /**
     * Constructor.
     *
     * @param int $instance_id Shipping zone instance ID.
     */
    public function __construct($instance_id = 0) {
        $this->id                 = 'veezdelivery_shipping';
        $this->instance_id        = absint($instance_id);
        $this->method_title       = __('VeezDelivery – Envíos Express', 'veezdelivery-shipping-for-woocommerce');
        $this->method_description = __('Calcula tarifas de envío en tiempo real y asigna repartidores automáticamente según peso y reglas de flota.', 'veezdelivery-shipping-for-woocommerce');
        $this->supports           = array(
            'shipping-zones',
            'instance-settings',
            'instance-settings-modal',
        );

        $this->init();
    }

    /**
     * Initialize Settings and Form Fields.
     */
    public function init() {
        $this->init_form_fields();
        $this->init_instance_form_fields();
        $this->init_settings();
        $this->init_instance_settings();

        // Global integration settings
        $this->enabled      = $this->get_integration_option('enabled', 'yes');
        $this->test_mode    = $this->get_integration_option('test_mode', 'no');
        $this->api_key      = $this->get_integration_option('api_key');
        $this->api_secret   = $this->get_integration_option('api_secret');
        $this->test_api_key = $this->get_integration_option('test_api_key');
        $this->api_url      = 'https://api.veez.cl/api/v1';

        // Shipping-specific settings
        $this->title = 'Veez';
        if ($this->instance_id) {
            $this->warehouse_id      = strval(get_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_id', $this->get_option('warehouse_id', '')));
            $this->warehouse_name    = strval(get_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_name', $this->get_option('warehouse_name', '')));
            $this->warehouse_address = strval(get_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_address', $this->get_option('warehouse_address', '')));
            $this->warehouse_lat     = floatval(get_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_lat', $this->get_option('warehouse_lat', 0)));
            $this->warehouse_lng     = floatval(get_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_lng', $this->get_option('warehouse_lng', 0)));
            $this->handling_fee      = floatval(get_option('veezdelivery_instance_' . $this->instance_id . '_handling_fee', $this->get_option('handling_fee', 0)));
            $saved_prep              = get_option('veezdelivery_instance_' . $this->instance_id . '_prep_time_mins', $this->get_option('prep_time_mins', null));
            $this->prep_time_mins    = ($saved_prep !== null && $saved_prep !== '') ? intval($saved_prep) : null;
            $this->cutoff_time       = strval(get_option('veezdelivery_instance_' . $this->instance_id . '_cutoff_time', $this->get_option('cutoff_time', '')));
            $saved_ct                = get_option('veezdelivery_instance_' . $this->instance_id . '_allowed_cartypes', null);
            $this->allowed_cartypes  = is_array($saved_ct) ? $saved_ct : (array) $this->get_option('allowed_cartypes', array());
            $this->auto_dispatch       = strval(get_option('veezdelivery_instance_' . $this->instance_id . '_auto_dispatch', $this->get_option('auto_dispatch', 'yes')));
            $this->show_estimated_time = strval(get_option('veezdelivery_instance_' . $this->instance_id . '_show_estimated_time', $this->get_option('show_estimated_time', 'yes')));
        } else {
            $this->warehouse_id        = strval($this->get_option('warehouse_id', ''));
            $this->warehouse_name      = strval($this->get_option('warehouse_name', ''));
            $this->warehouse_address   = strval($this->get_option('warehouse_address', ''));
            $this->warehouse_lat       = floatval($this->get_option('warehouse_lat', 0));
            $this->warehouse_lng       = floatval($this->get_option('warehouse_lng', 0));
            $this->handling_fee        = floatval($this->get_option('handling_fee', 0));
            $saved_prep                = $this->get_option('prep_time_mins', null);
            $this->prep_time_mins      = ($saved_prep !== null && $saved_prep !== '') ? intval($saved_prep) : null;
            $this->cutoff_time         = strval($this->get_option('cutoff_time', ''));
            $this->allowed_cartypes    = (array) $this->get_option('allowed_cartypes', array());
            $this->auto_dispatch       = strval($this->get_option('auto_dispatch', 'yes'));
            $this->show_estimated_time = strval($this->get_option('show_estimated_time', 'yes'));
        }

        add_action('woocommerce_update_options_shipping_' . $this->id, array($this, 'process_admin_options'));
    }
}

class_alias( 'VeezDelivery_Shipping_Method', 'WC_Shipping_VeezDelivery' );
