<?php
/**
 * VeezDelivery Country-Agnostic Identity, Currency & Phone Rules
 * Resuelve reglas exclusivamente desde `country_rules` sincronizado en `veezdelivery_org_profile`
 * aplicando el catálogo matemático puro `checksumAlgorithm` sin países ni códigos ISO hardcodeados.
 *
 * @package VeezDelivery_Shipping
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class VeezDelivery_Country_Rules {

    const ALPHA_MOD23_TABLE    = 'TRWAGMYFPDXBNJZSQVHLCKE';
    const ENTITY_MOD10_LETTERS = 'JABCDEFGHI';

    /**
     * Obtiene las reglas remotas sincronizadas desde `GET /merchants/me` o `/woocommerce/warehouses`.
     *
     * @param string|null $country_code Código ISO opcional.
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
     * Resuelve el código ISO del país operativo activo (organización Veez -> país base WC).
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
        return '';
    }

    /**
     * Obtiene la regla para el país indicado desde `country_rules` sincronizado.
     *
     * @param string|null $country_code ISO country code.
     * @return array
     */
    public static function get_rule( $country_code = null ) {
        $cc     = strtoupper( trim( (string) ( $country_code ? $country_code : self::get_active_country_code() ) ) );
        $remote = self::get_remote_country_rules( $cc );
        if ( is_array( $remote ) ) {
            $personal = isset( $remote['personal'] ) && is_array( $remote['personal'] ) ? $remote['personal'] : array();
            $company  = isset( $remote['company'] ) && is_array( $remote['company'] ) ? $remote['company'] : null;
            $label    = ! empty( $personal['label'] ) ? (string) $personal['label'] : __( 'Documento de identidad', 'veezdelivery-shipping-for-woocommerce' );
            $algo     = ! empty( $personal['checksumAlgorithm'] ) ? (string) $personal['checksumAlgorithm'] : 'none';
            return array(
                'code'                => $cc,
                'label'               => $label,
                'placeholder'         => ! empty( $personal['placeholder'] ) ? (string) $personal['placeholder'] : 'ID',
                'dial_code'           => isset( $remote['dialCode'] ) ? (string) $remote['dialCode'] : '',
                'currency'            => ! empty( $remote['currencyCode'] ) ? strtoupper( (string) $remote['currencyCode'] ) : ( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '' ),
                'decimals'            => isset( $remote['currencyDecimals'] ) ? intval( $remote['currencyDecimals'] ) : 2,
                'format_type'         => ! empty( $personal['formatType'] ) ? (string) $personal['formatType'] : 'alphanumeric_hyphen',
                'checksum_algorithm'  => $algo,
                'min_length'          => isset( $personal['minLength'] ) ? max( 4, min( 20, intval( $personal['minLength'] ) ) ) : 4,
                'max_length'          => isset( $personal['maxLength'] ) ? max( 4, min( 24, intval( $personal['maxLength'] ) ) ) : 24,
                'personal_rule'       => $personal,
                'company_rule'        => $company,
                'admin1_label'        => isset( $remote['admin1Label'] ) ? (string) $remote['admin1Label'] : '',
                'admin2_label'        => isset( $remote['admin2Label'] ) ? (string) $remote['admin2Label'] : '',
                'has_native_checksum' => ! empty( $remote['hasNativeChecksum'] ) || 'none' !== $algo,
                'required'            => true,
            );
        }

        return array(
            'code'                => $cc,
            'label'               => __( 'Documento de identidad', 'veezdelivery-shipping-for-woocommerce' ),
            'placeholder'         => 'ID',
            'dial_code'           => '',
            'currency'            => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
            'decimals'            => 2,
            'format_type'         => 'alphanumeric_hyphen',
            'checksum_algorithm'  => 'none',
            'min_length'          => 4,
            'max_length'          => 24,
            'personal_rule'       => null,
            'company_rule'        => null,
            'has_native_checksum' => false,
            'required'            => true,
        );
    }

    private static function check_prefixes( $clean, $scope_rule ) {
        if ( ! empty( $scope_rule['allowedPrefixes'] ) && is_array( $scope_rule['allowedPrefixes'] ) ) {
            $matched = false;
            foreach ( $scope_rule['allowedPrefixes'] as $p ) {
                if ( '' !== $p && 0 === strpos( $clean, strtoupper( (string) $p ) ) ) {
                    $matched = true;
                    break;
                }
            }
            if ( ! $matched ) {
                return false;
            }
        }
        if ( ! empty( $scope_rule['disallowedPrefixes'] ) && is_array( $scope_rule['disallowedPrefixes'] ) ) {
            foreach ( $scope_rule['disallowedPrefixes'] as $p ) {
                if ( '' !== $p && 0 === strpos( $clean, strtoupper( (string) $p ) ) ) {
                    return false;
                }
            }
        }
        return true;
    }

    private static function is_valid_yymmdd( $str ) {
        if ( ! preg_match( '/^\d{6}$/', $str ) ) {
            return false;
        }
        $mm = intval( substr( $str, 2, 2 ) );
        $dd = intval( substr( $str, 4, 2 ) );
        $days = array( 31, 29, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31 );
        return $mm >= 1 && $mm <= 12 && $dd >= 1 && $dd <= $days[ $mm - 1 ];
    }

    /**
     * Evalúa una regla de ámbito (`personal` o `company`) mediante `checksumAlgorithm` puro.
     */
    public static function validate_by_scope_rule( $raw_value, $scope_rule ) {
        if ( ! is_array( $scope_rule ) ) {
            return false;
        }
        $raw = strtoupper( trim( (string) $raw_value ) );
        if ( '' === $raw ) {
            return false;
        }
        $algo = strtolower( trim( (string) ( $scope_rule['checksumAlgorithm'] ?? 'none' ) ) );
        $fmt  = strtolower( (string) ( $scope_rule['formatType'] ?? 'alphanumeric_hyphen' ) );
        $min  = max( 4, min( 20, intval( $scope_rule['minLength'] ?? 4 ) ) );
        $max  = max( $min, min( 24, intval( $scope_rule['maxLength'] ?? 24 ) ) );
        $d    = preg_replace( '/\D+/', '', $raw );
        $a    = preg_replace( '/[^A-Z0-9]/', '', $raw );

        if ( 'mod11_dv_k' === $algo ) {
            if ( preg_match( '/[^0-9K.\-\s]/', $raw ) ) {
                return false;
            }
            $c = preg_replace( '/[^0-9K]/', '', $raw );
            if ( strlen( $c ) < 2 || strlen( $c ) > 9 ) {
                return false;
            }
            $body = substr( $c, 0, -1 );
            $dv   = substr( $c, -1 );
            if ( ! ctype_digit( $body ) || 0 === intval( $body ) ) {
                return false;
            }
            $sum = 0;
            $mul = 2;
            for ( $i = strlen( $body ) - 1; $i >= 0; $i-- ) {
                $sum += intval( $body[ $i ] ) * $mul;
                $mul  = ( 7 === $mul ) ? 2 : $mul + 1;
            }
            $rem = 11 - ( $sum % 11 );
            $exp = ( 11 === $rem ) ? '0' : ( ( 10 === $rem ) ? 'K' : (string) $rem );
            return $dv === $exp;
        }

        if ( 'mod11_weights_5432765432' === $algo ) {
            if ( preg_match( '/[^0-9.\-\s]/', $raw ) ) {
                return false;
            }
            $short_max = isset( $scope_rule['allowShortDigitsUpTo'] ) ? intval( $scope_rule['allowShortDigitsUpTo'] ) : 0;
            if ( $short_max > 0 && strlen( $d ) >= $min && strlen( $d ) <= $short_max ) {
                return intval( $d ) > 0;
            }
            if ( 11 !== strlen( $d ) || ! self::check_prefixes( $d, $scope_rule ) ) {
                return false;
            }
            $w    = array( 5, 4, 3, 2, 7, 6, 5, 4, 3, 2 );
            $sum  = 0;
            for ( $i = 0; $i < 10; $i++ ) {
                $sum += intval( $d[ $i ] ) * $w[ $i ];
            }
            $rem1 = isset( $scope_rule['rem1Digit'] ) ? intval( $scope_rule['rem1Digit'] ) : ( 'alphanumeric_hyphen' === $fmt ? 9 : 0 );
            if ( 0 === $rem1 ) {
                $diff = 11 - ( $sum % 11 );
                $dv   = ( 10 === $diff ) ? 0 : ( ( 11 === $diff ) ? 1 : $diff );
                return $dv === intval( $d[10] );
            }
            $rem = $sum % 11;
            $dv  = ( 0 === $rem ) ? 0 : ( ( 1 === $rem ) ? $rem1 : 11 - $rem );
            return $dv === intval( $d[10] );
        }

        if ( 'mod11_weights_41_3' === $algo ) {
            if ( preg_match( '/[^0-9.\-\s]/', $raw ) || 10 !== strlen( $d ) || ! self::check_prefixes( $d, $scope_rule ) ) {
                return false;
            }
            $w   = array( 41, 37, 29, 23, 19, 17, 13, 7, 3 );
            $sum = 0;
            for ( $i = 0; $i < 9; $i++ ) {
                $sum += intval( $d[ $i ] ) * $w[ $i ];
            }
            $rem = $sum % 11;
            return ( $rem <= 1 ? $rem : 11 - $rem ) === intval( $d[9] );
        }

        if ( 'mod11_double_11' === $algo ) {
            if ( preg_match( '/[^0-9.\-\s]/', $raw ) || 11 !== strlen( $d ) || preg_match( '/^(\d)\1{10}$/', $d ) ) {
                return false;
            }
            $s1 = 0;
            $s2 = 0;
            for ( $i = 0; $i < 9; $i++ ) {
                $s1 += intval( $d[ $i ] ) * ( 10 - $i );
            }
            for ( $i = 0; $i < 10; $i++ ) {
                $s2 += intval( $d[ $i ] ) * ( 11 - $i );
            }
            $r1 = ( $s1 * 10 ) % 11;
            $r2 = ( $s2 * 10 ) % 11;
            return ( 10 === $r1 ? 0 : $r1 ) === intval( $d[9] ) && ( 10 === $r2 ? 0 : $r2 ) === intval( $d[10] );
        }

        if ( 'mod11_double_14' === $algo ) {
            if ( preg_match( '/[^0-9.\-\s\/]/', $raw ) || 14 !== strlen( $d ) || preg_match( '/^(\d)\1{13}$/', $d ) ) {
                return false;
            }
            $w1 = array( 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2 );
            $w2 = array( 6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2 );
            $s1 = 0;
            $s2 = 0;
            for ( $i = 0; $i < 12; $i++ ) {
                $s1 += intval( $d[ $i ] ) * $w1[ $i ];
            }
            for ( $i = 0; $i < 13; $i++ ) {
                $s2 += intval( $d[ $i ] ) * $w2[ $i ];
            }
            $dv1 = ( $s1 % 11 < 2 ) ? 0 : 11 - ( $s1 % 11 );
            $dv2 = ( $s2 % 11 < 2 ) ? 0 : 11 - ( $s2 % 11 );
            return $dv1 === intval( $d[12] ) && $dv2 === intval( $d[13] );
        }

        if ( 'mod10_weights_2987634' === $algo ) {
            if ( preg_match( '/[^0-9.\-\s]/', $raw ) || strlen( $d ) < 7 || strlen( $d ) > 8 || 0 === intval( $d ) ) {
                return false;
            }
            $p   = str_pad( $d, 8, '0', STR_PAD_LEFT );
            $w   = array( 2, 9, 8, 7, 6, 3, 4 );
            $sum = 0;
            for ( $i = 0; $i < 7; $i++ ) {
                $sum += intval( $p[ $i ] ) * $w[ $i ];
            }
            return ( ( 10 - ( $sum % 10 ) ) % 10 ) === intval( $p[7] );
        }

        if ( 'mod11_weights_43298765432' === $algo ) {
            $dept = intval( substr( $d, 0, 2 ) );
            if ( preg_match( '/[^0-9.\-\s]/', $raw ) || 12 !== strlen( $d ) || $dept < 1 || $dept > 21 || '000000' === substr( $d, 2, 6 ) || '00' !== substr( $d, 8, 2 ) ) {
                return false;
            }
            $w   = array( 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2 );
            $sum = 0;
            for ( $i = 0; $i < 11; $i++ ) {
                $sum += intval( $d[ $i ] ) * $w[ $i ];
            }
            $rem = $sum % 11;
            return 1 !== $rem && ( 0 === $rem ? 0 : 11 - $rem ) === intval( $d[11] );
        }

        if ( 'mod23_alpha' === $algo ) {
            if ( ! preg_match( '/^([0-9]{8}|[XYZ][0-9]{7})[A-Z]$/', $a ) ) {
                return false;
            }
            $mapped = strtr( substr( $a, 0, 1 ), array( 'X' => '0', 'Y' => '1', 'Z' => '2' ) ) . substr( $a, 1 );
            $table  = self::ALPHA_MOD23_TABLE;
            return $table[ intval( substr( $mapped, 0, 8 ) ) % 23 ] === $mapped[8];
        }

        if ( 'mod10_entity_alnum' === $algo ) {
            if ( ! preg_match( '/^[ABCDEFGHJNPQRSUVW]\d{7}[0-9A-J]$/', $a ) ) {
                return false;
            }
            $sum = 0;
            for ( $i = 0; $i < 7; $i++ ) {
                $n    = intval( $a[ $i + 1 ] );
                $sum += ( 1 === $i % 2 ) ? $n : intval( floor( ( $n * 2 ) / 10 ) ) + ( ( $n * 2 ) % 10 );
            }
            $cd      = ( 10 - ( $sum % 10 ) ) % 10;
            $letters = self::ENTITY_MOD10_LETTERS;
            $cl      = $letters[ $cd ];
            if ( false !== strpos( 'KPQRSNW', $a[0] ) ) {
                return $a[8] === $cl;
            }
            if ( false !== strpos( 'ABEH', $a[0] ) ) {
                return $a[8] === (string) $cd;
            }
            return $a[8] === (string) $cd || $a[8] === $cl;
        }

        if ( 'alnum_date_yymmdd' === $algo ) {
            $c = preg_replace( '/[^A-Z0-9Ñ&]/u', '', $raw );
            if ( 12 === $min && 12 === $max ) {
                return 1 === preg_match( '/^[A-Z&Ñ]{3}\d{6}[A-Z0-9]{3}$/u', $c ) && self::is_valid_yymmdd( substr( $c, 3, 6 ) );
            }
            if ( 1 === preg_match( '/^[A-Z&Ñ]{4}\d{6}[A-Z0-9]{3}$/u', $c ) ) {
                return self::is_valid_yymmdd( substr( $c, 4, 6 ) );
            }
            return $max >= 18 && 1 === preg_match( '/^[A-Z]{4}\d{6}[HMX][A-Z]{5}[A-Z0-9]\d$/', $c ) && self::is_valid_yymmdd( substr( $c, 4, 6 ) );
        }

        if ( 'digits' === $fmt ) {
            return ! preg_match( '/[^0-9.\s-]/', $raw ) && strlen( $d ) >= $min && strlen( $d ) <= $max && 1 === preg_match( '/[1-9]/', $d ) && self::check_prefixes( $d, $scope_rule );
        }
        if ( 'alphanumeric' === $fmt ) {
            return ! preg_match( '/[^A-Z0-9.\s]/', $raw ) && strlen( $a ) >= $min && strlen( $a ) <= $max && ! preg_match( '/^0+$/', $a ) && self::check_prefixes( $a, $scope_rule );
        }
        return ! preg_match( '/[^A-Z0-9.\-\s\/]/', $raw ) && strlen( $a ) >= $min && strlen( $a ) <= $max && ! preg_match( '/^0+$/', $a ) && self::check_prefixes( $a, $scope_rule );
    }

    /**
     * Valida el documento según `country_rules` sincronizado de la organización.
     */
    public static function validate_tax_id( $raw_value, $country_code = null ) {
        $cc     = strtoupper( trim( (string) ( $country_code ? $country_code : self::get_active_country_code() ) ) );
        $remote = self::get_remote_country_rules( $cc );
        if ( is_array( $remote ) && ( ! empty( $remote['personal'] ) || ! empty( $remote['company'] ) ) ) {
            $ok_personal = ! empty( $remote['personal'] ) && self::validate_by_scope_rule( $raw_value, $remote['personal'] );
            $ok_company  = ! empty( $remote['company'] ) && self::validate_by_scope_rule( $raw_value, $remote['company'] );
            return $ok_personal || $ok_company;
        }
        $clean = strtoupper( preg_replace( '/[^0-9A-Za-z]/', '', (string) $raw_value ) );
        return (bool) preg_match( '/^[A-Z0-9]{4,24}$/', $clean ) && ! preg_match( '/^0+$/', $clean );
    }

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

    public static function format_cost( $amount, $currency = null ) {
        $curr   = strtoupper( (string) ( $currency ? $currency : ( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '' ) ) );
        $remote = self::get_remote_country_rules();
        if ( is_array( $remote ) && strtoupper( (string) ( $remote['currencyCode'] ?? '' ) ) === $curr && isset( $remote['currencyDecimals'] ) ) {
            return round( (float) $amount, max( 0, min( 4, intval( $remote['currencyDecimals'] ) ) ) );
        }
        $zero = array( 'CLP', 'COP', 'PYG', 'JPY', 'KRW' );
        $dec  = in_array( $curr, $zero, true ) ? 0 : 2;
        return round( (float) $amount, $dec );
    }
}
