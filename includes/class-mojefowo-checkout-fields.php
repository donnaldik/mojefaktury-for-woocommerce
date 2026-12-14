<?php
/**
 * MojeFaktury.sk Checkout Fields
 * Pridáva IČO, DIČ, IČ DPH polia do WooCommerce pokladne
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MOJEFOWO_Checkout_Fields {

    /**
     * Checkout field keys - stored as order meta with a leading underscore (e.g. _mojefowo_billing_ico)
     */
    const FIELD_KEYS = array(
        'mojefowo_billing_wants_company_invoice',
        'mojefowo_billing_ico',
        'mojefowo_billing_dic',
        'mojefowo_billing_ic_dph',
    );

    private static $instance = null;

    public static function instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        if ( 'yes' !== get_option( 'mojefowo_add_ico_fields', 'yes' ) ) {
            return;
        }

        // Add fields to checkout
        add_filter( 'woocommerce_checkout_fields', array( $this, 'add_checkout_fields' ) );

        // Save fields (classic checkout)
        add_action( 'woocommerce_checkout_create_order', array( $this, 'save_checkout_fields' ), 10, 2 );

        // Show/hide company fields on checkout
        add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ) );

        // Display in admin
        add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'display_admin_fields' ) );
    }

    /**
     * Add ICO/DIC/IC DPH fields to checkout
     */
    public function add_checkout_fields( $fields ) {
        // Add "Want invoice for company?" toggle
        $fields['billing']['mojefowo_billing_wants_company_invoice'] = array(
            'type'     => 'checkbox',
            'label'    => 'Chcem faktúru na firmu',
            'required' => false,
            'class'    => array( 'form-row-wide' ),
            'priority' => 31,
        );

        $fields['billing']['mojefowo_billing_ico'] = array(
            'type'     => 'text',
            'label'    => 'IČO',
            'required' => false,
            'class'    => array( 'form-row-first', 'mojefowo-company-field' ),
            'priority' => 32,
        );

        $fields['billing']['mojefowo_billing_dic'] = array(
            'type'     => 'text',
            'label'    => 'DIČ',
            'required' => false,
            'class'    => array( 'form-row-last', 'mojefowo-company-field' ),
            'priority' => 33,
        );

        $fields['billing']['mojefowo_billing_ic_dph'] = array(
            'type'     => 'text',
            'label'    => 'IČ DPH',
            'required' => false,
            'class'    => array( 'form-row-wide', 'mojefowo-company-field' ),
            'priority' => 34,
        );

        return $fields;
    }

    /**
     * Save custom checkout fields to order meta.
     *
     * $data comes from WC_Checkout::get_posted_data() - WooCommerce verifies the checkout
     * nonce and sanitizes posted values (wc_clean) before this hook runs. The order is saved
     * by WooCommerce right after this hook.
     *
     * @param WC_Order $order Order being created
     * @param array    $data  Posted checkout data
     */
    public function save_checkout_fields( $order, $data ) {
        foreach ( self::FIELD_KEYS as $key ) {
            if ( isset( $data[ $key ] ) && '' !== $data[ $key ] ) {
                $order->update_meta_data( '_' . $key, sanitize_text_field( $data[ $key ] ) );
            }
        }
    }

    /**
     * Enqueue company fields toggle on the checkout page
     */
    public function enqueue_scripts() {
        if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
            return;
        }
        wp_enqueue_script( 'mojefowo-checkout', MOJEFOWO_PLUGIN_URL . 'assets/js/checkout.js', array( 'jquery' ), MOJEFOWO_VERSION, true );
    }

    /**
     * Display fields in admin order detail
     */
    public function display_admin_fields( $order ) {
        $ico    = $order->get_meta( '_mojefowo_billing_ico' );
        $dic    = $order->get_meta( '_mojefowo_billing_dic' );
        $ic_dph = $order->get_meta( '_mojefowo_billing_ic_dph' );

        if ( $ico || $dic || $ic_dph ) {
            echo '<div class="mojefowo-company-info" style="margin-top: 12px; padding: 8px; background: #f8f9fa; border-radius: 4px;">';
            echo '<strong>Firemné údaje:</strong><br>';
            if ( $ico ) {
                printf( 'IČO: %s<br>', esc_html( $ico ) );
            }
            if ( $dic ) {
                printf( 'DIČ: %s<br>', esc_html( $dic ) );
            }
            if ( $ic_dph ) {
                printf( 'IČ DPH: %s<br>', esc_html( $ic_dph ) );
            }
            echo '</div>';
        }
    }
}
