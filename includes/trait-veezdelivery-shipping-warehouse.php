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
     * Solo permite bodegas físicas reales registradas en VeezDelivery.
     *
     * @return array
     */
    public function get_warehouse_options() {
        $options = array(
            '' => __('— Selecciona una Bodega de Despacho —', 'veezdelivery-shipping-for-woocommerce'),
        );

        // 0. Validar que el caché local corresponda a la API Key y modo activos
        if (class_exists('VeezDelivery_API')) {
            VeezDelivery_API::ensure_account_context_fresh();
        }

        // 1. Recuperar listado de bodegas desde el transient; si expiró, consultar la API primero
        $cached_warehouses = get_transient('veezdelivery_warehouses_cache');
        $warehouses        = false;

        if (false !== $cached_warehouses && is_array($cached_warehouses)) {
            $warehouses = $cached_warehouses;
        } elseif (class_exists('VeezDelivery_API')) {
            $api_client = new VeezDelivery_API();
            $response   = $api_client->get_warehouses();

            if (!is_wp_error($response) && !empty($response['success'])) {
                $warehouses = isset($response['warehouses']) && is_array($response['warehouses'])
                    ? $response['warehouses']
                    : array();
                update_option('veezdelivery_warehouses_list', $warehouses, false);
                set_transient('veezdelivery_warehouses_cache', $warehouses, 12 * HOUR_IN_SECONDS);
            } else {
                $this->warehouse_error = is_wp_error($response) ? $response->get_error_message() : ($response['error'] ?? 'No se pudieron sincronizar las bodegas');
                // Solo usar respaldo local en wp_options si falló la consulta a la API
                $db_warehouses = get_option('veezdelivery_warehouses_list', array());
                if (is_array($db_warehouses) && !empty($db_warehouses)) {
                    $warehouses = $db_warehouses;
                }
            }
        }

        // Agregar bodegas al listado de opciones con horario de corte y tiempo de preparación
        if (is_array($warehouses) && !empty($warehouses)) {
            foreach ($warehouses as $wh) {
                $wh_id = strval($wh['id']);
                $wh_name = !empty($wh['name']) ? $wh['name'] : 'Bodega ' . $wh_id;
                $wh_addr = !empty($wh['address']) ? $wh['address'] : __('Sin Dirección', 'veezdelivery-shipping-for-woocommerce');
                $wh_cutoff = !empty($wh['cutoff_time']) ? $wh['cutoff_time'] . ' hrs' : '';
                $wh_prep = (isset($wh['prep_time_mins']) && $wh['prep_time_mins'] !== null && $wh['prep_time_mins'] !== '') ? intval($wh['prep_time_mins']) . ' min' : '';
                $extra_info = array();
                if (!empty($wh_cutoff)) {
                    $extra_info[] = 'Corte: ' . $wh_cutoff;
                }
                if (!empty($wh_prep)) {
                    $extra_info[] = 'Prep: ' . $wh_prep;
                }
                $extra_str = !empty($extra_info) ? ' — ' . implode(' | ', $extra_info) : '';
                $options[$wh_id] = sprintf('%s (%s)%s', $wh_name, $wh_addr, $extra_str);
            }
        } else {
            $options[''] = __('⚠️ No hay bodegas registradas. Agrega una bodega en el panel de VeezDelivery.', 'veezdelivery-shipping-for-woocommerce');
        }

        // 2. RECUPERACIÓN DE RESGUARDO SOLO SI FALLÓ LA API:
        // Si la API no respondió (error de red/servidor), conservamos la bodega guardada en el select
        // para que no se pierda temporalmente. Si la API respondió correctamente, solo mostramos bodegas reales de la cuenta activa.
        if (!empty($this->warehouse_error) && $this->instance_id) {
            $saved_warehouse_id      = strval(get_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_id', ''));
            $saved_warehouse_name    = get_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_name', '');
            $saved_warehouse_address = get_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_address', '');

            if (empty($saved_warehouse_id)) {
                $instance_settings = get_option($this->get_instance_option_key(), array());
                if (!empty($instance_settings['warehouse_id'])) {
                    $saved_warehouse_id      = strval($instance_settings['warehouse_id']);
                    $saved_warehouse_name    = !empty($instance_settings['warehouse_name']) ? $instance_settings['warehouse_name'] : '';
                    $saved_warehouse_address = !empty($instance_settings['warehouse_address']) ? $instance_settings['warehouse_address'] : '';
                }
            }

            if (!empty($saved_warehouse_id) && !isset($options[$saved_warehouse_id])) {
                $label = (!empty($saved_warehouse_name) ? $saved_warehouse_name : 'Bodega ' . $saved_warehouse_id)
                       . (!empty($saved_warehouse_address) ? ' (' . $saved_warehouse_address . ')' : '');
                $options[$saved_warehouse_id] = $label;
            }
        }

        return $options;
    }

    /**
     * Get active vehicle types (cartypes) from VeezDelivery API or local cache.
     *
     * @return array
     */
    public function get_cartype_options() {
        $options = array();

        if (class_exists('VeezDelivery_API')) {
            VeezDelivery_API::ensure_account_context_fresh();
        }

        // 1. Recuperar listado de vehículos desde transient; si expiró, consultar API primero
        $cached_cartypes = get_transient('veezdelivery_cartypes_cache');
        $cartypes        = false;

        if (false !== $cached_cartypes && is_array($cached_cartypes)) {
            $cartypes = $cached_cartypes;
        } elseif (class_exists('VeezDelivery_API')) {
            $api_client = new VeezDelivery_API();
            $response   = $api_client->get_cartypes();

            if (!is_wp_error($response) && !empty($response['success'])) {
                $cartypes = isset($response['cartypes']) && is_array($response['cartypes'])
                    ? $response['cartypes']
                    : array();
                update_option('veezdelivery_cartypes_list', $cartypes, false);
                set_transient('veezdelivery_cartypes_cache', $cartypes, 12 * HOUR_IN_SECONDS);
            } else {
                $db_cartypes = get_option('veezdelivery_cartypes_list', array());
                if (is_array($db_cartypes) && !empty($db_cartypes)) {
                    $cartypes = $db_cartypes;
                }
            }
        }

        if (is_array($cartypes)) {
            foreach ($cartypes as $ct) {
                $id = is_array($ct) ? ($ct['id'] ?? '') : ($ct->id ?? '');
                $name = is_array($ct) ? ($ct['name'] ?? $id) : ($ct->name ?? $id);
                if (!empty($id)) {
                    $options[$id] = $name;
                }
            }
        }

        return $options;
    }

    /**
     * Get the details of a specific warehouse by its ID.
     *
     * @param string $warehouse_id Warehouse ID.
     * @return array|null Warehouse data or null.
     */
    public function get_warehouse_data($warehouse_id) {
        if (empty($warehouse_id)) {
            return null;
        }

        if (class_exists('VeezDelivery_API')) {
            VeezDelivery_API::ensure_account_context_fresh();
        }

        // 1. Recuperar inmediatamente desde el snapshot preguardado en la base de datos de WordPress
        if ($this->instance_id) {
            $snap = get_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_snapshot', null);
            if (is_array($snap) && !empty($snap['id']) && strval($snap['id']) === strval($warehouse_id)) {
                return $snap;
            }
        }

        $direct_wh = get_option('veezdelivery_selected_warehouse_' . $warehouse_id, null);
        if (is_array($direct_wh) && !empty($direct_wh['id']) && strval($direct_wh['id']) === strval($warehouse_id)) {
            return $direct_wh;
        }

        $warehouses = get_option('veezdelivery_warehouses_list', array());
        if (empty($warehouses)) {
            $warehouses = get_transient('veezdelivery_warehouses_cache');
        }

        if (is_array($warehouses)) {
            foreach ($warehouses as $wh) {
                if (strval($wh['id']) === strval($warehouse_id)) {
                    return $wh;
                }
            }
        }

        if (class_exists('VeezDelivery_API')) {
            $api_client = new VeezDelivery_API();
            $response = $api_client->get_warehouses();
            if (!is_wp_error($response) && !empty($response['success']) && !empty($response['warehouses'])) {
                update_option('veezdelivery_warehouses_list', $response['warehouses'], false);
                set_transient('veezdelivery_warehouses_cache', $response['warehouses'], 12 * HOUR_IN_SECONDS);
                foreach ($response['warehouses'] as $wh) {
                    if (strval($wh['id']) === strval($warehouse_id)) {
                        return $wh;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Get the physical address of a specific warehouse by its ID.
     *
     * @param string $warehouse_id Warehouse ID.
     * @return string|null Address string or null if not found.
     */
    public function get_warehouse_address($warehouse_id) {
        $wh = $this->get_warehouse_data($warehouse_id);
        return (!empty($wh) && !empty($wh['address'])) ? $wh['address'] : null;
    }
}
