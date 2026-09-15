<?php
/**
 * VeezDelivery Shipping Warehouse Trait
 *
 * Handles warehouse retrieval, store address formatting, and local database caching.
 *
 * @package VeezDelivery_Shipping
 */

if (!defined('ABSPATH')) {
    exit;
}

trait VeezDelivery_Shipping_Warehouse_Trait {

    /**
     * Get WooCommerce global store address formatted as a single line string.
     *
     * @return string
     */
    public function get_default_store_address() {
        $address_1 = get_option('woocommerce_store_address', '');
        $address_2 = get_option('woocommerce_store_address_2', '');
        $city      = get_option('woocommerce_store_city', '');
        $postcode  = get_option('woocommerce_store_postcode', '');
        $country   = get_option('woocommerce_store_country', '');

        $state = '';
        if (strpos($country, ':') !== false) {
            list($country, $state) = explode(':', $country);
        }

        $address_parts = array_filter(array($address_1, $address_2, $city, $state, $postcode, $country));
        return implode(', ', $address_parts);
    }

    /**
     * Get the list of warehouses from VeezDelivery API or WordPress Database to populate dropdown options.
     *
     * @return array
     */
    public function get_warehouse_options() {
        $options = array(
            '' => __('Usar Dirección de la Tienda (WooCommerce)', 'veezdelivery-shipping-for-woocommerce'),
        );

        // 1. Recuperar listado de bodegas guardado en la base de datos de WordPress o caché
        $db_warehouses = get_option('veezdelivery_warehouses_list', array());
        $cached_warehouses = get_transient('veezdelivery_warehouses_cache');
        
        $warehouses = !empty($cached_warehouses) && is_array($cached_warehouses) 
            ? $cached_warehouses 
            : (!empty($db_warehouses) && is_array($db_warehouses) ? $db_warehouses : false);

        if (empty($warehouses) && class_exists('VeezDelivery_API')) {
            $api_client = new VeezDelivery_API();
            $response = $api_client->request('woocommerce/warehouses', 'GET');

            if (!is_wp_error($response) && !empty($response['success']) && !empty($response['warehouses'])) {
                $warehouses = $response['warehouses'];
                update_option('veezdelivery_warehouses_list', $warehouses, false);
                set_transient('veezdelivery_warehouses_cache', $warehouses, 12 * HOUR_IN_SECONDS);
            } else {
                $this->warehouse_error = is_wp_error($response) ? $response->get_error_message() : ($response['error'] ?? 'No se pudieron sincronizar las bodegas');
            }
        }

        // Agregar bodegas al listado de opciones
        if (is_array($warehouses)) {
            foreach ($warehouses as $wh) {
                $wh_id = strval($wh['id']);
                $wh_name = !empty($wh['name']) ? $wh['name'] : 'Bodega ' . $wh_id;
                $wh_addr = !empty($wh['address']) ? $wh['address'] : __('Sin Dirección', 'veezdelivery-shipping-for-woocommerce');
                $options[$wh_id] = $wh_name . ' (' . $wh_addr . ')';
            }
        }

        // 2. RECUPERACIÓN OBLIGATORIA DESDE BASE DE DATOS DE WORDPRESS:
        // Si hay una bodega previamente guardada para esta instancia en la base de datos de WordPress,
        // aseguramos que SIEMPRE exista en $options con su clave exacta para que el select nunca cambie solo.
        $saved_warehouse_id = '';
        $saved_warehouse_name = '';
        $saved_warehouse_address = '';

        if ($this->instance_id) {
            $saved_warehouse_id = strval(get_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_id', ''));
            $saved_warehouse_name = get_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_name', '');
            $saved_warehouse_address = get_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_address', '');

            if (empty($saved_warehouse_id)) {
                $instance_settings = get_option($this->get_instance_option_key(), array());
                if (!empty($instance_settings['warehouse_id'])) {
                    $saved_warehouse_id = strval($instance_settings['warehouse_id']);
                    $saved_warehouse_name = !empty($instance_settings['warehouse_name']) ? $instance_settings['warehouse_name'] : '';
                    $saved_warehouse_address = !empty($instance_settings['warehouse_address']) ? $instance_settings['warehouse_address'] : '';
                }
            }
        }

        if (!empty($saved_warehouse_id) && !isset($options[$saved_warehouse_id])) {
            $label = (!empty($saved_warehouse_name) ? $saved_warehouse_name : 'Bodega ' . $saved_warehouse_id) 
                   . (!empty($saved_warehouse_address) ? ' (' . $saved_warehouse_address . ')' : '');
            $options[$saved_warehouse_id] = $label;
        }

        return $options;
    }

    /**
     * Get the physical address of a specific warehouse by its ID.
     *
     * @param string $warehouse_id Warehouse ID.
     * @return string|null Physical address or null.
     */
    public function get_warehouse_address($warehouse_id) {
        if (empty($warehouse_id)) {
            return null;
        }

        // Primero buscar en base de datos local
        $warehouses = get_option('veezdelivery_warehouses_list', array());
        if (empty($warehouses)) {
            $warehouses = get_transient('veezdelivery_warehouses_cache');
        }

        if (is_array($warehouses)) {
            foreach ($warehouses as $wh) {
                if (strval($wh['id']) === strval($warehouse_id)) {
                    return !empty($wh['address']) ? $wh['address'] : null;
                }
            }
        }

        // Si no está en BD local, consultar API
        if (class_exists('VeezDelivery_API')) {
            $api_client = new VeezDelivery_API();
            $response = $api_client->request('woocommerce/warehouses', 'GET');

            if (!is_wp_error($response) && !empty($response['success']) && !empty($response['warehouses'])) {
                update_option('veezdelivery_warehouses_list', $response['warehouses'], false);
                set_transient('veezdelivery_warehouses_cache', $response['warehouses'], 12 * HOUR_IN_SECONDS);
                foreach ($response['warehouses'] as $wh) {
                    if (strval($wh['id']) === strval($warehouse_id)) {
                        return !empty($wh['address']) ? $wh['address'] : null;
                    }
                }
            }
        }

        return null;
    }
}
