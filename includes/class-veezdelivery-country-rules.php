<?php
/**
 * VeezDelivery Multi-Country Identity, Currency & Phone Rules
 * Lee primero `country_rules` sincronizado en `veezdelivery_org_profile` (`wp_options`)
 * y mantiene prioridad absoluta para el checksum Módulo 11 de CL y los 9 países base.
 *
 * @package VeezDelivery_Shipping
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class VeezDelivery_Country_Rules {

    /**
     * Reglas de respaldo integradas para los 9 países base soportados en VeezDelivery.
     *
     * @return array
     */
    public static function get_all_rules() {
        return array(
            'CL' => array( 'label' => __( 'RUT', 'veezdelivery-shipping-for-woocommerce' ), 'placeholder' => '12.345.678-5', 'dial_code' => '+56', 'currency' => 'CLP', 'decimals' => 0, 'format_type' => 'alphanumeric_hyphen', 'min_length' => 8, 'max_length' => 12, 'has_native_checksum' => true, 'required' => true ),
            'AR' => array( 'label' => __( 'DNI / CUIT', 'veezdelivery-shipping-for-woocommerce' ), 'placeholder' => '20-12345678-9 / 35123456', 'dial_code' => '+54', 'currency' => 'ARS', 'decimals' => 2, 'format_type' => 'alphanumeric_hyphen', 'min_length' => 7, 'max_length' => 13, 'has_native_checksum' => true, 'required' => true ),
            'PE' => array( 'label' => __( 'DNI / RUC', 'veezdelivery-shipping-for-woocommerce' ), 'placeholder' => '12345678 / 20123456789', 'dial_code' => '+51', 'currency' => 'PEN', 'decimals' => 2, 'format_type' => 'alphanumeric', 'min_length' => 8, 'max_length' => 12, 'has_native_checksum' => true, 'required' => true ),
            'CO' => array( 'label' => __( 'Cédula / NIT', 'veezdelivery-shipping-for-woocommerce' ), 'placeholder' => '1012345678 / 900123456-8', 'dial_code' => '+57', 'currency' => 'COP', 'decimals' => 0, 'format_type' => 'alphanumeric_hyphen', 'min_length' => 6, 'max_length' => 11, 'has_native_checksum' => true, 'required' => true ),
            'MX' => array( 'label' => __( 'RFC / CURP', 'veezdelivery-shipping-for-woocommerce' ), 'placeholder' => 'GODE561231GR8', 'dial_code' => '+52', 'currency' => 'MXN', 'decimals' => 2, 'format_type' => 'alphanumeric', 'min_length' => 12, 'max_length' => 18, 'has_native_checksum' => true, 'required' => true ),
            'BR' => array( 'label' => __( 'CPF / CNPJ', 'veezdelivery-shipping-for-woocommerce' ), 'placeholder' => '123.456.789-09', 'dial_code' => '+55', 'currency' => 'BRL', 'decimals' => 2, 'format_type' => 'alphanumeric_hyphen', 'min_length' => 11, 'max_length' => 18, 'has_native_checksum' => true, 'required' => true ),
            'UY' => array( 'label' => __( 'CI / RUT', 'veezdelivery-shipping-for-woocommerce' ), 'placeholder' => '1.234.567-2', 'dial_code' => '+598', 'currency' => 'UYU', 'decimals' => 2, 'format_type' => 'alphanumeric_hyphen', 'min_length' => 7, 'max_length' => 12, 'has_native_checksum' => true, 'required' => true ),
            'US' => array( 'label' => __( 'Tax ID / EIN', 'veezdelivery-shipping-for-woocommerce' ), 'placeholder' => '12-3456789', 'dial_code' => '+1', 'currency' => 'USD', 'decimals' => 2, 'format_type' => 'alphanumeric_hyphen', 'min_length' => 9, 'max_length' => 11, 'has_native_checksum' => true, 'required' => true ),
            'ES' => array( 'label' => __( 'DNI / NIE / NIF', 'veezdelivery-shipping-for-woocommerce' ), 'placeholder' => '12345678Z', 'dial_code' => '+34', 'currency' => 'EUR', 'decimals' => 2, 'format_type' => 'alphanumeric', 'min_length' => 9, 'max_length' => 9, 'has_native_checksum' => true, 'required' => true ),
        );
    }

    /**
     * Obtiene las reglas remotas sincronizadas desde `GET /merchants/me` o `/woocommerce/warehouses`.
     *
     * @param string|null $country_code Código ISO-2 opcional.
     * @return array|null
     */
    public static function get_remote_country_rules( $country_code = null ) {
        $profile = get_option( 'veezdelivery_org_profile', array() );
        if ( ! is_array( $profile ) || empty( $profile['country_rules'] ) || ! is_array( $profile['country_rules'] ) ) {
            return null;
        }
        $remote    = $profile['country_rules'];
        $remote_cc = strtoupper( trim( (string) ( $remote['countryCode'] ?? '' ) ) );
        if ( '' === $remote_cc ) {
            return null;
        }
        if ( null !== $country_code && '' !== trim( (string) $country_code ) ) {
            if ( strtoupper( trim( (string) $country_code ) ) !== $remote_cc ) {
                return null;
            }
        }
        return $remote;
    }

    /**
     * Resuelve el código ISO-2 del país operativo activo (organización Veez -> país base WC).
     *
     * @return string
     */
    public static function get_active_country_code() {
        $remote = self::get_remote_country_rules();
        if ( is_array( $remote ) && ! empty( $remote['countryCode'] ) ) {
            return strtoupper( sanitize_text_field( $remote['countryCode'] ) );
        }
        $profile = get_option( 'veezdelivery_org_profile', array() );
        if ( is_array( $profile ) && ! empty( $profile['countryCode'] ) ) {
            return strtoupper( sanitize_text_field( $profile['countryCode'] ) );
        }
        if ( function_exists( 'wc_get_base_location' ) ) {
            $loc = wc_get_base_location();
            if ( ! empty( $loc['country'] ) ) {
                return strtoupper( sanitize_text_field( $loc['country'] ) );
            }
        }
        return 'CL';
    }

    /**
     * Obtiene la regla para un país determinado (priorizando `country_rules` remoto).
     *
     * @param string|null $country_code ISO-2 country code.
     * @return array
     */
    public static function get_rule( $country_code = null ) {
        $cc     = strtoupper( trim( (string) ( $country_code ? $country_code : self::get_active_country_code() ) ) );
        $remote = self::get_remote_country_rules( $cc );
        if ( is_array( $remote ) ) {
            $personal = isset( $remote['personal'] ) && is_array( $remote['personal'] ) ? $remote['personal'] : array();
            $company  = isset( $remote['company'] ) && is_array( $remote['company'] ) ? $remote['company'] : null;
            $label    = ! empty( $personal['label'] ) ? (string) $personal['label'] : __( 'Documento de identidad / Tax ID', 'veezdelivery-shipping-for-woocommerce' );
            return array(
                'code'                => $cc,
                'label'               => $label,
                'placeholder'         => ! empty( $personal['placeholder'] ) ? (string) $personal['placeholder'] : 'ID / Tax ID',
                'dial_code'           => isset( $remote['dialCode'] ) ? (string) $remote['dialCode'] : '',
                'currency'            => ! empty( $remote['currencyCode'] ) ? strtoupper( (string) $remote['currencyCode'] ) : ( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD' ),
                'decimals'            => isset( $remote['currencyDecimals'] ) ? intval( $remote['currencyDecimals'] ) : 2,
                'format_type'         => ! empty( $personal['formatType'] ) ? (string) $personal['formatType'] : 'alphanumeric_hyphen',
                'min_length'          => isset( $personal['minLength'] ) ? max( 4, min( 20, intval( $personal['minLength'] ) ) ) : 4,
                'max_length'          => isset( $personal['maxLength'] ) ? max( 4, min( 24, intval( $personal['maxLength'] ) ) ) : 24,
                'company_rule'        => $company,
                'admin1_label'        => isset( $remote['admin1Label'] ) ? (string) $remote['admin1Label'] : '',
                'admin2_label'        => isset( $remote['admin2Label'] ) ? (string) $remote['admin2Label'] : '',
                'has_native_checksum' => ! empty( $remote['hasNativeChecksum'] ),
                'required'            => true,
            );
        }

        $rules = self::get_all_rules();
        if ( isset( $rules[ $cc ] ) ) {
            return array_merge( array( 'code' => $cc ), $rules[ $cc ] );
        }
        return array(
            'code'                => $cc,
            'label'               => __( 'Documento de identidad / Tax ID', 'veezdelivery-shipping-for-woocommerce' ),
            'placeholder'         => 'ID / Tax ID',
            'dial_code'           => '',
            'currency'            => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD',
            'decimals'            => 2,
            'format_type'         => 'alphanumeric_hyphen',
            'min_length'          => 4,
            'max_length'          => 24,
            'company_rule'        => null,
            'has_native_checksum' => false,
            'required'            => true,
        );
    }

    /**
     * Valida un valor contra una regla declarativa cerrada (sin regex libre).
     *
     * @param string $raw_value  Valor ingresado.
     * @param array  $scope_rule Regla de ámbito (`personal` o `company`).
     * @return bool
     */
    private static function validate_by_declarative_scope( $raw_value, $scope_rule ) {
        if ( ! is_array( $scope_rule ) ) {
            return false;
        }
        $raw = strtoupper( trim( (string) $raw_value ) );
        if ( '' === $raw ) {
            return false;
        }
        $fmt = strtolower( (string) ( $scope_rule['formatType'] ?? 'alphanumeric_hyphen' ) );
        $min = max( 4, min( 20, intval( $scope_rule['minLength'] ?? 4 ) ) );
        $max = max( $min, min( 24, intval( $scope_rule['maxLength'] ?? 24 ) ) );

        if ( 'digits' === $fmt ) {
            if ( preg_match( '/[^0-9.\s-]/', $raw ) ) {
                return false;
            }
            $clean = preg_replace( '/\D+/', '', $raw );
            return strlen( $clean ) >= $min && strlen( $clean ) <= $max && 1 === preg_match( '/[1-9]/', $clean );
        }
        if ( 'alphanumeric' === $fmt ) {
            if ( preg_match( '/[^A-Z0-9.\s]/', $raw ) ) {
                return false;
            }
            $clean = preg_replace( '/[^A-Z0-9]/', '', $raw );
            return strlen( $clean ) >= $min && strlen( $clean ) <= $max && ! preg_match( '/^0+$/', $clean );
        }
        if ( preg_match( '/[^A-Z0-9.\-\s\/]/', $raw ) ) {
            return false;
        }
        $clean = preg_replace( '/[^A-Z0-9]/', '', $raw );
        return strlen( $clean ) >= $min && strlen( $clean ) <= $max && ! preg_match( '/^0+$/', $clean );
    }

    /**
     * Valida el documento fiscal/personal según país (Módulo 11 para CL, 8 nativos y reglas declarativas remotas #10+).
     *
     * @param string      $raw_value    Valor ingresado.
     * @param string|null $country_code Código ISO-2.
     * @return bool
     */
    public static function validate_tax_id( $raw_value, $country_code = null ) {
        $cc    = strtoupper( trim( (string) ( $country_code ? $country_code : self::get_active_country_code() ) ) );
        $clean = strtoupper( preg_replace( '/[^0-9A-Za-z]/', '', (string) $raw_value ) );
        if ( strlen( $clean ) < 4 || strlen( $clean ) > 24 ) {
            return false;
        }

        if ( 'CL' === $cc ) {
            if ( ! preg_match( '/^[0-9]{7,8}[0-9K]$/', $clean ) ) {
                return false;
            }
            $body = substr( $clean, 0, -1 );
            $dv   = substr( $clean, -1 );
            $sum  = 0;
            $mult = 2;
            for ( $i = strlen( $body ) - 1; $i >= 0; $i-- ) {
                $sum += intval( $body[ $i ] ) * $mult;
                $mult = ( 7 === $mult ) ? 2 : $mult + 1;
            }
            $rem      = 11 - ( $sum % 11 );
            $expected = ( 11 === $rem ) ? '0' : ( ( 10 === $rem ) ? 'K' : (string) $rem );
            return $dv === $expected;
        }

        if ( 'AR' === $cc ) {
            return (bool) preg_match( '/^[0-9]{7,8}$|^(20|23|24|27|30|33|34)[0-9]{9}$/', $clean );
        }
        if ( 'PE' === $cc ) {
            return (bool) preg_match( '/^[0-9]{8}$|^[0-9]{11}$|^[A-Z0-9]{9,12}$/', $clean );
        }
        if ( 'CO' === $cc ) {
            return (bool) preg_match( '/^[0-9]{6,10}$/', $clean );
        }
        if ( 'MX' === $cc ) {
            return (bool) preg_match( '/^[A-Z&Ñ]{3,4}[0-9]{6}[A-Z0-9]{3}$|^[A-Z]{4}[0-9]{6}[HM][A-Z]{5}[A-Z0-9][0-9]$/u', $clean );
        }
        if ( 'BR' === $cc ) {
            return (bool) preg_match( '/^[0-9]{11}$|^[0-9]{14}$/', $clean );
        }
        if ( 'UY' === $cc ) {
            return (bool) preg_match( '/^[0-9]{7,8}$|^[0-9]{12}$/', $clean );
        }
        if ( 'US' === $cc ) {
            return (bool) preg_match( '/^[0-9]{9}$/', $clean );
        }
        if ( 'ES' === $cc ) {
            return (bool) preg_match( '/^[0-9XYZ][0-9]{7}[A-Z]$|^[ABCDEFGHJKLMNPQRSUVW][0-9]{7}[0-9A-J]$/', $clean );
        }

        $remote = self::get_remote_country_rules( $cc );
        if ( is_array( $remote ) ) {
            $ok_personal = ! empty( $remote['personal'] ) && self::validate_by_declarative_scope( $raw_value, $remote['personal'] );
            $ok_company  = ! empty( $remote['company'] ) && self::validate_by_declarative_scope( $raw_value, $remote['company'] );
            if ( ! empty( $remote['personal'] ) || ! empty( $remote['company'] ) ) {
                return $ok_personal || $ok_company;
            }
        }

        return (bool) preg_match( '/^[A-Z0-9]{4,24}$/', $clean ) && ! preg_match( '/^0+$/', $clean );
    }

    /**
     * Normaliza un teléfono local agregando el prefijo internacional del país si falta.
     *
     * @param string      $phone        Teléfono original.
     * @param string|null $country_code Código ISO-2.
     * @return string
     */
    public static function normalize_phone( $phone, $country_code = null ) {
        $raw = trim( (string) $phone );
        if ( '' === $raw ) {
            return '';
        }
        if ( 0 === strpos( $raw, '+' ) ) {
            return '+' . preg_replace( '/[^0-9]/', '', $raw );
        }
        $digits = preg_replace( '/[^0-9]/', '', $raw );
        if ( '' === $digits ) {
            return '';
        }
        $rule     = self::get_rule( $country_code );
        $dial_num = preg_replace( '/[^0-9]/', '', (string) ( $rule['dial_code'] ?? '' ) );
        if ( '' !== $dial_num && 0 === strpos( $digits, $dial_num ) ) {
            return '+' . $digits;
        }
        return '' !== $dial_num ? '+' . $dial_num . ltrim( $digits, '0' ) : $raw;
    }

    /**
     * Redondea montos según `currencyDecimals` remoto o moneda de cero decimales (CLP, COP, PYG).
     *
     * @param float       $amount   Monto original.
     * @param string|null $currency Código ISO-4217.
     * @return float
     */
    public static function format_cost( $amount, $currency = null ) {
        $curr   = strtoupper( (string) ( $currency ? $currency : ( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'CLP' ) ) );
        $remote = self::get_remote_country_rules();
        if ( is_array( $remote ) && strtoupper( (string) ( $remote['currencyCode'] ?? '' ) ) === $curr && isset( $remote['currencyDecimals'] ) ) {
            return round( (float) $amount, max( 0, min( 4, intval( $remote['currencyDecimals'] ) ) ) );
        }
        $zero = array( 'CLP', 'COP', 'PYG', 'JPY', 'KRW' );
        $dec  = in_array( $curr, $zero, true ) ? 0 : 2;
        return round( (float) $amount, $dec );
    }
}
