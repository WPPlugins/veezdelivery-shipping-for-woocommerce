<?php
/**
 * VeezDelivery WooCommerce Integration Settings Screen
 *
 * @package VeezDelivery_Shipping
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

class VeezDelivery_Integration extends WC_Integration {

    /**
     * Constructor.
     */
    public function __construct() {
        $this->id                 = 'veezdelivery_integration';
        $this->method_title       = __( 'VeezDelivery', 'veezdelivery-shipping-for-woocommerce' );
        $this->method_description = __( 'Configuración global y credenciales para la integración con VeezDelivery.', 'veezdelivery-shipping-for-woocommerce' );

        // Load the settings.
        $this->init_form_fields();
        $this->init_settings();

        // Bind actions.
        add_action( 'woocommerce_update_options_integration_' . $this->id, array( $this, 'process_admin_options' ) );
    }

    /**
     * Save settings, invalidate stale caches/zones if API credentials changed,
     * perform hosting connection handshake, and immediately sync warehouses.
     *
     * @return bool
     */
    public function process_admin_options() {
        $previous_fp = class_exists( 'VeezDelivery_API' )
            ? VeezDelivery_API::get_active_credentials()['fingerprint']
            : '';

        $saved = parent::process_admin_options();

        $active_creds = class_exists( 'VeezDelivery_API' )
            ? VeezDelivery_API::get_active_credentials()
            : array( 'api_key' => '', 'fingerprint' => '' );
        $active_key   = $active_creds['api_key'];
        $new_fp       = $active_creds['fingerprint'];
        $stored_fp    = get_option( 'veezdelivery_api_key_fingerprint', false );

        $credentials_changed = ( $previous_fp !== $new_fp ) || ( false !== $stored_fp && (string) $stored_fp !== $new_fp );

        if ( $credentials_changed && class_exists( 'VeezDelivery_API' ) ) {
            $cleared_zones = VeezDelivery_API::purge_account_caches_and_zones( true );
            update_option( 'veezdelivery_api_key_fingerprint', $new_fp, false );

            if ( $cleared_zones > 0 ) {
                WC_Admin_Settings::add_message(
                    __( 'VeezDelivery: Se detectó un cambio de API Key o modo. Se limpiaron las bodegas anteriores de tus zonas de envío para evitar conflictos; selecciona una bodega de la nueva cuenta en WooCommerce → Ajustes → Envío.', 'veezdelivery-shipping-for-woocommerce' )
                );
            }
        }

        if ( empty( $active_key ) || ! class_exists( 'VeezDelivery_API' ) ) {
            if ( class_exists( 'VeezDelivery_API' ) ) {
                update_option( 'veezdelivery_api_key_fingerprint', '', false );
            }
            return $saved;
        }

        $api                  = new VeezDelivery_API();
        $auto_save_recipients = 'yes' === $this->get_option( 'auto_save_recipients', 'no' );
        $response             = $api->activate_connection();
        $api->update_merchant_settings( array( 'auto_save_recipients' => $auto_save_recipients ) );
        $org_profile          = $api->get_organization_profile( true );
        if ( ! is_wp_error( $org_profile ) && ! empty( $org_profile ) ) {
            update_option( 'veezdelivery_org_profile', $org_profile, false );
        }

        if ( is_wp_error( $response ) ) {
            $err_msg = $response->get_error_message();
            update_option(
                'veezdelivery_connection_status',
                array(
                    'connected'   => false,
                    'status'      => 'error',
                    'message'     => $err_msg,
                    'host'        => function_exists( 'home_url' ) ? home_url() : '',
                    'checked_at'  => current_time( 'mysql' ),
                ),
                false
            );
            WC_Admin_Settings::add_error(
                sprintf(
                    /* translators: %s: error message returned by VeezDelivery */
                    __( 'VeezDelivery: No se pudo activar la conexión de este sitio web (%s). Verifica tu clave API y el estado de la conexión en tu panel.', 'veezdelivery-shipping-for-woocommerce' ),
                    $err_msg
                )
            );
        } elseif ( ! empty( $response['success'] ) ) {
            $conn = isset( $response['connection'] ) && is_array( $response['connection'] ) ? $response['connection'] : array();
            $host = isset( $conn['host'] ) ? $conn['host'] : ( function_exists( 'home_url' ) ? home_url() : '' );
            update_option(
                'veezdelivery_connection_status',
                array(
                    'connected'     => true,
                    'status'        => isset( $conn['status'] ) ? $conn['status'] : 'active',
                    'connection_id' => isset( $conn['id'] ) ? $conn['id'] : '',
                    'host'          => $host,
                    'environment'   => isset( $conn['environment'] ) ? $conn['environment'] : 'production',
                    'checked_at'    => current_time( 'mysql' ),
                ),
                false
            );
            WC_Admin_Settings::add_message(
                sprintf(
                    /* translators: %s: connected website host */
                    __( 'VeezDelivery: Conexión activada inmediatamente para el sitio %s.', 'veezdelivery-shipping-for-woocommerce' ),
                    $host
                )
            );
        }

        // Immediately sync warehouses and vehicle types for the active API Key.
        $sync = VeezDelivery_API::sync_warehouses_and_cartypes( true );
        if ( ! empty( $sync['success'] ) ) {
            if ( false === $stored_fp && ! $credentials_changed ) {
                $valid_ids = array();
                foreach ( $sync['warehouses'] as $wh ) {
                    if ( is_array( $wh ) && isset( $wh['id'] ) ) {
                        $valid_ids[] = strval( $wh['id'] );
                    }
                }
                VeezDelivery_API::prune_invalid_zone_warehouses( $valid_ids );
            }
            if ( $credentials_changed ) {
                WC_Admin_Settings::add_message(
                    sprintf(
                        /* translators: %d: number of synced warehouses */
                        __( 'VeezDelivery: Bodegas sincronizadas con la nueva cuenta (%d bodegas encontradas).', 'veezdelivery-shipping-for-woocommerce' ),
                        intval( $sync['count'] )
                    )
                );
            }
        } elseif ( ! empty( $sync['error'] ) && $credentials_changed ) {
            WC_Admin_Settings::add_error(
                sprintf(
                    /* translators: %s: error message */
                    __( 'VeezDelivery: No se pudieron sincronizar las bodegas de la nueva cuenta (%s).', 'veezdelivery-shipping-for-woocommerce' ),
                    $sync['error']
                )
            );
        }

        return $saved;
    }

    /**
     * Define the form fields for this integration.
     */
    public function init_form_fields() {
        $this->form_fields = array(
            'enabled' => array(
                'title'       => __( 'Activar/Desactivar', 'veezdelivery-shipping-for-woocommerce' ),
                'type'        => 'checkbox',
                'label'       => __( 'Habilitar método de envío VeezDelivery', 'veezdelivery-shipping-for-woocommerce' ),
                'default'     => 'yes',
                'description' => __( 'Activa el método de envío VeezDelivery en tu checkout de WooCommerce.', 'veezdelivery-shipping-for-woocommerce' ),
                'desc_tip'    => true,
            ),
            'test_mode' => array(
                'title'       => __( 'Modo Pruebas / Sandbox', 'veezdelivery-shipping-for-woocommerce' ),
                'type'        => 'checkbox',
                'label'       => __( 'Habilitar Modo Test (Simulación aislada: NO despacha choferes reales)', 'veezdelivery-shipping-for-woocommerce' ),
                'default'     => 'no',
                'description' => __( 'Utiliza la clave de pruebas para simular cotizaciones y compras de prueba sin generar costos ni avisos a choferes.', 'veezdelivery-shipping-for-woocommerce' ),
                'desc_tip'    => false,
            ),
            'api_key' => array(
                'title'       => __( 'API Key global / Producción', 'veezdelivery-shipping-for-woocommerce' ),
                'type'        => 'password',
                'description' => __( 'Clave pública global de tu cuenta u organización (empieza con vz_acc_...). También compatible con claves legado vz_live_....', 'veezdelivery-shipping-for-woocommerce' ),
                'default'     => '',
                'desc_tip'    => true,
            ),
            'api_secret' => array(
                'title'       => __( 'Clave secreta (API Secret)', 'veezdelivery-shipping-for-woocommerce' ),
                'type'        => 'password',
                'description' => __( 'Clave secreta única de esta conexión para autenticar llamadas y webhooks (empieza con vz_sec_live_... o vz_sec_test_...).', 'veezdelivery-shipping-for-woocommerce' ),
                'default'     => '',
                'desc_tip'    => true,
            ),
            'test_api_key' => array(
                'title'       => __( 'API Key Sandbox (legado)', 'veezdelivery-shipping-for-woocommerce' ),
                'type'        => 'password',
                'description' => __( 'Opcional (solo para claves legado vz_test_...). Con la clave global vz_acc_..., usa el API Secret vz_sec_test_... de tu conexión de pruebas.', 'veezdelivery-shipping-for-woocommerce' ),
                'default'     => '',
                'desc_tip'    => true,
            ),
            'trigger_status' => array(
                'title'       => __( 'Estado para Despacho', 'veezdelivery-shipping-for-woocommerce' ),
                'type'        => 'select',
                'description' => __( 'Selecciona en qué estado de WooCommerce debe entrar el pedido para emitir automáticamente la solicitud de despacho a VeezDelivery (ej: Procesando).', 'veezdelivery-shipping-for-woocommerce' ),
                'default'     => 'wc-processing',
                'options'     => function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array(
                    'wc-processing' => 'Procesando',
                    'wc-completed'  => 'Completado',
                    'wc-on-hold'    => 'En espera',
                ),
                'desc_tip'    => true,
            ),
            'auto_complete_order' => array(
                'title'       => __( 'Sincronización de Estado', 'veezdelivery-shipping-for-woocommerce' ),
                'type'        => 'checkbox',
                'label'       => __( 'Cambiar estado de pedido a "Entregado" al ser entregado', 'veezdelivery-shipping-for-woocommerce' ),
                'default'     => 'yes',
                'description' => __( 'Cuando el conductor entrega exitosamente el paquete, el pedido de WooCommerce pasará automáticamente al nuevo estado personalizado "Entregado".', 'veezdelivery-shipping-for-woocommerce' ),
                'desc_tip'    => false,
            ),
            'notify_admin_on_delivery' => array(
                'title'       => __( 'Notificación al Admin', 'veezdelivery-shipping-for-woocommerce' ),
                'type'        => 'checkbox',
                'label'       => __( 'Notificar al administrador de la tienda cuando el pedido sea entregado', 'veezdelivery-shipping-for-woocommerce' ),
                'default'     => 'yes',
                'description' => __( 'Envía un correo de notificación al administrador de la tienda tan pronto como el repartidor confirme la entrega.', 'veezdelivery-shipping-for-woocommerce' ),
                'desc_tip'    => false,
            ),
            'auto_save_recipients' => array(
                'title'       => __( 'Mis Destinatarios', 'veezdelivery-shipping-for-woocommerce' ),
                'type'        => 'checkbox',
                'label'       => __( 'Guardar destinatarios automáticamente en Mis destinatarios de Veez', 'veezdelivery-shipping-for-woocommerce' ),
                'default'     => 'yes',
                'description' => __( 'Sincroniza automáticamente los datos de entrega de tus compradores en la libreta privada Mis destinatarios de tu organización en VeezDelivery (respetando el país de operación).', 'veezdelivery-shipping-for-woocommerce' ),
                'desc_tip'    => false,
            ),
            'enable_telemetry' => array(
                'title'       => __( 'Reportes de Errores', 'veezdelivery-shipping-for-woocommerce' ),
                'type'        => 'checkbox',
                'label'       => __( 'Enviar reportes técnicos anónimos de errores del plugin a VeezDelivery', 'veezdelivery-shipping-for-woocommerce' ),
                'default'     => 'no',
                'description' => __( 'Opcional (opt-in): ayuda al equipo técnico de VeezDelivery a detectar fallos de conexión o compatibilidad más rápido. No envía datos personales de clientes ni claves API.', 'veezdelivery-shipping-for-woocommerce' ),
                'desc_tip'    => false,
            ),
        );
    }

    /**
     * Handle clearing VeezDelivery system logs via admin-post.php.
     * Avoids placing a nested <form> inside WooCommerce's #mainform, which would
     * prematurely close #mainform and break the "Save changes" button.
     */
    public static function handle_clear_logs() {
        check_admin_referer( 'veezdelivery_clear_logs_action', 'veezdelivery_clear_logs_nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'No tienes permisos suficientes para realizar esta acción.', 'veezdelivery-shipping-for-woocommerce' ) );
        }

        delete_option( 'veezdelivery_system_logs' );

        $redirect_url = add_query_arg(
            array(
                'page'                      => 'wc-settings',
                'tab'                       => 'integration',
                'section'                   => 'veezdelivery_integration',
                'veezdelivery_logs_cleared' => '1',
            ),
            admin_url( 'admin.php' )
        );

        wp_safe_redirect( $redirect_url );
        exit;
    }

    /**
     * Handle manual warehouse & vehicle-type synchronization via admin-post.php.
     */
    public static function handle_sync_warehouses() {
        check_admin_referer( 'veezdelivery_sync_warehouses_action', 'veezdelivery_sync_warehouses_nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'No tienes permisos suficientes para realizar esta acción.', 'veezdelivery-shipping-for-woocommerce' ) );
        }

        $query_args = array(
            'page'    => 'wc-settings',
            'tab'     => 'integration',
            'section' => 'veezdelivery_integration',
        );

        if ( class_exists( 'VeezDelivery_API' ) ) {
            VeezDelivery_API::ensure_account_context_fresh();
            $api_client = new VeezDelivery_API();
            $api_client->get_organization_profile( true );
            $sync = VeezDelivery_API::sync_warehouses_and_cartypes( true );

            if ( ! empty( $sync['success'] ) ) {
                // Reconcile zones in case a warehouse was deleted in the merchant's panel.
                $valid_ids = array();
                foreach ( $sync['warehouses'] as $wh ) {
                    if ( is_array( $wh ) && isset( $wh['id'] ) ) {
                        $valid_ids[] = strval( $wh['id'] );
                    }
                }
                VeezDelivery_API::prune_invalid_zone_warehouses( $valid_ids );

                $query_args['veezdelivery_warehouses_synced'] = '1';
                $query_args['veezdelivery_wh_count']          = intval( $sync['count'] );
            } else {
                $query_args['veezdelivery_warehouses_sync_error'] = rawurlencode(
                    ! empty( $sync['error'] )
                        ? $sync['error']
                        : __( 'No se pudieron sincronizar las bodegas.', 'veezdelivery-shipping-for-woocommerce' )
                );
            }
        }

        wp_safe_redirect( add_query_arg( $query_args, admin_url( 'admin.php' ) ) );
        exit;
    }

    /**
     * Sincroniza los clientes de los últimos pedidos WooCommerce hacia Mis destinatarios (/api/v1/recipients/import).
     */
    public static function handle_sync_recipients() {
        check_admin_referer( 'veezdelivery_sync_recipients_action', 'veezdelivery_sync_recipients_nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'No tienes permisos suficientes para realizar esta acción.', 'veezdelivery-shipping-for-woocommerce' ) );
        }

        $query_args = array(
            'page'    => 'wc-settings',
            'tab'     => 'integration',
            'section' => 'veezdelivery_integration',
        );

        $orders = wc_get_orders( array( 'limit' => 100, 'orderby' => 'date', 'order' => 'DESC' ) );
        $items  = array();
        $seen   = array();
        $cc     = class_exists( 'VeezDelivery_Country_Rules' ) ? VeezDelivery_Country_Rules::get_active_country_code() : '';

        foreach ( $orders as $order ) {
            $tax_id = $order->get_meta( '_billing_tax_id' ) ?: $order->get_meta( '_billing_rut' ) ?: $order->get_meta( 'billing_rut' );
            $tax_id = trim( (string) $tax_id );
            if ( '' === $tax_id || isset( $seen[ $tax_id ] ) ) {
                continue;
            }
            $seen[ $tax_id ] = true;
            $addr_1 = $order->get_shipping_address_1() ?: $order->get_billing_address_1();
            $addr_2 = $order->get_shipping_address_2() ?: $order->get_billing_address_2();
            $city   = $order->get_shipping_city() ?: $order->get_billing_city();
            $state  = $order->get_shipping_state() ?: $order->get_billing_state();
            $addr   = implode( ', ', array_filter( array( $addr_1, $city, $state, $cc ) ) );

            $items[] = array(
                'tax_id'     => $tax_id,
                'first_name' => $order->get_shipping_first_name() ?: $order->get_billing_first_name(),
                'last_name'  => $order->get_shipping_last_name() ?: $order->get_billing_last_name(),
                'phone'      => class_exists( 'VeezDelivery_Country_Rules' )
                    ? VeezDelivery_Country_Rules::normalize_phone( $order->get_billing_phone(), $cc )
                    : $order->get_billing_phone(),
                'email'      => $order->get_billing_email(),
                'source'     => 'woocommerce',
                'addresses'  => ! empty( $addr ) ? array(
                    array(
                        'label'       => __( 'Dirección WooCommerce', 'veezdelivery-shipping-for-woocommerce' ),
                        'address'     => $addr,
                        'comuna'      => $city,
                        'region'      => $state,
                        'unit_number' => $addr_2,
                        'isDefault'   => true,
                    ),
                ) : array(),
            );
        }

        if ( ! empty( $items ) && class_exists( 'VeezDelivery_API' ) ) {
            $api = new VeezDelivery_API();
            $res = $api->import_recipients( $items );
            if ( ! is_wp_error( $res ) && ! empty( $res['success'] ) ) {
                $query_args['veezdelivery_recipients_synced'] = intval( $res['importedCount'] ?? 0 );
            } else {
                $err_msg = is_wp_error( $res ) ? $res->get_error_message() : __( 'Error sincronizando destinatarios.', 'veezdelivery-shipping-for-woocommerce' );
                $query_args['veezdelivery_recipients_error'] = rawurlencode( $err_msg );
            }
        } else {
            $query_args['veezdelivery_recipients_synced'] = 0;
        }

        wp_safe_redirect( add_query_arg( $query_args, admin_url( 'admin.php' ) ) );
        exit;
    }

    /**
     * Render a persistent admin notice when an API Key or mode change cleared shipping zone warehouses.
     */
    public static function render_reconfig_admin_notice() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            return;
        }

        if ( 'yes' !== get_option( 'veezdelivery_needs_warehouse_reconfig', 'no' ) ) {
            return;
        }

        $shipping_url = admin_url( 'admin.php?page=wc-settings&tab=shipping' );
        echo '<div class="notice notice-warning" style="border-radius: 8px; border-left-color: #F59E0B;"><p>' .
            '<strong>' . esc_html__( 'VeezDelivery: Requiere seleccionar bodega de despacho.', 'veezdelivery-shipping-for-woocommerce' ) . '</strong> ' .
            esc_html__( 'Se detectó un cambio de cuenta/API Key o se eliminó una bodega previa. Por favor selecciona una bodega activa de tu cuenta en tus zonas de envío para reanudar las cotizaciones y despachos.', 'veezdelivery-shipping-for-woocommerce' ) . ' ' .
            '<a href="' . esc_url( $shipping_url ) . '" style="font-weight: 600;">' . esc_html__( 'Ir a Zonas de envío →', 'veezdelivery-shipping-for-woocommerce' ) . '</a>' .
            '</p></div>';
    }

    /**
     * Override admin_options to render settings form plus the system logs section.
     */
    public function admin_options() {
        if ( isset( $_GET['veezdelivery_logs_cleared'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['veezdelivery_logs_cleared'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            echo '<div class="notice notice-success is-dismissible" style="border-radius: 8px; border-left-color: #10B981;"><p>' . esc_html__( 'Logs del sistema de VeezDelivery eliminados con éxito.', 'veezdelivery-shipping-for-woocommerce' ) . '</p></div>';
        }

        if ( isset( $_GET['veezdelivery_warehouses_synced'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['veezdelivery_warehouses_synced'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $wh_count = isset( $_GET['veezdelivery_wh_count'] ) ? absint( $_GET['veezdelivery_wh_count'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            echo '<div class="notice notice-success is-dismissible" style="border-radius: 8px; border-left-color: #10B981;"><p>' .
                esc_html(
                    sprintf(
                        /* translators: %d: number of synced warehouses */
                        __( 'Bodegas de VeezDelivery sincronizadas correctamente (%d bodegas encontradas para la cuenta activa).', 'veezdelivery-shipping-for-woocommerce' ),
                        $wh_count
                    )
                ) .
                '</p></div>';
        } elseif ( isset( $_GET['veezdelivery_warehouses_sync_error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $sync_err = sanitize_text_field( rawurldecode( wp_unslash( $_GET['veezdelivery_warehouses_sync_error'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            echo '<div class="notice notice-error is-dismissible" style="border-radius: 8px; border-left-color: #DC2626;"><p><strong>' .
                esc_html__( 'Error al sincronizar bodegas:', 'veezdelivery-shipping-for-woocommerce' ) . '</strong> ' .
                esc_html( $sync_err ) .
                '</p></div>';
        }

        if ( isset( $_GET['veezdelivery_recipients_synced'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $rec_count = absint( $_GET['veezdelivery_recipients_synced'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            echo '<div class="notice notice-success is-dismissible" style="border-radius: 8px; border-left-color: #10B981;"><p>' .
                esc_html( sprintf( __( 'Mis destinatarios sincronizados con VeezDelivery (%d clientes procesados).', 'veezdelivery-shipping-for-woocommerce' ), $rec_count ) ) .
                '</p></div>';
        } elseif ( isset( $_GET['veezdelivery_recipients_error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $rec_err = sanitize_text_field( rawurldecode( wp_unslash( $_GET['veezdelivery_recipients_error'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            echo '<div class="notice notice-error is-dismissible" style="border-radius: 8px; border-left-color: #DC2626;"><p><strong>' .
                esc_html__( 'Error sincronizando Mis destinatarios:', 'veezdelivery-shipping-for-woocommerce' ) . '</strong> ' . esc_html( $rec_err ) . '</p></div>';
        }

        $sync_warehouses_url = wp_nonce_url(
            admin_url( 'admin-post.php?action=veezdelivery_sync_warehouses' ),
            'veezdelivery_sync_warehouses_action',
            'veezdelivery_sync_warehouses_nonce'
        );
        $sync_recipients_url = wp_nonce_url(
            admin_url( 'admin-post.php?action=veezdelivery_sync_recipients' ),
            'veezdelivery_sync_recipients_action',
            'veezdelivery_sync_recipients_nonce'
        );

        $org_profile = get_option( 'veezdelivery_org_profile', array() );
        if ( is_array( $org_profile ) && ! empty( $org_profile['orgId'] ) ) {
            $org_cc   = strtoupper( (string) ( $org_profile['countryCode'] ?? '' ) );
            $wc_base  = function_exists( 'wc_get_base_location' ) ? wc_get_base_location() : array();
            $wc_cc    = strtoupper( (string) ( $wc_base['country'] ?? '' ) );
            $org_name = $org_profile['businessName'] ?? $org_profile['storeName'] ?? $org_profile['orgId'];
            echo '<div style="background:#ffffff;border:1px solid #E2E8F0;border-radius:12px;padding:14px 16px;margin:12px 0;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">' .
                '<div><strong>' . esc_html__( 'Organización Veez conectada:', 'veezdelivery-shipping-for-woocommerce' ) . '</strong> ' .
                esc_html( $org_name ) . ' (<code>' . esc_html( $org_profile['orgId'] ) . '</code>)' .
                ( ! empty( $org_profile['taxId'] ) ? ' &middot; ' . esc_html( $org_profile['taxId'] ) : '' ) .
                ( ! empty( $org_cc ) ? ' &middot; ' . esc_html( $org_cc . ' / ' . ( $org_profile['currencyCode'] ?? '' ) ) : '' ) .
                '</div>' .
                '<div style="display:flex;gap:8px;flex-wrap:wrap;">' .
                '<a href="' . esc_url( $sync_warehouses_url ) . '" class="button button-secondary" style="border-radius:9999px;">' . esc_html__( 'Sincronizar organización y bodegas', 'veezdelivery-shipping-for-woocommerce' ) . '</a>' .
                '<a href="' . esc_url( $sync_recipients_url ) . '" class="button button-secondary" style="border-radius:9999px;">' . esc_html__( 'Sincronizar Mis destinatarios', 'veezdelivery-shipping-for-woocommerce' ) . '</a>' .
                '</div></div>';
            if ( ! empty( $org_cc ) && ! empty( $wc_cc ) && $org_cc !== $wc_cc ) {
                echo '<div class="notice notice-warning" style="border-radius:8px;border-left-color:#F59E0B;"><p><strong>' .
                    esc_html__( 'Advertencia de país:', 'veezdelivery-shipping-for-woocommerce' ) . '</strong> ' .
                    esc_html( sprintf( __( 'Tu organización en Veez opera en %1$s pero tu tienda WooCommerce está configurada en %2$s. VeezDelivery valida cobertura e identidad fiscal según el país inmutable de tu organización (%1$s).', 'veezdelivery-shipping-for-woocommerce' ), $org_cc, $wc_cc ) ) .
                    '</p></div>';
            }
        }

        $conn_status = get_option( 'veezdelivery_connection_status', array() );
        if ( ! empty( $conn_status ) && is_array( $conn_status ) ) {
            if ( ! empty( $conn_status['connected'] ) ) {
                echo '<div class="notice notice-success" style="border-radius: 8px; border-left-color: #16A34A; margin: 12px 0; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; padding: 10px 14px;"><p style="margin: 0;"><strong>' .
                    esc_html__( 'Sitio conectado y activo:', 'veezdelivery-shipping-for-woocommerce' ) . '</strong> ' .
                    esc_html( isset( $conn_status['host'] ) ? $conn_status['host'] : '' ) .
                    ' &middot; ' .
                    esc_html__( 'Última verificación:', 'veezdelivery-shipping-for-woocommerce' ) . ' ' .
                    esc_html( isset( $conn_status['checked_at'] ) ? $conn_status['checked_at'] : '' ) .
                    '</p>' .
                    '<a href="' . esc_url( $sync_warehouses_url ) . '" class="button button-secondary" style="border-radius: 8px;">' .
                    esc_html__( 'Sincronizar bodegas', 'veezdelivery-shipping-for-woocommerce' ) .
                    '</a></div>';
            } elseif ( ! empty( $conn_status['message'] ) ) {
                echo '<div class="notice notice-error" style="border-radius: 8px; border-left-color: #DC2626; margin: 12px 0; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; padding: 10px 14px;"><p style="margin: 0;"><strong>' .
                    esc_html__( 'Error de conexión del sitio:', 'veezdelivery-shipping-for-woocommerce' ) . '</strong> ' .
                    esc_html( $conn_status['message'] ) .
                    '</p>' .
                    '<a href="' . esc_url( $sync_warehouses_url ) . '" class="button button-secondary" style="border-radius: 8px;">' .
                    esc_html__( 'Sincronizar bodegas', 'veezdelivery-shipping-for-woocommerce' ) .
                    '</a></div>';
            }
        } else {
            $active_creds = class_exists( 'VeezDelivery_API' ) ? VeezDelivery_API::get_active_credentials() : array();
            if ( ! empty( $active_creds['api_key'] ) ) {
                echo '<div style="margin: 12px 0;">' .
                    '<a href="' . esc_url( $sync_warehouses_url ) . '" class="button button-secondary" style="border-radius: 8px;">' .
                    esc_html__( 'Sincronizar bodegas ahora', 'veezdelivery-shipping-for-woocommerce' ) .
                    '</a></div>';
            }
        }

        // Render standard WooCommerce settings table
        parent::admin_options();

        // Retrieve and render rolling logs
        $logs           = get_option( 'veezdelivery_system_logs', array() );
        $clear_logs_url = wp_nonce_url(
            admin_url( 'admin-post.php?action=veezdelivery_clear_logs' ),
            'veezdelivery_clear_logs_action',
            'veezdelivery_clear_logs_nonce'
        );
        ?>
        <hr style="margin: 40px 0; border: 0; border-top: 1px solid #E2E8F0;" />
        
        <div class="veezdelivery-logs-wrapper" style="font-family: 'Google Sans Flex', 'Google Sans', -apple-system, sans-serif; background: #ffffff; border: 1px solid #E2E8F0; border-radius: 16px; padding: 24px; margin-top: 20px; margin-bottom: 24px; box-shadow: none !important; box-sizing: border-box; width: 100%;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 12px;">
                <div>
                    <h3 style="margin: 0; font-family: 'Google Sans Flex', 'Google Sans', sans-serif; font-style: normal; font-weight: 600; color: rgb(30, 41, 59); font-size: 16px; line-height: 19px;">
                        <?php esc_html_e( 'Logs del Sistema VeezDelivery', 'veezdelivery-shipping-for-woocommerce' ); ?>
                    </h3>
                    <p style="margin: 4px 0 0 0; font-family: 'Google Sans Flex', 'Google Sans', sans-serif; font-style: normal; font-weight: 400; color: rgb(100, 116, 139); font-size: 12px; line-height: 20px;">
                        <?php esc_html_e( 'Historial en tiempo real de llamadas API, sincronizaciones de estado y eventos del webhook.', 'veezdelivery-shipping-for-woocommerce' ); ?>
                    </p>
                </div>
                <a href="<?php echo esc_url( $clear_logs_url ); ?>" class="button" style="border-radius: 8px; border: 1px solid #E2E8F0; color: #64748B; font-weight: 500; font-size: 13px; background: #ffffff; cursor: pointer; transition: all 0.2s; padding: 6px 12px; display: inline-flex; align-items: center; justify-content: center; height: auto; text-decoration: none;">
                    <?php esc_html_e( 'Limpiar Logs', 'veezdelivery-shipping-for-woocommerce' ); ?>
                </a>
            </div>

            <div class="veezdelivery-log-container" style="max-height: 400px; overflow-y: auto; background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 12px; padding: 12px; box-sizing: border-box;">
                <?php if ( empty( $logs ) ) : ?>
                    <p style="text-align: center; color: #94A3B8; font-size: 13px; padding: 40px 0; margin: 0; font-family: 'Google Sans Flex', sans-serif;">
                        <?php esc_html_e( 'No hay logs registrados todavía.', 'veezdelivery-shipping-for-woocommerce' ); ?>
                    </p>
                <?php else : ?>
                    <table style="width: 100%; border-collapse: collapse; font-size: 12px; text-align: left; font-family: 'Google Sans Flex', sans-serif;">
                        <thead>
                            <tr style="border-bottom: 1px solid #E2E8F0; color: #64748B; font-weight: 600;">
                                <th style="padding: 10px; width: 160px; font-family: 'Google Sans Flex', sans-serif;"><?php esc_html_e( 'Fecha/Hora', 'veezdelivery-shipping-for-woocommerce' ); ?></th>
                                <th style="padding: 10px; width: 90px; font-family: 'Google Sans Flex', sans-serif;"><?php esc_html_e( 'Nivel', 'veezdelivery-shipping-for-woocommerce' ); ?></th>
                                <th style="padding: 10px; font-family: 'Google Sans Flex', sans-serif;"><?php esc_html_e( 'Mensaje', 'veezdelivery-shipping-for-woocommerce' ); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php 
                            // Show latest logs first
                            $logs = array_reverse( $logs );
                            foreach ( $logs as $log ) : 
                                $level_color = '#64748B';
                                $level_bg = '#F1F5F9';
                                if ( $log['level'] === 'error' || $log['level'] === 'critical' ) {
                                    $level_color = '#EF4444';
                                    $level_bg = '#FEE2E2';
                                } elseif ( $log['level'] === 'warning' ) {
                                    $level_color = '#F59E0B';
                                    $level_bg = '#FEF3C7';
                                } elseif ( $log['level'] === 'debug' ) {
                                    $level_color = '#3B82F6';
                                    $level_bg = '#DBEAFE';
                                }
                                ?>
                                <tr style="border-bottom: 1px solid #F1F5F9; color: #334155;">
                                    <td style="padding: 10px; white-space: nowrap; color: #64748B; font-family: monospace;">
                                        <?php echo esc_html( $log['timestamp'] ); ?>
                                    </td>
                                    <td style="padding: 10px;">
                                        <span style="display: inline-block; padding: 2px 8px; border-radius: 4px; font-weight: 600; font-size: 10px; text-transform: uppercase; color: <?php echo esc_attr( $level_color ); ?>; background-color: <?php echo esc_attr( $level_bg ); ?>; font-family: 'Google Sans Flex', sans-serif;">
                                            <?php echo esc_html( $log['level'] ); ?>
                                        </span>
                                    </td>
                                    <td style="padding: 10px; font-family: monospace; word-break: break-all; line-height: 1.5;">
                                        <?php echo esc_html( $log['message'] ); ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }
}

class_alias( 'VeezDelivery_Integration', 'WC_Integration_VeezDelivery' );

add_action( 'admin_post_veezdelivery_clear_logs', array( 'VeezDelivery_Integration', 'handle_clear_logs' ) );
add_action( 'admin_post_veezdelivery_sync_warehouses', array( 'VeezDelivery_Integration', 'handle_sync_warehouses' ) );
add_action( 'admin_post_veezdelivery_sync_recipients', array( 'VeezDelivery_Integration', 'handle_sync_recipients' ) );
add_action( 'admin_notices', array( 'VeezDelivery_Integration', 'render_reconfig_admin_notice' ) );
