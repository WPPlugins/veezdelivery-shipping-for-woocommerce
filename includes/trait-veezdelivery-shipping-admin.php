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
        $cartype_options = $this->get_cartype_options();

        $warehouse_desc = __('Selecciona la bodega física registrada en VeezDelivery desde donde saldrán los despachos para esta zona.', 'veezdelivery-shipping-for-woocommerce');
        
        if (!empty($this->warehouse_error)) {
            $warehouse_desc .= '<br><strong style="color: #dc2626;">⚠️ Nota de la API de Veez: ' . esc_html($this->warehouse_error) . '</strong>';
        }

        // Recuperar bodega seleccionada de la instancia
        $current_warehouse_id = $this->instance_id ? strval(get_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_id', '')) : '';
        $wh = !empty($current_warehouse_id) ? $this->get_warehouse_data($current_warehouse_id) : null;

        $current_prep_time = null;
        $current_cutoff = null;
        $current_cartypes = array();

        if ($this->instance_id) {
            $saved_prep = get_option('veezdelivery_instance_' . $this->instance_id . '_prep_time_mins', null);
            if ($saved_prep !== null && $saved_prep !== '') {
                $current_prep_time = intval($saved_prep);
            }
            $saved_cutoff = get_option('veezdelivery_instance_' . $this->instance_id . '_cutoff_time', null);
            if (!empty($saved_cutoff)) {
                $current_cutoff = $saved_cutoff;
            }
            $current_cartypes = get_option('veezdelivery_instance_' . $this->instance_id . '_allowed_cartypes', array());
        }

        if (empty($current_cartypes)) {
            $saved_cartypes = $this->get_option('allowed_cartypes', array());
            if (!empty($saved_cartypes) && is_array($saved_cartypes)) {
                $current_cartypes = $saved_cartypes;
            }
        }

        // Si no está explícito en la instancia, heredar dinámicamente de los datos de la bodega en Veez
        if ($current_prep_time === null && $wh && isset($wh['prep_time_mins']) && $wh['prep_time_mins'] !== null) {
            $current_prep_time = intval($wh['prep_time_mins']);
        }
        if (empty($current_cutoff) && $wh && !empty($wh['cutoff_time'])) {
            $current_cutoff = $wh['cutoff_time'];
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
            'allowed_cartypes' => array(
                'title'       => __('Tipos de Vehículo Habilitados', 'veezdelivery-shipping-for-woocommerce'),
                'type'        => 'cartypes_switches',
                'description' => __('Activa los tipos de vehículos que estarán permitidos para despachar pedidos en esta zona. Si dejas todos desactivados, se permitirán todos los vehículos activos según su capacidad.', 'veezdelivery-shipping-for-woocommerce'),
                'default'     => $current_cartypes,
                'options'     => $cartype_options,
                'desc_tip'    => false,
            ),
            'max_distance_km' => array(
                'title'       => __('Distancia Máxima de Cobertura (km, Opcional)', 'veezdelivery-shipping-for-woocommerce'),
                'type'        => 'number',
                'description' => __('Tope máximo en kilómetros para mostrar tarifas Veez en el checkout (ej. 10). Si se deja vacío, se usa el límite configurado en cada vehículo y bodega.', 'veezdelivery-shipping-for-woocommerce'),
                'default'     => '',
                'custom_attributes' => array(
                    'min'  => '1',
                    'max'  => '500',
                    'step' => '0.5',
                ),
                'desc_tip'    => false,
            ),
            'handling_fee' => array(
                'title'       => __('Comisión o Cargo Extra Fijo (Opcional)', 'veezdelivery-shipping-for-woocommerce'),
                'type'        => 'price',
                'description' => __('Monto adicional a sumar a la tarifa calculada por manipulación.', 'veezdelivery-shipping-for-woocommerce'),
                'default'     => '0.00',
                'desc_tip'    => true,
            ),
            'show_estimated_time' => array(
                'title'       => __('Mostrar Tiempo Estimado', 'veezdelivery-shipping-for-woocommerce'),
                'type'        => 'checkbox',
                'label'       => __('Mostrar tiempo estimado en minutos junto a la tarifa en el carrito/checkout (ej: ~75 min)', 'veezdelivery-shipping-for-woocommerce'),
                'default'     => 'yes',
                'description' => __('Desactiva esta opción si prefieres mostrar solo el nombre del servicio y el precio sin los minutos estimados.', 'veezdelivery-shipping-for-woocommerce'),
                'desc_tip'    => false,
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
     * Generate HTML for cartypes switches in a compact single-line flex layout.
     *
     * @param string $key  Field key.
     * @param array  $data Field config data.
     * @return string
     */
    public function generate_cartypes_switches_html($key, $data) {
        $field_key = $this->get_field_key($key);
        $defaults  = array(
            'title'             => '',
            'disabled'          => false,
            'class'             => '',
            'css'               => '',
            'placeholder'       => '',
            'type'              => 'text',
            'desc_tip'          => false,
            'description'       => '',
            'custom_attributes' => array(),
            'options'           => array(),
        );
        $data = wp_parse_args($data, $defaults);

        $current_values = array();
        if ($this->instance_id) {
            $saved = get_option('veezdelivery_instance_' . $this->instance_id . '_allowed_cartypes', null);
            if (is_array($saved)) {
                $current_values = $saved;
            } else {
                $inst_settings = get_option($this->get_instance_option_key(), array());
                if (isset($inst_settings[$key]) && is_array($inst_settings[$key])) {
                    $current_values = $inst_settings[$key];
                }
            }
        }
        if (empty($current_values)) {
            $opt = $this->get_option($key, null);
            if (is_array($opt)) {
                $current_values = $opt;
            } elseif (!empty($data['default']) && is_array($data['default'])) {
                $current_values = $data['default'];
            }
        }

        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc">
                <label for="<?php echo esc_attr($field_key); ?>"><?php echo wp_kses_post($data['title']); ?></label>
                <?php echo $this->get_tooltip_html($data); ?>
            </th>
            <td class="forminp">
                <fieldset>
                    <legend class="screen-reader-text"><span><?php echo wp_kses_post($data['title']); ?></span></legend>
                    <div class="veez-cartypes-inline-wrap" style="display: flex; flex-direction: row; flex-wrap: wrap; gap: 8px; align-items: center; margin-top: 4px;">
                        <?php if (!empty($data['options'])) : ?>
                            <?php foreach ($data['options'] as $ct_id => $ct_label) : 
                                $is_active = in_array(strval($ct_id), array_map('strval', $current_values), true);
                                $input_id = esc_attr($field_key . '_' . $ct_id);
                            ?>
                                <label for="<?php echo $input_id; ?>" class="veez-switch-chip" style="display: inline-flex; align-items: center; gap: 8px; padding: 5px 12px; background: <?php echo $is_active ? '#eff6ff' : '#f8fafc'; ?>; border: 1px solid <?php echo $is_active ? '#3b82f6' : '#cbd5e1'; ?>; border-radius: 8px; cursor: pointer; user-select: none; transition: all 0.2s ease;">
                                    <span class="veez-chip-label" style="font-weight: 500; font-size: 13px; color: <?php echo $is_active ? '#1e40af' : '#475569'; ?>;"><?php echo esc_html($ct_label); ?></span>
                                    <span style="position: relative; display: inline-block; width: 32px; height: 18px; flex-shrink: 0;">
                                        <input type="checkbox" 
                                               id="<?php echo $input_id; ?>"
                                               name="<?php echo esc_attr($field_key); ?>[]" 
                                               value="<?php echo esc_attr($ct_id); ?>" 
                                               <?php checked($is_active); ?>
                                               class="veez-switch-input"
                                               style="opacity: 0; width: 0; height: 0; position: absolute; margin: 0; padding: 0;"
                                        >
                                        <span class="veez-switch-track" style="position: absolute; cursor: pointer; top: 0; left: 0; right: 0; bottom: 0; background-color: <?php echo $is_active ? '#2563eb' : '#cbd5e1'; ?>; transition: .2s ease; border-radius: 18px;"></span>
                                        <span class="veez-switch-thumb" style="position: absolute; height: 14px; width: 14px; left: <?php echo $is_active ? '16px' : '2px'; ?>; bottom: 2px; background-color: white; transition: .2s ease; border-radius: 50%; box-shadow: 0 1px 2px rgba(0,0,0,0.25);"></span>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                        <?php else : ?>
                            <p style="color: #64748b; font-size: 13px; margin: 0;"><?php esc_html_e('No hay vehículos registrados en la flota de VeezDelivery.', 'veezdelivery-shipping-for-woocommerce'); ?></p>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($data['description'])) : ?>
                        <p class="description" style="margin-top: 8px; color: #64748b; font-size: 12px; line-height: 1.4;"><?php echo wp_kses_post($data['description']); ?></p>
                    <?php endif; ?>
                </fieldset>
                <script>
                (function() {
                    var container = document.querySelector('.veez-cartypes-inline-wrap');
                    if (!container) return;
                    var inputs = container.querySelectorAll('.veez-switch-input');
                    inputs.forEach(function(input) {
                        input.addEventListener('change', function() {
                            var label = this.closest('.veez-switch-chip');
                            var track = this.nextElementSibling;
                            var thumb = track ? track.nextElementSibling : null;
                            var textSpan = label ? label.querySelector('.veez-chip-label') : null;
                            if (this.checked) {
                                if (track) track.style.backgroundColor = '#2563eb';
                                if (thumb) thumb.style.left = '16px';
                                if (label) {
                                    label.style.backgroundColor = '#eff6ff';
                                    label.style.borderColor = '#3b82f6';
                                }
                                if (textSpan) textSpan.style.color = '#1e40af';
                            } else {
                                if (track) track.style.backgroundColor = '#cbd5e1';
                                if (thumb) thumb.style.left = '2px';
                                if (label) {
                                    label.style.backgroundColor = '#f8fafc';
                                    label.style.borderColor = '#cbd5e1';
                                }
                                if (textSpan) textSpan.style.color = '#475569';
                            }
                        });
                    });
                })();
                </script>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /**
     * Sanitize and validate cartypes switches input for WooCommerce Settings API.
     *
     * @param string $key   Field key.
     * @param mixed  $value Field submitted value.
     * @return array
     */
    public function validate_cartypes_switches_field($key, $value) {
        if (!empty($value) && is_array($value)) {
            return array_values(array_filter(array_map('sanitize_text_field', $value)));
        }

        $post_data = $this->get_post_data();
        $field_key = $this->get_field_key($key);
        if (!empty($post_data[$field_key]) && is_array($post_data[$field_key])) {
            return array_values(array_filter(array_map('sanitize_text_field', $post_data[$field_key])));
        }

        if (isset($_POST['data'])) {
            parse_str(wp_unslash($_POST['data']), $parsed);
            if (!empty($parsed[$field_key]) && is_array($parsed[$field_key])) {
                return array_values(array_filter(array_map('sanitize_text_field', $parsed[$field_key])));
            }
        }

        if (isset($_POST[$field_key]) && is_array($_POST[$field_key])) {
            return array_values(array_filter(array_map('sanitize_text_field', wp_unslash($_POST[$field_key]))));
        }

        return array();
    }

    /**
     * Alias validator for allowed_cartypes field.
     *
     * @param string $key   Field key.
     * @param mixed  $value Field submitted value.
     * @return array
     */
    public function validate_allowed_cartypes_field($key, $value) {
        return $this->validate_cartypes_switches_field($key, $value);
    }

    /**
     * Process and save shipping method settings directly in the WordPress database (wp_options).
     * Pre-saves all warehouse settings (address, coordinates, cutoff, prep_time) and plugin settings.
     */
    public function process_admin_options() {
        // Asegurar que post_data esté poblado incluso en guardados AJAX de WooCommerce
        $post_data = $this->get_post_data();
        if (empty($post_data) && isset($_POST['data'])) {
            parse_str(wp_unslash($_POST['data']), $post_data);
            $this->set_post_data($post_data);
        }

        // Ejecutar guardado estándar de WooCommerce
        parent::process_admin_options();

        // 1. Obtener el ID de la bodega seleccionada
        $wh_field_key = $this->get_field_key('warehouse_id');
        if (!empty($post_data[$wh_field_key])) {
            $warehouse_id = sanitize_text_field($post_data[$wh_field_key]);
        } else {
            $warehouse_id = $this->get_option('warehouse_id', '');
        }

        // 2. Obtener tipos de vehículos seleccionados
        $cartypes_field_key = $this->get_field_key('allowed_cartypes');
        if (!empty($post_data[$cartypes_field_key]) && is_array($post_data[$cartypes_field_key])) {
            $allowed_cartypes = array_values(array_filter(array_map('sanitize_text_field', $post_data[$cartypes_field_key])));
        } else {
            $allowed_cartypes = $this->get_option('allowed_cartypes', array());
        }
        if (!is_array($allowed_cartypes)) {
            $allowed_cartypes = !empty($allowed_cartypes) ? array($allowed_cartypes) : array();
        }

        // 3. Obtener handling_fee y auto_dispatch
        $fee_field_key = $this->get_field_key('handling_fee');
        $handling_fee = isset($post_data[$fee_field_key]) ? floatval($post_data[$fee_field_key]) : floatval($this->get_option('handling_fee', 0));

        $dispatch_field_key = $this->get_field_key('auto_dispatch');
        $auto_dispatch = isset($post_data[$dispatch_field_key]) ? 'yes' : $this->get_option('auto_dispatch', 'yes');

        $show_eta_field_key = $this->get_field_key('show_estimated_time');
        if (!empty($post_data)) {
            $show_estimated_time = !empty($post_data[$show_eta_field_key]) ? 'yes' : 'no';
        } else {
            $show_estimated_time = $this->get_option('show_estimated_time', 'yes');
        }

        // 4. Obtener y preparar datos completos de la bodega seleccionada
        $warehouse_name = '';
        $warehouse_address = '';
        $warehouse_lat = 0;
        $warehouse_lng = 0;
        $warehouse_cutoff = null;
        $warehouse_prep = null;
        $warehouse_snapshot = null;

        if (!empty($warehouse_id)) {
            $wh = $this->get_warehouse_data($warehouse_id);
            if ($wh) {
                $warehouse_name = !empty($wh['name']) ? $wh['name'] : 'Bodega ' . $warehouse_id;
                $warehouse_address = !empty($wh['address']) ? $wh['address'] : '';
                $warehouse_lat = floatval($wh['lat'] ?? $wh['latitude'] ?? 0);
                $warehouse_lng = floatval($wh['lng'] ?? $wh['longitude'] ?? 0);
                if (!empty($wh['cutoff_time'])) {
                    $warehouse_cutoff = $wh['cutoff_time'];
                }
                if (isset($wh['prep_time_mins']) && $wh['prep_time_mins'] !== null && $wh['prep_time_mins'] !== '') {
                    $warehouse_prep = intval($wh['prep_time_mins']);
                }

                $warehouse_snapshot = array(
                    'id'              => $warehouse_id,
                    'name'            => $warehouse_name,
                    'address'         => $warehouse_address,
                    'lat'             => $warehouse_lat,
                    'lng'             => $warehouse_lng,
                    'cutoff_time'     => $warehouse_cutoff,
                    'prep_time_mins'  => $warehouse_prep,
                    'operating_hours' => $wh['operating_hours'] ?? array(),
                    'contact_phone'   => $wh['contact_phone'] ?? '',
                    'saved_at'        => current_time('mysql'),
                );

                // Pre-guardar bodega en caché global permanente de WordPress DB
                update_option('veezdelivery_selected_warehouse_' . $warehouse_id, $warehouse_snapshot, false);
            }
        }

        // 5. PRE-GUARDADO EXHAUSTIVO EN LA BASE DE DATOS DE WORDPRESS (wp_options)
        if ($this->instance_id) {
            $option_key = $this->get_instance_option_key();
            $settings = get_option($option_key, array());
            $settings['warehouse_id'] = $warehouse_id;
            $settings['warehouse_name'] = $warehouse_name;
            $settings['warehouse_address'] = $warehouse_address;
            $settings['warehouse_lat'] = $warehouse_lat;
            $settings['warehouse_lng'] = $warehouse_lng;
            $settings['allowed_cartypes'] = $allowed_cartypes;
            $settings['handling_fee'] = $handling_fee;
            $settings['auto_dispatch'] = $auto_dispatch;
            $settings['show_estimated_time'] = $show_estimated_time;
            if ($warehouse_prep !== null) {
                $settings['prep_time_mins'] = $warehouse_prep;
            }
            if (!empty($warehouse_cutoff)) {
                $settings['cutoff_time'] = $warehouse_cutoff;
            }
            if ($warehouse_snapshot !== null) {
                $settings['warehouse_snapshot'] = $warehouse_snapshot;
            }
            update_option($option_key, $settings, 'yes');
            $this->instance_settings = $settings;

            // Guardar opciones independientes para persistencia absoluta e indestructible
            update_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_id', $warehouse_id, false);
            update_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_name', $warehouse_name, false);
            update_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_address', $warehouse_address, false);
            update_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_lat', $warehouse_lat, false);
            update_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_lng', $warehouse_lng, false);
            update_option('veezdelivery_instance_' . $this->instance_id . '_allowed_cartypes', $allowed_cartypes, false);
            update_option('veezdelivery_instance_' . $this->instance_id . '_handling_fee', $handling_fee, false);
            update_option('veezdelivery_instance_' . $this->instance_id . '_auto_dispatch', $auto_dispatch, false);
            update_option('veezdelivery_instance_' . $this->instance_id . '_show_estimated_time', $show_estimated_time, false);
            if ($warehouse_prep !== null) {
                update_option('veezdelivery_instance_' . $this->instance_id . '_prep_time_mins', $warehouse_prep, false);
            }
            if (!empty($warehouse_cutoff)) {
                update_option('veezdelivery_instance_' . $this->instance_id . '_cutoff_time', $warehouse_cutoff, false);
            }
            if ($warehouse_snapshot !== null) {
                update_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_snapshot', $warehouse_snapshot, false);
            } else {
                delete_option('veezdelivery_instance_' . $this->instance_id . '_warehouse_snapshot');
            }
        } else {
            $option_key = $this->get_option_key();
            $settings = get_option($option_key, array());
            $settings['warehouse_id'] = $warehouse_id;
            $settings['warehouse_name'] = $warehouse_name;
            $settings['warehouse_address'] = $warehouse_address;
            $settings['warehouse_lat'] = $warehouse_lat;
            $settings['warehouse_lng'] = $warehouse_lng;
            $settings['allowed_cartypes'] = $allowed_cartypes;
            $settings['handling_fee'] = $handling_fee;
            $settings['auto_dispatch'] = $auto_dispatch;
            $settings['show_estimated_time'] = $show_estimated_time;
            $settings['prep_time_mins'] = $warehouse_prep;
            $settings['cutoff_time'] = $warehouse_cutoff;
            if ($warehouse_snapshot !== null) {
                $settings['warehouse_snapshot'] = $warehouse_snapshot;
            } else {
                unset($settings['warehouse_snapshot']);
            }
            update_option($option_key, $settings, 'yes');
            $this->settings = $settings;
        }

        // Actualizar propiedades en caliente de la instancia
        $this->warehouse_id      = $warehouse_id;
        $this->warehouse_name    = $warehouse_name;
        $this->warehouse_address = $warehouse_address;
        $this->warehouse_lat     = $warehouse_lat;
        $this->warehouse_lng     = $warehouse_lng;
        $this->allowed_cartypes  = $allowed_cartypes;
        $this->handling_fee        = $handling_fee;
        $this->auto_dispatch       = $auto_dispatch;
        $this->show_estimated_time = $show_estimated_time;
        $this->prep_time_mins      = $warehouse_prep;
        $this->cutoff_time       = $warehouse_cutoff;

        // Reevaluar si ya todas las zonas activas tienen bodega asignada para cerrar aviso de reconfiguración
        if (class_exists('VeezDelivery_API')) {
            VeezDelivery_API::refresh_reconfig_notice_flag();
        }

        // Limpiar transients para asegurar datos frescos
        delete_transient('veezdelivery_warehouses_cache');
        delete_transient('veezdelivery_cartypes_cache');

        return true;
    }
}
