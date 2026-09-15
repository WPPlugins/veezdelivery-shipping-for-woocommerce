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

        // RECUPERAR DIRECCIÓN DE ORIGEN FÍSICA Y COORDENADAS DIRECTAMENTE DE LA BASE DE DATOS DE WORDPRESS
        $origin_address = '';
        $origin_lat = 0;
        $origin_lng = 0;
        $warehouse_id = '';

        if ($this->instance_id) {
            $origin_address = get_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_address', '');
            $origin_lat = floatval(get_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_lat', 0));
            $origin_lng = floatval(get_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_lng', 0));
            $warehouse_id = get_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_id', '');
        }

        if (empty($origin_address)) {
            $origin_address = $this->get_option('warehouse_address', '');
        }
        if (empty($origin_lat) || empty($origin_lng)) {
            $origin_lat = floatval($this->get_option('warehouse_lat', 0));
            $origin_lng = floatval($this->get_option('warehouse_lng', 0));
        }
        if (empty($warehouse_id)) {
            $warehouse_id = $this->get_option('warehouse_id', '');
        }

        // Si faltan coordenadas pero hay bodega o dirección, consultar la lista guardada en base de datos
        if (empty($origin_lat) || empty($origin_lng)) {
            $cached_warehouses = get_option('veezdelivery_warehouses_list', array());
            if (is_array($cached_warehouses) && !empty($cached_warehouses)) {
                foreach ($cached_warehouses as $wh) {
                    $wh_id = is_array($wh) ? ($wh['id'] ?? '') : ($wh->id ?? '');
                    $wh_addr = is_array($wh) ? ($wh['address'] ?? '') : ($wh->address ?? '');
                    if ((!empty($warehouse_id) && strval($wh_id) === strval($warehouse_id)) ||
                        (!empty($origin_address) && !empty($wh_addr) && stripos($wh_addr, $origin_address) !== false)) {
                        $origin_lat = floatval(is_array($wh) ? ($wh['lat'] ?? $wh['latitude'] ?? 0) : ($wh->lat ?? $wh->latitude ?? 0));
                        $origin_lng = floatval(is_array($wh) ? ($wh['lng'] ?? $wh['longitude'] ?? 0) : ($wh->lng ?? $wh->longitude ?? 0));
                        if (empty($origin_address) && !empty($wh_addr)) {
                            $origin_address = $wh_addr;
                        }
                        break;
                    }
                }
            }
        }

        if (empty($origin_address)) {
            $origin_address = $this->get_default_store_address();
        }

        $body_data = array(
            'destination'      => $dest_address,
            'origin'           => !empty($origin_address) ? $origin_address : null,
            'total_weight'     => $total_weight,
            'shipping_classes' => array_unique($shipping_classes),
            'items'            => $items_payload,
            'handling_fee'     => $this->handling_fee,
            'prep_time_mins'   => $this->prep_time_mins,
            'test_mode'        => ($this->test_mode === 'yes')
        );

        if (!empty($warehouse_id)) {
            $body_data['warehouse_id'] = $warehouse_id;
        }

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

        foreach ($response['rates'] as $rate) {
            // Omitir vehículos que no sean aptos para esta entrega (ej: Moto/Bici que exceden distancia)
            if (isset($rate['eligible']) && !$rate['eligible']) {
                continue;
            }

            $rate_cost = floatval($rate['cost']) + $this->handling_fee;
            $duration_text = !empty($rate['estimated_minutes']) ? ' (~' . $rate['estimated_minutes'] . ' min)' : '';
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
