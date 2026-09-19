<?php
/**
 * VeezDelivery Checkout and RUT Fields Handler
 *
 * Handles both classic checkout billing fields and modern WooCommerce Checkout Blocks fields.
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
     * Add RUT field to WooCommerce Billing fields (Classic checkout)
     */
    public function add_billing_rut_field( $fields ) {
        // En la página de Mi Cuenta / Editar Dirección, si la API de bloques está activa,
        // WooCommerce inyecta automáticamente el campo adicional registrado de dirección.
        // Omitimos añadirlo aquí para evitar que el campo aparezca dos veces.
        if ( function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
            $is_account = function_exists( 'is_account_page' ) && is_account_page();
            $is_edit_address = function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'edit-address' );
            if ( $is_account || $is_edit_address ) {
                return $fields;
            }
        }

        $fields['billing_rut'] = array(
            'label'        => __( 'RUT', 'veezdelivery-shipping-for-woocommerce' ),
            'placeholder'  => _x( '12.345.678-9', 'placeholder', 'veezdelivery-shipping-for-woocommerce' ),
            'required'     => true,
            'clear'        => true,
            'type'         => 'text',
            'priority'     => 120,
            'class'        => array( 'form-row-wide' ),
        );
        return $fields;
    }

    /**
     * Validate RUT field during classic checkout
     */
    public function validate_billing_rut() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified by WooCommerce core in checkout process.
        $raw_rut = isset( $_POST['billing_rut'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_rut'] ) ) : '';
        if ( empty( $raw_rut ) || trim( $raw_rut ) === '' ) {
            wc_add_notice( __( 'El RUT de facturación es un campo obligatorio.', 'veezdelivery-shipping-for-woocommerce' ), 'error' );
            return;
        }

        if ( ! $this->validate_rut_number( $raw_rut ) ) {
            wc_add_notice( __( 'El RUT del destinatario ingresado no es válido.', 'veezdelivery-shipping-for-woocommerce' ), 'error' );
        }
    }

    /**
     * Save classic checkout RUT field to Order Meta (HPOS & Legacy postmeta compatible)
     */
    public function save_billing_rut_meta( $order_id ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified by WooCommerce core in checkout process.
        if ( isset( $_POST['billing_rut'] ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $clean_rut = sanitize_text_field( wp_unslash( $_POST['billing_rut'] ) );
            if ( ! empty( $clean_rut ) ) {
                $order = wc_get_order( $order_id );
                if ( $order ) {
                    $order->update_meta_data( '_billing_rut', $clean_rut );
                    $order->update_meta_data( 'billing_rut', $clean_rut );
                    $order->save();
                } else {
                    update_post_meta( $order_id, '_billing_rut', $clean_rut );
                    update_post_meta( $order_id, 'billing_rut', $clean_rut );
                }
            }
        }
    }

    /**
     * Display RUT field in WooCommerce Admin Order page
     */
    public function display_billing_rut_in_admin( $order ) {
        $order = is_numeric( $order ) ? wc_get_order( $order ) : $order;
        if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
            return;
        }

        $billing_rut = $order->get_meta( '_billing_rut' );
        if ( empty( $billing_rut ) ) {
            $billing_rut = $order->get_meta( 'billing_rut' );
        }
        if ( ! empty( $billing_rut ) ) {
            echo '<p><strong>' . esc_html__( 'RUT Destinatario', 'veezdelivery-shipping-for-woocommerce' ) . ':</strong> ' . esc_html( $billing_rut ) . '</p>';
        }
    }

    /**
     * Enqueue lightweight checkout validation script for real-time RUT verification
     */
    public function enqueue_checkout_scripts() {
        if ( ! is_admin() ) {
            wp_enqueue_script(
                'veezdelivery-checkout-rut-val',
                VEEZ_PLUGIN_URL . 'assets/js/checkout.js',
                array(),
                defined( 'VEEZ_VERSION' ) ? VEEZ_VERSION : '2.1.0',
                true
            );
        }
    }

    /**
     * Register custom RUT field for WooCommerce Checkout Blocks (Garantiza aparición en nuevos checkouts basados en bloques)
     */
    public function register_blocks_checkout_field() {
        if ( function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
            woocommerce_register_additional_checkout_field( array(
                'id'            => 'veezdelivery/billing-rut',
                'label'         => __( 'RUT', 'veezdelivery-shipping-for-woocommerce' ),
                'location'      => 'address',
                'type'          => 'text',
                'required'      => true,
            ) );
        }
    }

    /**
     * Sincronizar el valor guardado en el bloque con el campo meta estándar '_billing_rut' y 'billing_rut'
     */
    public function save_blocks_field_value( $key, $value, $group, $wc_object ) {
        if ( 'veezdelivery/billing-rut' === $key ) {
            $clean_rut = sanitize_text_field( $value );
            if ( is_a( $wc_object, 'WC_Order' ) ) {
                $wc_object->update_meta_data( '_billing_rut', $clean_rut );
                $wc_object->update_meta_data( 'billing_rut', $clean_rut );
            } elseif ( is_a( $wc_object, 'WC_Customer' ) ) {
                $wc_object->update_meta_data( 'billing_rut', $clean_rut );
                $wc_object->update_meta_data( '_billing_rut', $clean_rut );
                if ( $wc_object->get_id() ) {
                    update_user_meta( $wc_object->get_id(), 'billing_rut', $clean_rut );
                    update_user_meta( $wc_object->get_id(), '_billing_rut', $clean_rut );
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
                $stored = $wc_object->get_meta( 'billing_rut' );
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
                $stored = $wc_object->get_meta( '_billing_rut' );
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
     * Sanitizar campo de RUT en WooCommerce Checkout Blocks
     */
    public function sanitize_blocks_field( $value, $key ) {
        if ( 'veezdelivery/billing-rut' === $key ) {
            $value = sanitize_text_field( $value );
        }
        return $value;
    }

    /**
     * Validación nativa de backend para campo RUT en WooCommerce Checkout Blocks
     */
    public function validate_blocks_field( WP_Error $errors, $field_key, $field_value ) {
        if ( 'veezdelivery/billing-rut' === $field_key ) {
            if ( empty( $field_value ) || trim( $field_value ) === '' ) {
                $errors->add( 'required_rut', __( 'El RUT es un campo obligatorio.', 'veezdelivery-shipping-for-woocommerce' ) );
            } elseif ( ! $this->validate_rut_number( $field_value ) ) {
                $errors->add( 'invalid_rut', __( 'El RUT del destinatario ingresado no es válido.', 'veezdelivery-shipping-for-woocommerce' ) );
            }
        }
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
        $dv = strtoupper( substr( $rut_clean, -1 ) );
        
        $sum = 0;
        $mul = 2;
        for ( $i = strlen( $body ) - 1; $i >= 0; $i-- ) {
            $sum += intval( $body[$i] ) * $mul;
            $mul = $mul === 7 ? 2 : $mul + 1;
        }
        $mod = 11 - ( $sum % 11 );
        $expected_dv = '';
        if ( $mod === 11 ) {
            $expected_dv = '0';
        } elseif ( $mod === 10 ) {
            $expected_dv = 'K';
        } else {
            $expected_dv = strval( $mod );
        }
        
        return $dv === $expected_dv;
    }
}
