<?php
/**
 * MojeFaktury.sk Order Meta Box
 * Zobrazuje info o faktúre a tlačidlá v admin objednávke
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MOJEFOWO_Order_Meta {

    private static $instance = null;

    public static function instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );

        // HPOS support
        add_action( 'woocommerce_page_wc-orders', array( $this, 'maybe_add_meta_box_hpos' ) );

        // Invoice column in orders list - HPOS (custom tables)
        add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_invoice_column' ) );
        add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'render_invoice_column' ), 10, 2 );

        // Invoice column in orders list - legacy (post-based)
        add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_invoice_column' ) );
        add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_invoice_column_legacy' ), 10, 2 );
    }

    /**
     * Add meta box to order edit page
     */
    public function add_meta_box() {
        $screen = function_exists( 'wc_get_page_screen_id' )
            ? wc_get_page_screen_id( 'shop-order' )
            : 'shop_order';

        add_meta_box(
            'mojefowo-invoice',
            'MojeFaktury.sk',
            array( $this, 'render_meta_box' ),
            $screen,
            'side',
            'high'
        );
    }

    /**
     * HPOS meta box registration
     */
    public function maybe_add_meta_box_hpos() {
        $this->add_meta_box();
    }

    /**
     * Render meta box
     */
    public function render_meta_box( $post_or_order ) {
        $order = $post_or_order instanceof WP_Post
            ? wc_get_order( $post_or_order->ID )
            : $post_or_order;

        if ( ! $order ) {
            echo '<p>Objednávka nie je dostupná.</p>';
            return;
        }

        $invoice_id     = $order->get_meta( '_mojefowo_invoice_id' );
        $invoice_number = $order->get_meta( '_mojefowo_invoice_number' );

        $proforma_id     = $order->get_meta( '_mojefowo_proforma_id' );
        $proforma_number = $order->get_meta( '_mojefowo_proforma_number' );

        $client = MOJEFOWO_API_Client::instance();

        echo '<div class="mojefowo-meta-box">';

        // Proforma info
        if ( $proforma_number ) {
            echo '<div style="margin-bottom: 8px;">';
            printf( '<strong>Zálohová faktúra:</strong> %s', esc_html( $proforma_number ) );
            if ( $proforma_id ) {
                printf( ' <a href="%s" target="_blank" rel="noopener noreferrer" class="button button-small">Otvoriť</a>',
                    esc_url( $this->get_invoice_dashboard_url( $proforma_id ) )
                );
            }
            echo '</div>';
        }

        // Invoice info
        if ( $invoice_number ) {
            echo '<div style="margin-bottom: 8px;">';
            printf( '<strong>Faktúra:</strong> %s', esc_html( $invoice_number ) );
            if ( $invoice_id ) {
                printf( ' <a href="%s" target="_blank" rel="noopener noreferrer" class="button button-small">Otvoriť</a>',
                    esc_url( $this->get_invoice_dashboard_url( $invoice_id ) )
                );
            }
            echo '</div>';
        }

        // Manual creation buttons
        if ( $client->is_configured() ) {
            if ( empty( $invoice_number ) ) {
                printf(
                    '<button type="button" class="button mojefowo-create-invoice" data-order="%d" data-type="invoice">Vystaviť faktúru</button> ',
                    esc_attr( $order->get_id() )
                );
            }
            // Only show proforma button if neither invoice nor proforma exists
            if ( empty( $proforma_number ) && empty( $invoice_number ) ) {
                printf(
                    '<button type="button" class="button mojefowo-create-invoice" data-order="%d" data-type="proforma">Vystaviť zálohovku</button>',
                    esc_attr( $order->get_id() )
                );
            }
        } else {
            echo '<p style="color: #999; font-size: 12px;">Nastavte API kľúč v <a href="' . esc_url( admin_url( 'admin.php?page=mojefowo-settings' ) ) . '">nastaveniach</a>.</p>';
        }

        if ( ! $invoice_number && ! $proforma_number && $client->is_configured() ) {
            echo '<p style="color: #999; font-size: 12px; margin-top: 8px;">Žiadna faktúra ešte nebola vystavená.</p>';
        }

        echo '</div>';
    }

    /**
     * Add invoice column to orders list
     */
    public function add_invoice_column( $columns ) {
        $new_columns = array();
        foreach ( $columns as $key => $label ) {
            $new_columns[ $key ] = $label;
            // Insert after order_status column
            if ( 'order_status' === $key ) {
                $new_columns['mojefowo_invoice'] = 'Faktúra';
            }
        }
        return $new_columns;
    }

    /**
     * Render invoice column content - HPOS (receives order object)
     */
    public function render_invoice_column( $column_name, $order ) {
        if ( 'mojefowo_invoice' !== $column_name ) {
            return;
        }
        if ( ! is_a( $order, 'WC_Order' ) ) {
            return;
        }
        $this->output_invoice_column( $order );
    }

    /**
     * Render invoice column content - legacy (receives post column name + post ID)
     */
    public function render_invoice_column_legacy( $column_name, $post_id ) {
        if ( 'mojefowo_invoice' !== $column_name ) {
            return;
        }
        $order = wc_get_order( $post_id );
        if ( ! $order ) {
            return;
        }
        $this->output_invoice_column( $order );
    }

    /**
     * Output invoice links for a given order
     */
    private function output_invoice_column( $order ) {
        $parts = array();

        $proforma_id     = $order->get_meta( '_mojefowo_proforma_id' );
        $proforma_number = $order->get_meta( '_mojefowo_proforma_number' );
        if ( $proforma_number && $proforma_id ) {
            $parts[] = sprintf(
                '<a href="%s" target="_blank" rel="noopener noreferrer" title="Otvoriť zálohovku" style="text-decoration: none;">ZF %s</a>',
                esc_url( $this->get_invoice_dashboard_url( $proforma_id ) ),
                esc_html( $proforma_number )
            );
        }

        $invoice_id     = $order->get_meta( '_mojefowo_invoice_id' );
        $invoice_number = $order->get_meta( '_mojefowo_invoice_number' );
        if ( $invoice_number && $invoice_id ) {
            $parts[] = sprintf(
                '<a href="%s" target="_blank" rel="noopener noreferrer" title="Otvoriť faktúru" style="text-decoration: none;">%s</a>',
                esc_url( $this->get_invoice_dashboard_url( $invoice_id ) ),
                esc_html( $invoice_number )
            );
        }

        if ( ! empty( $parts ) ) {
            echo wp_kses(
                implode( '<br>', $parts ),
                array(
                    'a'  => array(
                        'href'   => array(),
                        'target' => array(),
                        'rel'    => array(),
                        'title'  => array(),
                        'style'  => array(),
                    ),
                    'br' => array(),
                )
            );
        } else {
            echo '<span style="color: #999;">&mdash;</span>';
        }
    }

    /**
     * Invoice detail URL in MojeFaktury.sk dashboard
     */
    private function get_invoice_dashboard_url( $invoice_id ) {
        return 'https://mojefaktury.sk/dashboard/invoices/' . rawurlencode( $invoice_id );
    }

    /**
     * Enqueue scripts for order pages
     */
    public function enqueue_scripts( $hook ) {
        $screen = get_current_screen();
        if ( ! $screen ) {
            return;
        }

        $order_screens = array( 'shop_order', 'woocommerce_page_wc-orders' );
        if ( ! in_array( $screen->id, $order_screens, true ) && 'edit-shop_order' !== $screen->id ) {
            return;
        }

        wp_enqueue_script( 'mojefowo-order', MOJEFOWO_PLUGIN_URL . 'assets/js/order.js', array( 'jquery' ), MOJEFOWO_VERSION, true );
        wp_localize_script( 'mojefowo-order', 'mojefowoData', array(
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'mojefowo_nonce' ),
        ) );
    }
}
