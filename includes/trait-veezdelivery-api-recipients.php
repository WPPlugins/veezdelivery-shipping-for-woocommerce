<?php
/**
 * VeezDelivery API Trait: Organization Profile, Multi-Country Settings & Mis Destinatarios
 *
 * @package VeezDelivery_Shipping
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait VeezDelivery_API_Recipients_Trait {

    /**
     * Obtiene y almacena en caché el perfil de la organización conectada (/merchants/me).
     *
     * @param bool $force_refresh Ignorar caché local.
     * @return array|WP_Error
     */
    public function get_organization_profile( $force_refresh = false ) {
        if ( ! $force_refresh ) {
            $cached = get_transient( 'veezdelivery_org_profile_cache' );
            if ( is_array( $cached ) && ! empty( $cached['orgId'] ) ) {
                return $cached;
            }
        }

        $response = $this->request( 'merchants/me', 'GET' );
        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $org = array();
        if ( ! empty( $response['organization'] ) && is_array( $response['organization'] ) ) {
            $org = $response['organization'];
        } elseif ( ! empty( $response['merchant'] ) && is_array( $response['merchant'] ) ) {
            $org = $response['merchant'];
        }
        if ( ! empty( $response['country_rules'] ) && is_array( $response['country_rules'] ) ) {
            $org['country_rules'] = $response['country_rules'];
        }

        if ( ! empty( $org ) ) {
            update_option( 'veezdelivery_org_profile', $org, false );
            set_transient( 'veezdelivery_org_profile_cache', $org, 6 * HOUR_IN_SECONDS );
        }

        return $org;
    }

    /**
     * Lista las organizaciones asociadas al propietario de la cuenta.
     *
     * @return array|WP_Error
     */
    public function get_organizations() {
        return $this->request( 'merchants/organizations', 'GET' );
    }

    /**
     * Actualiza ajustes operativos del comercio (incluyendo auto_save_recipients).
     *
     * @param array $settings Campos a actualizar.
     * @return array|WP_Error
     */
    public function update_merchant_settings( $settings = array() ) {
        return $this->request( 'merchants/settings', 'PATCH', $settings );
    }

    /**
     * Lista destinatarios frecuentes (/api/v1/recipients).
     *
     * @param array $args Parámetros de consulta (q, page, pageSize, limit).
     * @return array|WP_Error
     */
    public function list_recipients( $args = array() ) {
        $endpoint = 'recipients';
        if ( ! empty( $args ) ) {
            $endpoint .= '?' . http_build_query( $args );
        }
        return $this->request( $endpoint, 'GET' );
    }

    /**
     * Busca un destinatario frecuente por documento fiscal (/api/v1/recipients/:taxId).
     *
     * @param string $tax_id RUT/DNI/CUIT/RUC/RFC/CPF/NIT/EIN/NIF.
     * @return array|WP_Error
     */
    public function get_recipient( $tax_id ) {
        return $this->request( 'recipients/' . rawurlencode( (string) $tax_id ), 'GET' );
    }

    /**
     * Crea o actualiza un destinatario frecuente (/api/v1/recipients).
     *
     * @param array $payload Datos del destinatario y direcciones.
     * @return array|WP_Error
     */
    public function upsert_recipient( $payload ) {
        if ( empty( $payload['source'] ) ) {
            $payload['source'] = 'woocommerce';
        }
        return $this->request( 'recipients', 'POST', $payload );
    }

    /**
     * Importa en lote hasta 300 destinatarios desde pedidos/clientes WooCommerce.
     *
     * @param array $items Arreglo de destinatarios.
     * @return array|WP_Error
     */
    public function import_recipients( $items ) {
        return $this->request(
            'recipients/import',
            'POST',
            array( 'items' => array_values( is_array( $items ) ? $items : array() ) )
        );
    }
}
