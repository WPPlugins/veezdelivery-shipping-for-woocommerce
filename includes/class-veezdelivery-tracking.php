<?php
/**
 * VeezDelivery Customer Tracking Display & Email Injections
 *
 * @package VeezDelivery_Shipping
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

class VeezDelivery_Tracking {

    /**
     * Constructor.
     */
    public function __construct() {
        // Render in customer order thank you / order details pages
        add_action( 'woocommerce_order_details_after_order_table', array( $this, 'render_tracking_section_on_page' ) );

        // Render in emails sent to customer
        add_action( 'woocommerce_email_after_order_table', array( $this, 'render_tracking_section_in_email' ), 10, 4 );
    }

    /**
     * Render the tracking section in HTML format on thank you page & order detail view.
     *
     * @param WC_Order $order WooCommerce Order.
     */
    public function render_tracking_section_on_page( $order ) {
        if ( ! $order ) {
            return;
        }

        $booking_id   = $order->get_meta( '_veez_booking_id' );
        $status       = $order->get_meta( '_veez_delivery_status' );
        $driver_name  = $order->get_meta( '_veez_driver_name' );
        $driver_phone = $order->get_meta( '_veez_driver_phone' );
        $tracking_url = $order->get_meta( '_veez_tracking_url' ) ?: ( 'https://rastreo.veez.cl/track/' . $booking_id );
        $otp          = $order->get_meta( '_veez_pin' ) ?: $order->get_meta( '_veez_otp' );

        if ( empty( $booking_id ) ) {
            return;
        }


        $status_label = $this->get_status_label( $status );
        ?>
        <div class="veezdelivery-tracking-box" style="margin-top: 25px; padding: 20px; background-color: #f8f6fc; border: 1px solid #7f54b3; border-radius: 8px; font-family: sans-serif; color: #333;">
            <div style="display: flex; align-items: center; margin-bottom: 12px;">
                <span style="font-size: 24px; margin-right: 10px;">🚚</span>
                <h3 style="margin: 0; color: #7f54b3; font-weight: bold; font-size: 18px;"><?php esc_html_e( 'Seguimiento de Despacho Veez', 'veezdelivery-shipping-for-woocommerce' ); ?></h3>
            </div>
            
            <p style="margin: 5px 0; font-size: 14px;">
                <strong><?php esc_html_e( 'Código de Seguimiento:', 'veezdelivery-shipping-for-woocommerce' ); ?></strong> 
                <code style="background-color: #fff; padding: 2px 6px; border: 1px solid #ddd; border-radius: 4px; font-family: monospace; font-size: 14px;"><?php echo esc_html( $booking_id ); ?></code>
            </p>

            <?php if ( ! empty( $otp ) ) : ?>
                <p style="margin: 5px 0; font-size: 14px;">
                    <strong><?php esc_html_e( 'Código PIN de Entrega:', 'veezdelivery-shipping-for-woocommerce' ); ?></strong> 
                    <span style="font-family: monospace; font-weight: bold; font-size: 15px; color: #d9383a; background-color: #ffebeb; padding: 2px 8px; border: 1px solid #ffcccc; border-radius: 4px; display: inline-block;"><?php echo esc_html( $otp ); ?></span>
                </p>
            <?php endif; ?>
            
            <p style="margin: 5px 0; font-size: 14px;">
                <strong><?php esc_html_e( 'Estado de Entrega:', 'veezdelivery-shipping-for-woocommerce' ); ?></strong> 
                <span style="display: inline-block; padding: 2px 8px; background-color: #7f54b3; color: #fff; border-radius: 20px; font-size: 12px; font-weight: bold;"><?php echo esc_html( $status_label ); ?></span>
            </p>

            <?php if ( ! empty( $driver_name ) ) : ?>
                <p style="margin: 5px 0; font-size: 14px;">
                    <strong><?php esc_html_e( 'Repartidor Asignado:', 'veezdelivery-shipping-for-woocommerce' ); ?></strong> 
                    <?php echo esc_html( $driver_name ); ?>
                </p>
            <?php endif; ?>

            <?php if ( ! empty( $tracking_url ) ) : ?>
                <div style="margin-top: 15px;">
                    <a href="<?php echo esc_url( $tracking_url ); ?>" target="_blank" rel="noopener" style="display: inline-block; background-color: #7f54b3; color: #ffffff; text-decoration: none; padding: 10px 20px; border-radius: 5px; font-weight: bold; font-size: 14px; transition: background-color 0.2s;">
                        📍 <?php esc_html_e( 'Ver Mapa de Reparto en Vivo', 'veezdelivery-shipping-for-woocommerce' ); ?>
                    </a>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Inject clean HTML tracking info block into WooCommerce customer emails.
     *
     * @param WC_Order $order         The Order object.
     * @param bool     $sent_to_admin True if sending email to store manager.
     * @param bool     $plain_text    True if plain text.
     * @param string   $email         The WC_Email instance.
     */
    public function render_tracking_section_in_email( $order, $sent_to_admin, $plain_text, $email ) {
        if ( ! $order || $plain_text ) {
            return;
        }

        $booking_id   = $order->get_meta( '_veez_booking_id' );
        $status       = $order->get_meta( '_veez_delivery_status' );
        $driver_name  = $order->get_meta( '_veez_driver_name' );
        $tracking_url = $order->get_meta( '_veez_tracking_url' ) ?: ( 'https://rastreo.veez.cl/track/' . $booking_id );
        $otp          = $order->get_meta( '_veez_pin' ) ?: $order->get_meta( '_veez_otp' );

        if ( empty( $booking_id ) ) {
            return;
        }


        $status_label = $this->get_status_label( $status );
        ?>
        <table cellspacing="0" cellpadding="0" style="width: 100%; border-collapse: collapse; margin-top: 20px; margin-bottom: 20px;">
            <tr>
                <td style="padding: 15px; background-color: #fcfaff; border: 1px solid #7f54b3; border-radius: 6px; font-family: sans-serif; color: #333333;">
                    <h3 style="margin-top: 0; margin-bottom: 10px; color: #7f54b3; font-size: 16px; font-weight: bold;">
                        🚚 <?php esc_html_e( 'Tu Envío VeezDelivery', 'veezdelivery-shipping-for-woocommerce' ); ?>
                    </h3>
                    
                    <p style="margin: 5px 0; font-size: 13px; line-height: 1.4;">
                        <strong><?php esc_html_e( 'Código de Seguimiento:', 'veezdelivery-shipping-for-woocommerce' ); ?></strong> 
                        <span style="font-family: monospace; font-weight: bold; background-color: #fff; padding: 2px 4px; border: 1px solid #ccc; border-radius: 3px;"><?php echo esc_html( $booking_id ); ?></span>
                    </p>

                    <?php if ( ! empty( $otp ) ) : ?>
                        <p style="margin: 5px 0; font-size: 13px; line-height: 1.4;">
                            <strong><?php esc_html_e( 'Código PIN de Entrega:', 'veezdelivery-shipping-for-woocommerce' ); ?></strong> 
                            <span style="font-family: monospace; font-weight: bold; font-size: 14px; color: #d9383a; background-color: #ffebeb; padding: 2px 6px; border: 1px solid #ffcccc; border-radius: 3px; display: inline-block;"><?php echo esc_html( $otp ); ?></span>
                        </p>
                    <?php endif; ?>
                    
                    <p style="margin: 5px 0; font-size: 13px; line-height: 1.4;">
                        <strong><?php esc_html_e( 'Estado:', 'veezdelivery-shipping-for-woocommerce' ); ?></strong> 
                        <span style="background-color: #7f54b3; color: #ffffff; padding: 1px 6px; border-radius: 12px; font-weight: bold; font-size: 11px;"><?php echo esc_html( $status_label ); ?></span>
                    </p>

                    <?php if ( ! empty( $driver_name ) ) : ?>
                        <p style="margin: 5px 0; font-size: 13px; line-height: 1.4;">
                            <strong><?php esc_html_e( 'Repartidor:', 'veezdelivery-shipping-for-woocommerce' ); ?></strong> 
                            <?php echo esc_html( $driver_name ); ?>
                        </p>
                    <?php endif; ?>

                    <?php if ( ! empty( $tracking_url ) ) : ?>
                        <p style="margin-top: 15px; margin-bottom: 0;">
                            <a href="<?php echo esc_url( $tracking_url ); ?>" style="background-color: #7f54b3; color: #ffffff; text-decoration: none; padding: 8px 16px; border-radius: 4px; font-weight: bold; font-size: 13px; display: inline-block;">
                                📍 <?php esc_html_e( 'Seguir Envío en Vivo', 'veezdelivery-shipping-for-woocommerce' ); ?>
                            </a>
                        </p>
                    <?php endif; ?>
                </td>
            </tr>
        </table>
        <?php
    }

    /**
     * Map internal string status to a user-friendly Spanish label.
     *
     * @param string $status Internal delivery status.
     * @return string
     */
    private function get_status_label( $status ) {
        $statuses = array(
            'pending'   => __( 'Recibido / En Cola', 'veezdelivery-shipping-for-woocommerce' ),
            'assigned'  => __( 'Chofer Asignado', 'veezdelivery-shipping-for-woocommerce' ),
            'pickup'    => __( 'Chofer Retirando', 'veezdelivery-shipping-for-woocommerce' ),
            'transit'   => __( 'En Camino / Tránsito', 'veezdelivery-shipping-for-woocommerce' ),
            'delivered' => __( 'Entregado', 'veezdelivery-shipping-for-woocommerce' ),
            'cancelled' => __( 'Cancelado', 'veezdelivery-shipping-for-woocommerce' ),
            'failed'    => __( 'Fallo en Entrega', 'veezdelivery-shipping-for-woocommerce' ),
        );

        $status = strtolower( trim( $status ) );
        return isset( $statuses[ $status ] ) ? $s_label = $statuses[ $status ] : __( 'Buscando Repartidor', 'veezdelivery-shipping-for-woocommerce' );
    }
}
