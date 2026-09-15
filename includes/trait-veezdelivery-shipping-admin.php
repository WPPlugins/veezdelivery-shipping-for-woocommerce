<?php
/**
 * VeezDelivery Shipping Admin Trait
 *
 * Handles admin form field definitions, settings retrieval, and database persistence.
 *
 * @package VeezDelivery_Shipping
 */

if (!defined('ABSPATH')) {
    exit;
}

trait VeezDelivery_Shipping_Admin_Trait {

    /**
     * Get integration option with fallback to shipping method settings.
     *
     * @param string $key     Option key.
     * @param mixed  $default Default value.
     * @return mixed
     */
    public function get_integration_option($key, $default = '') {
        $integration_settings = get_option('woocommerce_veezdelivery_integration_settings', array());
        if (isset($integration_settings[$key]) && $integration_settings[$key] !== '') {
            return $integration_settings[$key];
        }
        return $this->get_option($key, $default);
    }

    /**
     * Define form fields structure.
     */
    public function get_shipping_fields_definition() {
        $warehouse_options = $this->get_warehouse_options();
        $warehouse_desc = __('Selecciona el origen físico desde donde se retirarán los productos para esta zona de envío. Puedes elegir usar la dirección principal de tu tienda WooCommerce o una de tus bodegas físicas registradas en la plataforma VeezDelivery.', 'veezdelivery-shipping-for-woocommerce');
        
        if (!empty($this->warehouse_error)) {
            $warehouse_desc .= '<br><strong style="color: #dc2626;">⚠️ Nota de la API de Veez: ' . esc_html($this->warehouse_error) . '</strong>';
        }

        return array(
            'warehouse_id' => array(
                'title'       => __('Origen de Despacho (Bodega)', 'veezdelivery-shipping-for-woocommerce'),
                'type'        => 'select',
                'description' => $warehouse_desc,
                'default'     => '',
                'options'     => $warehouse_options,
                'desc_tip'    => false,
            ),
            'prep_time_mins' => array(
                'title'       => __('Tiempo de Preparación (Minutos)', 'veezdelivery-shipping-for-woocommerce'),
                'type'        => 'number',
                'description' => __('Tiempo estimado en minutos para preparar el paquete antes del despacho.', 'veezdelivery-shipping-for-woocommerce'),
                'default'     => '15',
                'desc_tip'    => true,
                'custom_attributes' => array(
                    'min' => '0',
                    'step' => '1',
                ),
            ),
            'handling_fee' => array(
                'title'       => __('Comisión o Cargo Extra Fijo (Opcional)', 'veezdelivery-shipping-for-woocommerce'),
                'type'        => 'price',
                'description' => __('Monto adicional a sumar a la tarifa calculada por manipulación.', 'veezdelivery-shipping-for-woocommerce'),
                'default'     => '0.00',
                'desc_tip'    => true,
            ),
            'auto_dispatch' => array(
                'title'   => __('Despacho Automático', 'veezdelivery-shipping-for-woocommerce'),
                'type'    => 'checkbox',
                'label'   => __('Crear y solicitar el repartidor automáticamente cuando el pedido pase a Procesando / Pagado', 'veezdelivery-shipping-for-woocommerce'),
                'default' => 'yes',
            ),
        );
    }

    /**
     * Define global form fields.
     */
    public function init_form_fields() {
        $this->form_fields = $this->get_shipping_fields_definition();
    }

    /**
     * Define instance form fields.
     */
    public function init_instance_form_fields() {
        $this->instance_form_fields = $this->get_shipping_fields_definition();
    }

    /**
     * Process and save shipping method settings directly in the WordPress database.
     */
    public function process_admin_options() {
        // Ejecutar guardado estándar de WooCommerce
        parent::process_admin_options();

        // 1. Obtener el ID de la bodega seleccionada
        $warehouse_id = $this->get_option('warehouse_id', '');
        $warehouse_name = '';
        $warehouse_address = '';
        $warehouse_lat = 0;
        $warehouse_lng = 0;

        if (!empty($warehouse_id)) {
            // Buscar la dirección física y coordenadas en base de datos local
            $warehouses = get_option('veezdelivery_warehouses_list', array());
            if (empty($warehouses)) {
                $warehouses = get_transient('veezdelivery_warehouses_cache');
            }

            if (is_array($warehouses)) {
                foreach ($warehouses as $wh) {
                    if (strval($wh['id']) === strval($warehouse_id)) {
                        $warehouse_name = !empty($wh['name']) ? $wh['name'] : 'Bodega ' . $warehouse_id;
                        $warehouse_address = !empty($wh['address']) ? $wh['address'] : '';
                        $warehouse_lat = floatval($wh['lat'] ?? $wh['latitude'] ?? 0);
                        $warehouse_lng = floatval($wh['lng'] ?? $wh['longitude'] ?? 0);
                        break;
                    }
                }
            }

            // Si aún no tenemos los datos, consultar la API de Veez
            if (empty($warehouse_address) && class_exists('VeezDelivery_API')) {
                $api_client = new VeezDelivery_API();
                $response = $api_client->request('woocommerce/warehouses', 'GET');
                if (!is_wp_error($response) && !empty($response['warehouses'])) {
                    update_option('veezdelivery_warehouses_list', $response['warehouses'], false);
                    set_transient('veezdelivery_warehouses_cache', $response['warehouses'], 12 * HOUR_IN_SECONDS);
                    foreach ($response['warehouses'] as $wh) {
                        if (strval($wh['id']) === strval($warehouse_id)) {
                            $warehouse_name = !empty($wh['name']) ? $wh['name'] : 'Bodega ' . $warehouse_id;
                            $warehouse_address = !empty($wh['address']) ? $wh['address'] : '';
                            $warehouse_lat = floatval($wh['lat'] ?? $wh['latitude'] ?? 0);
                            $warehouse_lng = floatval($wh['lng'] ?? $wh['longitude'] ?? 0);
                            break;
                        }
                    }
                }
            }
        } else {
            $warehouse_name = 'Tienda Principal (WooCommerce)';
            $warehouse_address = $this->get_default_store_address();
        }

        // 2. GUARDADO EXPLÍCITO EN LA BASE DE DATOS DE WORDPRESS (wp_options)
        if ($this->instance_id) {
            $option_key = $this->get_instance_option_key();
            $settings = get_option($option_key, array());
            $settings['warehouse_id'] = $warehouse_id;
            $settings['warehouse_name'] = $warehouse_name;
            $settings['warehouse_address'] = $warehouse_address;
            $settings['warehouse_lat'] = $warehouse_lat;
            $settings['warehouse_lng'] = $warehouse_lng;
            update_option($option_key, $settings);

            // Guardar opciones independientes para lectura directa e indestructible
            update_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_id', $warehouse_id, false);
            update_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_name', $warehouse_name, false);
            update_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_address', $warehouse_address, false);
            update_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_lat', $warehouse_lat, false);
            update_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_lng', $warehouse_lng, false);
        } else {
            $option_key = $this->get_option_key();
            $settings = get_option($option_key, array());
            $settings['warehouse_id'] = $warehouse_id;
            $settings['warehouse_name'] = $warehouse_name;
            $settings['warehouse_address'] = $warehouse_address;
            $settings['warehouse_lat'] = $warehouse_lat;
            $settings['warehouse_lng'] = $warehouse_lng;
            update_option($option_key, $settings);
        }

        // Limpiar el transient para asegurar coherencia
        delete_transient('veezdelivery_warehouses_cache');

        return true;
    }
}
