<?php
/**
 * VeezDelivery Shipping Calculator Trait
 *
 * Handles destination parsing, payload preparation, API quote fetching, and rate registration.
 *
 * @package VeezDelivery_Shipping
 */

if (!defined('ABSPATH')) {
    exit;
}

trait VeezDelivery_Shipping_Calculator_Trait {

    /**
     * Calculate Real-time Shipping Rates via VeezDelivery API.
     *
     * @param array $package Shipping package.
     */
    public function calculate_shipping($package = array()) {
        // Validate if integration or shipping method is enabled globally
        if ($this->enabled !== 'yes') {
            return;
        }

        $dest_address = '';
        $addr1 = !empty($package['destination']['address']) ? $package['destination']['address'] : '';
        if (empty($addr1) && !empty($package['destination']['address_1'])) {
            $addr1 = $package['destination']['address_1'];
        }
        if (!empty($addr1)) {
            $dest_address .= $addr1 . ', ';
        }
        if (!empty($package['destination']['address_2'])) {
            $dest_address .= $package['destination']['address_2'] . ', ';
        }
        if (!empty($package['destination']['city'])) {
            $dest_address .= $package['destination']['city'] . ', ';
        }
        if (!empty($package['destination']['state'])) {
            $dest_address .= $package['destination']['state'] . ', ';
        }
        if (!empty($package['destination']['postcode'])) {
            $dest_address .= $package['destination']['postcode'] . ', ';
        }
        if (!empty($package['destination']['country'])) {
            $dest_address .= $package['destination']['country'];
        }

        $dest_address = trim($dest_address, ', ');
        if (empty($dest_address)) {
            return;
        }

        // Extraer peso acumulado y clases de envío del carrito
        $total_weight = 0;
        $shipping_classes = array();
        $items_payload = array();

        if (!empty($package['contents'])) {
            foreach ($package['contents'] as $item) {
                $product = $item['data'] ?? null;
                if ($product) {
                    $weight = floatval($product->get_weight() ?: 0);
                    $qty = intval($item['quantity'] ?? 1);
                    $total_weight += ($weight * $qty);

                    $shipping_class = $product->get_shipping_class();
                    if (!empty($shipping_class)) {
                        $shipping_classes[] = $shipping_class;
                    }

                    $items_payload[] = array(
                        'name'           => $product->get_name(),
                        'quantity'       => $qty,
                        'weight'         => $weight,
                        'shipping_class' => $shipping_class
                    );
                }
            }
        }

        // Validar que el caché local y las bodegas correspondan a la API Key activa
        if (class_exists('VeezDelivery_API')) {
            VeezDelivery_API::ensure_account_context_fresh();
        }

        // RECUPERAR BODEGA FÍSICA Y COORDENADAS DESDE BASE DE DATOS DE WORDPRESS
        $origin_address = '';
        $origin_lat = 0;
        $origin_lng = 0;
        $warehouse_id = '';
        $allowed_cartypes = array();
        $prep_time_mins = $this->prep_time_mins;
        $cutoff_time = $this->cutoff_time;

        if ($this->instance_id) {
            $origin_address = get_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_address', '');
            $origin_lat = floatval(get_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_lat', 0));
            $origin_lng = floatval(get_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_lng', 0));
            $warehouse_id = get_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_id', '');
            $allowed_cartypes = get_option('veezdelivery_instance_' . $this->instance_id . '_allowed_cartypes', array());
            $instance_prep = get_option('veezdelivery_instance_' . $this->instance_id . '_prep_time_mins', null);
            if ($instance_prep !== null && $instance_prep !== '') {
                $prep_time_mins = intval($instance_prep);
            }
            $instance_cutoff = get_option('veezdelivery_instance_' . $this->instance_id . '_cutoff_time', null);
            if (!empty($instance_cutoff)) {
                $cutoff_time = $instance_cutoff;
            }
        }

        if (empty($warehouse_id)) {
            $warehouse_id = $this->get_option('warehouse_id', '');
        }
        if (empty($origin_address)) {
            $origin_address = $this->get_option('warehouse_address', '');
        }
        if (empty($origin_lat) || empty($origin_lng)) {
            $origin_lat = floatval($this->get_option('warehouse_lat', 0));
            $origin_lng = floatval($this->get_option('warehouse_lng', 0));
        }
        if (empty($allowed_cartypes)) {
            $allowed_cartypes = $this->get_option('allowed_cartypes', array());
        }

        // Si aún no hay bodega física configurada para la zona, no cotizar (requiere bodega física)
        if (empty($warehouse_id)) {
            $api_client = new VeezDelivery_API();
            $api_client->log('No se pudo cotizar envío: No hay bodega física seleccionada para la zona de despacho.', 'notice');
            return;
        }

        // Resolver datos completos de la bodega dinámicamente desde VeezDelivery
        $wh_data = $this->get_warehouse_data($warehouse_id);
        if ($wh_data) {
            $origin_address = !empty($wh_data['address']) ? $wh_data['address'] : $origin_address;
            $origin_lat     = floatval($wh_data['lat'] ?? $wh_data['latitude'] ?? $origin_lat);
            $origin_lng     = floatval($wh_data['lng'] ?? $wh_data['longitude'] ?? $origin_lng);
            if (isset($wh_data['prep_time_mins']) && $wh_data['prep_time_mins'] !== null && $wh_data['prep_time_mins'] !== '') {
                $prep_time_mins = intval($wh_data['prep_time_mins']);
            }
            if (!empty($wh_data['cutoff_time'])) {
                $cutoff_time = $wh_data['cutoff_time'];
            }
        }

        $raw_max_dist = $this->get_option('max_distance_km', '');
        $max_distance_km = (is_numeric($raw_max_dist) && floatval($raw_max_dist) > 0) ? floatval($raw_max_dist) : null;

        $body_data = array(
            'destination'      => $dest_address,
            'origin'           => !empty($origin_address) ? $origin_address : null,
            'warehouse_id'     => $warehouse_id,
            'total_weight'     => $total_weight,
            'shipping_classes' => array_unique($shipping_classes),
            'items'            => $items_payload,
            'handling_fee'     => $this->handling_fee,
            'prep_time_mins'   => $prep_time_mins,
            'cutoff_time'      => $cutoff_time,
            'allowed_cartypes' => (!empty($allowed_cartypes) && is_array($allowed_cartypes)) ? array_values($allowed_cartypes) : null,
            'max_distance_km'  => $max_distance_km,
            'test_mode'        => ($this->test_mode === 'yes')
        );

        if (!empty($origin_lat) && !empty($origin_lng)) {
            $body_data['origin_lat'] = $origin_lat;
            $body_data['origin_lng'] = $origin_lng;
            $body_data['origin_coords'] = array(
                'lat' => $origin_lat,
                'lng' => $origin_lng
            );
        }

        // Call our standard API Client
        $api_client = new VeezDelivery_API();
        $response = $api_client->get_shipping_quote($body_data);

        if (is_wp_error($response)) {
            $api_client->log('Failed to fetch shipping quote: ' . $response->get_error_message(), 'error');
            return;
        }

        if (empty($response['success']) || empty($response['rates'])) {
            $api_client->log('No rates returned or quote was unsuccessful: ' . wp_json_encode($response), 'warning');
            return;
        }

        $test_badge = ($this->test_mode === 'yes') ? ' [TEST]' : '';
        $normalized_allowed = (!empty($allowed_cartypes) && is_array($allowed_cartypes))
            ? array_map('strtolower', array_map('strval', $allowed_cartypes))
            : array();

        $show_estimated_time = $this->instance_id
            ? strval(get_option('veezdelivery_instance_' . $this->instance_id . '_show_estimated_time', $this->get_option('show_estimated_time', 'yes')))
            : strval($this->get_option('show_estimated_time', 'yes'));

        foreach ($response['rates'] as $rate) {
            // Omitir vehículos que no sean aptos para esta entrega (ej: Moto/Bici que exceden distancia)
            if (isset($rate['eligible']) && !$rate['eligible']) {
                continue;
            }

            // Filtrar vehículos permitidos para esta zona si se seleccionaron
            if (!empty($normalized_allowed)) {
                $rate_key = strtolower(strval($rate['id'] ?? ''));
                if (!in_array($rate_key, $normalized_allowed, true)) {
                    continue;
                }
            }

            $rate_cost = floatval($rate['cost']) + $this->handling_fee;
            $duration_text = ('yes' === $show_estimated_time && !empty($rate['estimated_minutes']))
                ? ' (~' . $rate['estimated_minutes'] . ' min)'
                : '';
            $rate_label = $this->title . $test_badge . ' - ' . $rate['name'] . $duration_text;

            $this->add_rate(array(
                'id'        => $this->id . '_' . $rate['id'],
                'label'     => $rate_label,
                'cost'      => $rate_cost,
                'meta_data' => array(
                    'rate_id'           => $rate['id'],
                    'estimated_minutes' => $rate['estimated_minutes'] ?? null,
                    'distance_km'       => $rate['distance_km'] ?? null,
                    'is_test'           => ($this->test_mode === 'yes')
                ),
            ));
        }
    }
}
