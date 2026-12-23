<?php
/**
 * VeezDelivery Checkout and Multi-Country Tax ID / RUT Fields Handler
 *
 * Handles both classic checkout billing fields and modern WooCommerce Checkout Blocks fields.
 * Applies strict Chilean RUT Modulo-11 validation when the store/checkout country is CL,
 * and universal alphanumeric tax/identity document handling for all other countries.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

class VeezDelivery_Checkout {

    /**
     * Constructor registers hooks.
     */
    public function __construct() {
        // Classic checkout hooks
        add_filter( 'woocommerce_billing_fields', array( $this, 'add_billing_rut_field' ) );
        add_action( 'woocommerce_checkout_process', array( $this, 'validate_billing_rut' ) );
        add_action( 'woocommerce_checkout_update_order_meta', array( $this, 'save_billing_rut_meta' ) );
        add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'display_billing_rut_in_admin' ), 10, 1 );
        add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_checkout_scripts' ) );

        // Modern blocks checkout hooks
        add_action( 'woocommerce_init', array( $this, 'register_blocks_checkout_field' ) );
        add_action( 'woocommerce_set_additional_field_value', array( $this, 'save_blocks_field_value' ), 10, 4 );
        add_filter( 'woocommerce_get_additional_field_value', array( $this, 'get_blocks_field_value' ), 10, 4 );
        add_filter( 'woocommerce_sanitize_additional_field', array( $this, 'sanitize_blocks_field' ), 10, 2 );
        add_action( 'woocommerce_validate_additional_field', array( $this, 'validate_blocks_field' ), 10, 3 );
    }

    /**
     * Resolves the active 2-letter ISO country code dynamically from WooCommerce checkout or store base country.
     *
     * @return string Uppercase 2-letter ISO country code (empty string if undetermined).
     */
    private function get_effective_country_code() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified by WooCommerce core in checkout process.
        if ( isset( $_POST['billing_country'] ) && is_string( $_POST['billing_country'] ) && '' !== trim( $_POST['billing_country'] ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing
            return strtoupper( sanitize_text_field( wp_unslash( $_POST['billing_country'] ) ) );
        }

        if ( function_exists( 'WC' ) && WC() && isset( WC()->customer ) && is_object( WC()->customer ) ) {
            $customer_country = WC()->customer->get_billing_country();
            if ( ! empty( $customer_country ) ) {
                return strtoupper( sanitize_text_field( $customer_country ) );
            }
        }

        if ( function_exists( 'WC' ) && WC() && isset( WC()->countries ) && is_object( WC()->countries ) ) {
            $base_country = WC()->countries->get_base_country();
            if ( ! empty( $base_country ) ) {
                return strtoupper( sanitize_text_field( $base_country ) );
            }
        }

        $default_country = get_option( 'woocommerce_default_country', '' );
        if ( ! empty( $default_country ) ) {
            $parts = explode( ':', $default_country );
            return strtoupper( sanitize_text_field( $parts[0] ) );
        }

        return '';
    }

    /**
     * Returns true when the effective country is Chile (strict RUT Modulo-11 rules).
     *
     * @param string|null $country_code Optional ISO country code override.
     * @return bool
     */
    private function is_chile_context( $country_code = null ) {
        $cc = null !== $country_code ? strtoupper( trim( strval( $country_code ) ) ) : $this->get_effective_country_code();
        return 'CL' === $cc;
    }

    /**
     * Add tax ID / RUT field to WooCommerce Billing fields (Classic checkout)
     */
    public function add_billing_rut_field( $fields ) {
        if ( function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
            $is_account      = function_exists( 'is_account_page' ) && is_account_page();
            $is_edit_address = function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'edit-address' );
            if ( $is_account || $is_edit_address ) {
                return $fields;
            }
        }

        $rule = class_exists( 'VeezDelivery_Country_Rules' )
            ? VeezDelivery_Country_Rules::get_rule( $this->get_effective_country_code() )
            : array( 'label' => __( 'Documento / Tax ID', 'veezdelivery-shipping-for-woocommerce' ), 'placeholder' => '12.345.678-5', 'required' => true );

        $fields['billing_rut'] = array(
            'label'       => $rule['label'],
            'placeholder' => $rule['placeholder'],
            'required'    => ! empty( $rule['required'] ),
            'clear'       => true,
            'type'        => 'text',
            'priority'    => 120,
            'class'       => array( 'form-row-wide' ),
        );
        return $fields;
    }

    /**
     * Validate tax ID / RUT field during classic checkout (multi-país obligatorio)
     */
    public function validate_billing_rut() {
        $country_code = $this->get_effective_country_code();
        $rule         = class_exists( 'VeezDelivery_Country_Rules' )
            ? VeezDelivery_Country_Rules::get_rule( $country_code )
            : array( 'label' => 'Tax ID', 'required' => true );

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified by WooCommerce core in checkout process.
        $raw_value = isset( $_POST['billing_rut'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_rut'] ) ) : '';
        $trimmed   = trim( $raw_value );

        if ( '' === $trimmed ) {
            if ( ! empty( $rule['required'] ) ) {
                /* translators: %s: localized tax ID label */
                wc_add_notice( sprintf( __( 'El campo %s del destinatario es obligatorio.', 'veezdelivery-shipping-for-woocommerce' ), $rule['label'] ), 'error' );
            }
            return;
        }

        if ( ! $this->validate_tax_id( $trimmed, $country_code ) ) {
            /* translators: 1: localized tax ID label, 2: example placeholder */
            wc_add_notice( sprintf( __( 'El %1$s ingresado no es válido (ej: %2$s).', 'veezdelivery-shipping-for-woocommerce' ), $rule['label'], $rule['placeholder'] ?? '' ), 'error' );
        }
    }

    /**
     * Save classic checkout tax ID / RUT field to Order Meta (HPOS & Legacy postmeta compatible)
     */
    public function save_billing_rut_meta( $order_id ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified by WooCommerce core in checkout process.
        if ( isset( $_POST['billing_rut'] ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $clean_val = sanitize_text_field( wp_unslash( $_POST['billing_rut'] ) );
            if ( ! empty( $clean_val ) ) {
                $order = wc_get_order( $order_id );
                if ( $order ) {
                    $order->update_meta_data( '_billing_rut', $clean_val );
                    $order->update_meta_data( 'billing_rut', $clean_val );
                    $order->update_meta_data( '_billing_tax_id', $clean_val );
                    $order->save();
                } else {
                    update_post_meta( $order_id, '_billing_rut', $clean_val );
                    update_post_meta( $order_id, 'billing_rut', $clean_val );
                    update_post_meta( $order_id, '_billing_tax_id', $clean_val );
                }
            }
        }
    }

    /**
     * Display tax ID / RUT field in WooCommerce Admin Order page
     */
    public function display_billing_rut_in_admin( $order ) {
        $order = is_numeric( $order ) ? wc_get_order( $order ) : $order;
        if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
            return;
        }

        $tax_id = $order->get_meta( '_billing_tax_id' );
        if ( empty( $tax_id ) ) {
            $tax_id = $order->get_meta( '_billing_rut' );
        }
        if ( empty( $tax_id ) ) {
            $tax_id = $order->get_meta( 'billing_rut' );
        }
        if ( ! empty( $tax_id ) ) {
            $order_cc = strtoupper( strval( $order->get_billing_country() ) );
            $label    = ( 'CL' === $order_cc )
                ? __( 'RUT Destinatario', 'veezdelivery-shipping-for-woocommerce' )
                : __( 'Identificación tributaria destinatario', 'veezdelivery-shipping-for-woocommerce' );
            echo '<p><strong>' . esc_html( $label ) . ':</strong> ' . esc_html( $tax_id ) . '</p>';
        }
    }

    /**
     * Enqueue lightweight checkout validation script for country-aware tax ID / RUT verification
     */
    public function enqueue_checkout_scripts() {
        if ( ! is_admin() ) {
            $base_country = $this->get_effective_country_code();
            wp_enqueue_script(
                'veezdelivery-checkout-rut-val',
                VEEZ_PLUGIN_URL . 'assets/js/checkout.js',
                array(),
                defined( 'VEEZ_VERSION' ) ? VEEZ_VERSION : '2.3.0',
                true
            );
            $rule = class_exists( 'VeezDelivery_Country_Rules' )
                ? VeezDelivery_Country_Rules::get_rule( $base_country )
                : array( 'label' => 'Tax ID', 'placeholder' => '12.345.678-5', 'required' => true );
            wp_localize_script(
                'veezdelivery-checkout-rut-val',
                'veezCheckoutConfig',
                array(
                    'baseCountry'         => $base_country,
                    'isChile'             => $this->is_chile_context( $base_country ),
                    'taxIdLabel'          => $rule['label'],
                    'taxIdPlaceholder'    => $rule['placeholder'],
                    'taxIdRequired'       => ! empty( $rule['required'] ),
                    'formatType'          => isset( $rule['format_type'] ) ? $rule['format_type'] : 'alphanumeric_hyphen',
                    'minLength'           => isset( $rule['min_length'] ) ? intval( $rule['min_length'] ) : 4,
                    'maxLength'           => isset( $rule['max_length'] ) ? intval( $rule['max_length'] ) : 24,
                    'companyRule'         => isset( $rule['company_rule'] ) ? $rule['company_rule'] : null,
                    'hasNativeChecksum'   => ! empty( $rule['has_native_checksum'] ),
                    'msgRutRequired'      => sprintf( __( 'El campo %s es obligatorio.', 'veezdelivery-shipping-for-woocommerce' ), $rule['label'] ),
                    'msgRutInvalid'       => sprintf( __( 'El %1$s ingresado no es válido (ej: %2$s)', 'veezdelivery-shipping-for-woocommerce' ), $rule['label'], $rule['placeholder'] ),
                    'msgTaxIdInvalid'     => sprintf( __( 'Ingresa un %s válido (ej: %s).', 'veezdelivery-shipping-for-woocommerce' ), $rule['label'], $rule['placeholder'] ),
                )
            );
        }
    }

    /**
     * Register custom tax ID / RUT field for WooCommerce Checkout Blocks
     */
    public function register_blocks_checkout_field() {
        if ( function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
            $rule = class_exists( 'VeezDelivery_Country_Rules' )
                ? VeezDelivery_Country_Rules::get_rule( $this->get_effective_country_code() )
                : array( 'label' => __( 'Documento / Tax ID', 'veezdelivery-shipping-for-woocommerce' ), 'required' => true );
            woocommerce_register_additional_checkout_field( array(
                'id'       => 'veezdelivery/billing-rut',
                'label'    => $rule['label'],
                'location' => 'address',
                'type'     => 'text',
                'required' => ! empty( $rule['required'] ),
            ) );
        }
    }

    /**
     * Sincronizar el valor guardado en el bloque con los metadatos estándar '_billing_rut', 'billing_rut' y '_billing_tax_id'
     */
    public function save_blocks_field_value( $key, $value, $group, $wc_object ) {
        if ( 'veezdelivery/billing-rut' === $key ) {
            $clean_val = sanitize_text_field( $value );
            if ( is_a( $wc_object, 'WC_Order' ) ) {
                $wc_object->update_meta_data( '_billing_rut', $clean_val );
                $wc_object->update_meta_data( 'billing_rut', $clean_val );
                $wc_object->update_meta_data( '_billing_tax_id', $clean_val );
            } elseif ( is_a( $wc_object, 'WC_Customer' ) ) {
                $wc_object->update_meta_data( 'billing_rut', $clean_val );
                $wc_object->update_meta_data( '_billing_rut', $clean_val );
                $wc_object->update_meta_data( '_billing_tax_id', $clean_val );
                if ( $wc_object->get_id() ) {
                    update_user_meta( $wc_object->get_id(), 'billing_rut', $clean_val );
                    update_user_meta( $wc_object->get_id(), '_billing_rut', $clean_val );
                    update_user_meta( $wc_object->get_id(), '_billing_tax_id', $clean_val );
                }
            }
        }
    }

    /**
     * Recuperar valor inicial para el campo adicional si ya existe en metadatos del cliente u orden
     */
    public function get_blocks_field_value( $value, $key, $group, $wc_object ) {
        if ( 'veezdelivery/billing-rut' === $key && empty( $value ) ) {
            if ( is_a( $wc_object, 'WC_Customer' ) ) {
                $stored = $wc_object->get_meta( '_billing_tax_id' );
                if ( empty( $stored ) ) {
                    $stored = $wc_object->get_meta( 'billing_rut' );
                }
                if ( empty( $stored ) ) {
                    $stored = $wc_object->get_meta( '_billing_rut' );
                }
                if ( empty( $stored ) && $wc_object->get_id() ) {
                    $stored = get_user_meta( $wc_object->get_id(), 'billing_rut', true );
                }
                if ( ! empty( $stored ) ) {
                    return $stored;
                }
            } elseif ( is_a( $wc_object, 'WC_Order' ) ) {
                $stored = $wc_object->get_meta( '_billing_tax_id' );
                if ( empty( $stored ) ) {
                    $stored = $wc_object->get_meta( '_billing_rut' );
                }
                if ( empty( $stored ) ) {
                    $stored = $wc_object->get_meta( 'billing_rut' );
                }
                if ( ! empty( $stored ) ) {
                    return $stored;
                }
            }
        }
        return $value;
    }

    /**
     * Sanitizar campo de identificación tributaria / RUT en WooCommerce Checkout Blocks
     */
    public function sanitize_blocks_field( $value, $key ) {
        if ( 'veezdelivery/billing-rut' === $key ) {
            $value = sanitize_text_field( $value );
        }
        return $value;
    }

    /**
     * Validación nativa de backend para campo en WooCommerce Checkout Blocks (multi-país)
     */
    public function validate_blocks_field( WP_Error $errors, $field_key, $field_value ) {
        if ( 'veezdelivery/billing-rut' === $field_key ) {
            $country_code = $this->get_effective_country_code();
            $rule         = class_exists( 'VeezDelivery_Country_Rules' )
                ? VeezDelivery_Country_Rules::get_rule( $country_code )
                : array( 'label' => 'Tax ID', 'placeholder' => '', 'required' => true );
            $trimmed      = trim( strval( $field_value ) );

            if ( '' === $trimmed ) {
                if ( ! empty( $rule['required'] ) ) {
                    $errors->add( 'required_rut', sprintf( __( 'El campo %s es obligatorio.', 'veezdelivery-shipping-for-woocommerce' ), $rule['label'] ) );
                }
                return;
            }

            if ( ! $this->validate_tax_id( $trimmed, $country_code ) ) {
                $errors->add( 'invalid_rut', sprintf( __( 'El %1$s ingresado no es válido (ej: %2$s).', 'veezdelivery-shipping-for-woocommerce' ), $rule['label'], $rule['placeholder'] ?? '' ) );
            }
        }
    }

    /**
     * Validador multi-país delegando en VeezDelivery_Country_Rules.
     */
    private function validate_tax_id( $value, $country_code = null ) {
        if ( class_exists( 'VeezDelivery_Country_Rules' ) ) {
            return VeezDelivery_Country_Rules::validate_tax_id( $value, $country_code );
        }
        if ( $this->is_chile_context( $country_code ) ) {
            return $this->validate_rut_number( $value );
        }
        $cleaned = preg_replace( '/[^A-Z0-9\-]/', '', strtoupper( trim( strval( $value ) ) ) );
        return strlen( $cleaned ) >= 6 && strlen( $cleaned ) <= 20 && preg_match( '/[A-Z0-9]/', $cleaned ) === 1;
    }

    /**
     * Helper para validar RUT chileno usando algoritmo Módulo 11
     */
    private function validate_rut_number( $rut ) {
        $rut_clean = preg_replace( '/[^0-9kK]/', '', $rut );
        if ( strlen( $rut_clean ) < 7 ) {
            return false;
        }
        $body = substr( $rut_clean, 0, -1 );
        $dv   = strtoupper( substr( $rut_clean, -1 ) );

        $sum = 0;
        $mul = 2;
        for ( $i = strlen( $body ) - 1; $i >= 0; $i-- ) {
            $sum += intval( $body[ $i ] ) * $mul;
            $mul  = $mul === 7 ? 2 : $mul + 1;
        }
        $mod         = 11 - ( $sum % 11 );
        $expected_dv = '';
        if ( 11 === $mod ) {
            $expected_dv = '0';
        } elseif ( 10 === $mod ) {
            $expected_dv = 'K';
        } else {
            $expected_dv = strval( $mod );
        }

        return $dv === $expected_dv;
    }
}
