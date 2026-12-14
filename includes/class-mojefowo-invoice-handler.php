<?php
/**
 * MojeFaktury.sk Invoice Handler
 * Spracovanie objednávok a vystavovanie faktúr
 *
 * All settings (triggers, auto-send, number sequences) are fetched
 * from MojeFaktury.sk dashboard via /api/ecommerce/my-connection.
 *
 * Uses standard API endpoints:
 * - GET /api/clients/list - search for existing client
 * - POST /api/clients/create - create new client
 * - POST /api/invoices/create - create invoice (requires clientId)
 * - GET /api/invoices/{id}/pdf - download PDF binary
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MOJEFOWO_Invoice_Handler {

    private static $instance = null;
    private $vat_rates_cache = null;

    public static function instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Hook on order status change - use woocommerce_order_status_{status} which fires
        // BEFORE the {from}_to_{to} transition hooks where WooCommerce sends emails.
        // This ensures the invoice exists before the email attachment filter runs.
        $statuses = array( 'processing', 'completed', 'on-hold', 'pending', 'cancelled', 'refunded', 'failed' );
        foreach ( $statuses as $status ) {
            add_action( 'woocommerce_order_status_' . $status, array( $this, 'on_order_status_to' ), 5, 2 );
        }

        // Manual invoice creation from order admin
        add_action( 'wp_ajax_mojefowo_create_invoice', array( $this, 'ajax_create_invoice' ) );

        // Attach PDF to WooCommerce emails
        add_filter( 'woocommerce_email_attachments', array( $this, 'attach_pdf_to_email' ), 10, 4 );

        // Add invoice link to order emails
        add_action( 'woocommerce_email_after_order_table', array( $this, 'add_invoice_link_to_email' ), 10, 4 );

        // Add invoice link to My Account order details
        add_action( 'woocommerce_order_details_after_order_table', array( $this, 'add_invoice_link_to_account' ) );
    }

    /**
     * Get connection settings from API (cached via MOJEFOWO_API_Client)
     *
     * @return array|false Connection settings or false if not available
     */
    private function get_settings() {
        $client = MOJEFOWO_API_Client::instance();
        if ( ! $client->is_configured() ) {
            return false;
        }

        $settings = $client->get_connection_settings();
        if ( is_wp_error( $settings ) ) {
            return false;
        }

        return $settings;
    }

    /**
     * Handle order status change - triggered by woocommerce_order_status_{status}
     *
     * This hook fires BEFORE emails are sent, so the invoice/PDF will be available
     * when the email attachment filter runs.
     *
     * @param int      $order_id Order ID
     * @param WC_Order $order    Order object
     */
    public function on_order_status_to( $order_id, $order = null ) {
        if ( ! $order ) {
            $order = wc_get_order( $order_id );
        }
        if ( ! $order ) {
            return;
        }

        $new_status = $order->get_status();

        $settings = $this->get_settings();
        if ( ! $settings ) {
            return;
        }

        $connection = isset( $settings['connection'] ) ? $settings['connection'] : array();

        // Check status rules - maps order status to document type
        // e.g. {"completed": "invoice", "on-hold": "proforma"}
        $status_rules = isset( $connection['statusRules'] ) ? $connection['statusRules'] : array();

        // No rules = auto-creation is disabled
        if ( empty( $status_rules ) || ! isset( $status_rules[ $new_status ] ) ) {
            return;
        }

        $invoice_type = $status_rules[ $new_status ];

        // Validate invoice type (security: only accept known values from API)
        if ( ! in_array( $invoice_type, array( 'invoice', 'proforma' ), true ) ) {
            $this->log( 'Invalid invoice type in statusRules: ' . $invoice_type, 'error' );
            return;
        }

        // Check if invoice/proforma already exists for this order
        $existing_invoice_id = $order->get_meta( '_mojefowo_invoice_id' );
        $existing_proforma_id = $order->get_meta( '_mojefowo_proforma_id' );
        if ( ! empty( $existing_invoice_id ) && 'invoice' === $invoice_type ) {
            return;
        }
        if ( ! empty( $existing_proforma_id ) && 'proforma' === $invoice_type ) {
            return;
        }

        $this->create_invoice_for_order( $order, $invoice_type );
    }

    /**
     * Create invoice for WooCommerce order
     *
     * Flow: find/create client -> create invoice -> store result
     */
    public function create_invoice_for_order( $order, $invoice_type = 'invoice' ) {
        $client = MOJEFOWO_API_Client::instance();

        // Step 1: Find or create client in MojeFaktury.sk
        $customer_data = $this->build_customer_data( $order );
        $client_id = $client->find_or_create_client( $customer_data );

        if ( is_wp_error( $client_id ) ) {
            $order->add_order_note(
                sprintf( 'MojeFaktury.sk: Chyba pri vytváraní klienta - %s', $client_id->get_error_message() )
            );
            $this->log( 'Client creation failed for order #' . $order->get_id() . ': ' . $client_id->get_error_message(), 'error' );
            return false;
        }

        // Step 2: Build invoice data and create invoice
        $invoice_data = $this->build_invoice_data( $order, $invoice_type, $client_id );

        $result = $client->create_invoice( $invoice_data );

        if ( is_wp_error( $result ) ) {
            $order->add_order_note(
                sprintf( 'MojeFaktury.sk: Chyba pri vystavení %s - %s',
                    'proforma' === $invoice_type ? 'zálohovej faktúry' : 'faktúry',
                    $result->get_error_message()
                )
            );
            $this->log( 'Invoice creation failed for order #' . $order->get_id() . ': ' . $result->get_error_message(), 'error' );
            return false;
        }

        if ( ! empty( $result['success'] ) && ! empty( $result['data'] ) ) {
            $invoice_data_result = $result['data'];
            $created_invoice_id = $invoice_data_result['id'];

            if ( 'proforma' === $invoice_type ) {
                $order->update_meta_data( '_mojefowo_proforma_id', $created_invoice_id );
                $order->update_meta_data( '_mojefowo_proforma_number', $invoice_data_result['invoiceNumber'] );
            } else {
                $order->update_meta_data( '_mojefowo_invoice_id', $created_invoice_id );
                $order->update_meta_data( '_mojefowo_invoice_number', $invoice_data_result['invoiceNumber'] );
            }

            $order->save();

            // Update invoice status based on WC order state:
            // 1) If order is completed/paid → mark invoice as paid (adds "UHRADENÉ" stamp to PDF)
            // 2) Then mark as sent (since WC will email it to customer)
            $this->update_invoice_status_for_order( $order, $created_invoice_id, $invoice_type, $client );

            $order->add_order_note(
                sprintf( 'MojeFaktury.sk: %s č. %s bola úspešne vystavená.',
                    'proforma' === $invoice_type ? 'Zálohová faktúra' : 'Faktúra',
                    $invoice_data_result['invoiceNumber']
                )
            );

            $this->log( 'Invoice ' . $invoice_data_result['invoiceNumber'] . ' created for order #' . $order->get_id() );
            return true;
        }

        return false;
    }

    /**
     * Update invoice status after creation based on WC order state.
     *
     * For completed/processing orders (already paid by customer):
     *   invoice → mark as paid (sets status to 'paid' + adds "UHRADENÉ" stamp on PDF)
     *   proforma → mark as sent
     *
     * For other statuses (on-hold, etc.):
     *   mark as sent (WC will email it to the customer)
     */
    private function update_invoice_status_for_order( $order, $invoice_id, $invoice_type, $api_client ) {
        $order_status = $order->get_status();
        $paid_statuses = array( 'completed', 'processing' );

        // Mark regular invoices as paid if WC order is already paid
        if ( 'invoice' === $invoice_type && in_array( $order_status, $paid_statuses, true ) ) {
            $total = $order->get_total();
            $payment_date = $order->get_date_paid()
                ? $order->get_date_paid()->format( 'Y-m-d' )
                : gmdate( 'Y-m-d' );
            $payment_method = $order->get_payment_method_title() ?: 'bankový prevod';

            $paid_result = $api_client->mark_invoice_paid( $invoice_id, $total, $payment_date, $payment_method );
            if ( is_wp_error( $paid_result ) ) {
                $this->log( 'Mark paid failed for invoice ' . $invoice_id . ': ' . $paid_result->get_error_message(), 'error' );
            } else {
                $this->log( 'Invoice ' . $invoice_id . ' marked as paid' );
            }
            // Paid is a higher status than sent - don't downgrade
            return;
        }

        // For unpaid orders or proformas - mark as sent (WC emails the PDF to customer)
        $sent_result = $api_client->update_invoice_status( $invoice_id, 'sent' );
        if ( is_wp_error( $sent_result ) ) {
            $this->log( 'Mark sent failed for invoice ' . $invoice_id . ': ' . $sent_result->get_error_message(), 'error' );
        } else {
            $this->log( 'Invoice ' . $invoice_id . ' marked as sent' );
        }
    }

    /**
     * Build customer data for client lookup/creation
     */
    private function build_customer_data( $order ) {
        return array(
            'email'   => $order->get_billing_email(),
            'name'    => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
            'company' => $order->get_billing_company(),
            'ico'     => $order->get_meta( '_mojefowo_billing_ico' ),
            'dic'     => $order->get_meta( '_mojefowo_billing_dic' ),
            'icDph'   => $order->get_meta( '_mojefowo_billing_ic_dph' ),
            'phone'   => $order->get_billing_phone(),
            'address' => array(
                'street'     => $order->get_billing_address_1() . ( $order->get_billing_address_2() ? ', ' . $order->get_billing_address_2() : '' ),
                'city'       => $order->get_billing_city(),
                'postalCode' => $order->get_billing_postcode(),
                'country'    => $order->get_billing_country(),
            ),
        );
    }

    /**
     * Build invoice data for /api/invoices/create
     *
     * Uses connection settings from API for organizationId, numberSequenceId, auto-send, etc.
     */
    private function build_invoice_data( $order, $invoice_type, $client_id ) {
        $settings = $this->get_settings();
        $connection = ( $settings && isset( $settings['connection'] ) ) ? $settings['connection'] : array();
        $org_id = ( $settings && isset( $settings['organizationId'] ) ) ? $settings['organizationId'] : '';
        $is_vat_payer = ! empty( $settings['isVatPayer'] );

        $vat_rates = $is_vat_payer ? $this->get_vat_rates( $settings ) : array();

        $items = array();
        foreach ( $order->get_items() as $item ) {
            $product   = $item->get_product();
            $quantity  = max( $item->get_quantity(), 1 );
            $unit_price = (float) ( $item->get_total() / $quantity );

            $item_data = array(
                'description'     => $item->get_name(),
                'quantity'        => $quantity,
                'unitPrice'       => $unit_price,
                'discountPercent' => 0,
            );

            if ( $is_vat_payer ) {
                $tax_total  = (float) $item->get_total_tax();
                $tax_rate   = ( $item->get_total() > 0 ) ? round( ( $tax_total / (float) $item->get_total() ) * 100, 0 ) : 0;
                $item_data['vatRateId'] = $this->match_vat_rate_id( $tax_rate, $vat_rates );
            }

            $items[] = $item_data;
        }

        // Add shipping as line item
        if ( (float) $order->get_shipping_total() > 0 ) {
            $shipping_total = (float) $order->get_shipping_total();

            $item_data = array(
                'description'     => $order->get_shipping_method() ?: 'Doprava',
                'quantity'        => 1,
                'unitPrice'       => $shipping_total,
                'discountPercent' => 0,
            );

            if ( $is_vat_payer ) {
                $shipping_tax   = (float) $order->get_shipping_tax();
                $shipping_rate  = ( $shipping_total > 0 ) ? round( ( $shipping_tax / $shipping_total ) * 100, 0 ) : 0;
                $item_data['vatRateId'] = $this->match_vat_rate_id( $shipping_rate, $vat_rates );
            }

            $items[] = $item_data;
        }

        // Add fees
        foreach ( $order->get_fees() as $fee ) {
            $fee_total = (float) $fee->get_total();

            $item_data = array(
                'description'     => $fee->get_name(),
                'quantity'        => 1,
                'unitPrice'       => $fee_total,
                'discountPercent' => 0,
            );

            if ( $is_vat_payer ) {
                $fee_tax   = (float) $fee->get_total_tax();
                $fee_rate  = ( $fee_total > 0 ) ? round( ( $fee_tax / $fee_total ) * 100, 0 ) : 0;
                $item_data['vatRateId'] = $this->match_vat_rate_id( $fee_rate, $vat_rates );
            }

            $items[] = $item_data;
        }

        $data = array(
            'organizationId'  => $org_id,
            'clientId'        => $client_id,
            'invoiceType'     => $invoice_type,
            'issueDate'       => $order->get_date_created() ? $order->get_date_created()->format( 'Y-m-d' ) : gmdate( 'Y-m-d' ),
            'dueDate'         => gmdate( 'Y-m-d', strtotime( '+14 days' ) ),
            'currency'        => $order->get_currency(),
            'language'        => 'sk',
            'createInvoice'   => true,
            'saveAsConcept'   => false,
            'createAndSend'   => false, // WooCommerce doručuje faktúry ako PDF prílohu vo vlastných emailoch
            'items'           => $items,
            'notes'           => sprintf( 'E-shop objednávka č. %s', $order->get_order_number() ),
            // Used as the variable symbol when the connection is set to use order numbers;
            // a non-numeric order number (e.g. "WC-7391") falls back to the numeric order ID
            'ecommerceOrderNumber' => ctype_digit( (string) $order->get_order_number() ) ? (string) $order->get_order_number() : (string) $order->get_id(),
        );

        // Use connection-specific number sequence if configured
        if ( ! empty( $connection['numberSequenceId'] ) ) {
            $data['numberSequenceId'] = $connection['numberSequenceId'];
        }

        // Use connection-specific template if configured
        if ( ! empty( $connection['defaultTemplateId'] ) ) {
            $data['templateId'] = $connection['defaultTemplateId'];
        }

        // Use connection-specific VAT rate as default if no item-level match (only for VAT payers)
        if ( $is_vat_payer && ! empty( $connection['defaultVatRateId'] ) ) {
            foreach ( $data['items'] as &$item ) {
                if ( isset( $item['vatRateId'] ) && null === $item['vatRateId'] ) {
                    $item['vatRateId'] = $connection['defaultVatRateId'];
                }
            }
            unset( $item );
        }

        return $data;
    }

    /**
     * Get organization VAT rates from connection settings or API (cached per request)
     *
     * @param array|null $settings Connection settings (avoids extra API call)
     * @return array VAT rates
     */
    private function get_vat_rates( $settings = null ) {
        if ( null !== $this->vat_rates_cache ) {
            return $this->vat_rates_cache;
        }

        // First try to use VAT rates from connection settings (already cached)
        if ( $settings && ! empty( $settings['vatRates'] ) ) {
            $this->vat_rates_cache = $settings['vatRates'];
            return $this->vat_rates_cache;
        }

        // Fallback: if no settings passed, try to get them
        if ( ! $settings ) {
            $settings = $this->get_settings();
            if ( $settings && ! empty( $settings['vatRates'] ) ) {
                $this->vat_rates_cache = $settings['vatRates'];
                return $this->vat_rates_cache;
            }
        }

        $this->vat_rates_cache = array();
        return array();
    }

    /**
     * Match WooCommerce tax rate percentage to MojeFaktury VAT rate ID
     *
     * @param float $wc_rate_percent WooCommerce calculated tax rate (e.g. 23, 10, 0)
     * @param array $vat_rates Array of VAT rate objects from API
     * @return string|null VAT rate ID or null if no match
     */
    private function match_vat_rate_id( $wc_rate_percent, $vat_rates ) {
        if ( empty( $vat_rates ) ) {
            return null;
        }

        $wc_rate_percent = (float) $wc_rate_percent;

        // Find exact or closest match
        $best_match    = null;
        $best_distance = PHP_FLOAT_MAX;

        foreach ( $vat_rates as $rate ) {
            $rate_percent = (float) ( isset( $rate['ratePercent'] ) ? $rate['ratePercent'] : $rate['rate_percent'] );
            $distance     = abs( $rate_percent - $wc_rate_percent );

            if ( $distance < $best_distance ) {
                $best_distance = $distance;
                $best_match    = $rate['id'];
            }
        }

        // Only match if within 2% tolerance (handles rounding)
        if ( $best_distance <= 2 ) {
            return $best_match;
        }

        return null;
    }

    /**
     * AJAX manual invoice creation
     */
    public function ajax_create_invoice() {
        check_ajax_referer( 'mojefowo_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Nemáte oprávnenie.' ) );
        }

        $order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
        $type     = isset( $_POST['invoice_type'] ) ? sanitize_text_field( wp_unslash( $_POST['invoice_type'] ) ) : 'invoice';

        if ( ! in_array( $type, array( 'invoice', 'proforma' ), true ) ) {
            wp_send_json_error( array( 'message' => 'Neplatný typ dokladu.' ) );
        }

        if ( ! $order_id ) {
            wp_send_json_error( array( 'message' => 'Neplatné ID objednávky.' ) );
        }

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            wp_send_json_error( array( 'message' => 'Objednávka nebola nájdená.' ) );
        }

        $result = $this->create_invoice_for_order( $order, $type );

        if ( $result ) {
            $invoice_number = 'proforma' === $type
                ? $order->get_meta( '_mojefowo_proforma_number' )
                : $order->get_meta( '_mojefowo_invoice_number' );
            wp_send_json_success( array(
                'message' => sprintf( '%s č. %s bola vystavená.',
                    'proforma' === $type ? 'Zálohová faktúra' : 'Faktúra',
                    $invoice_number
                ),
            ) );
        } else {
            wp_send_json_error( array( 'message' => 'Nepodarilo sa vystaviť faktúru.' ) );
        }
    }

    /**
     * Attach PDF to WooCommerce order emails
     *
     * Downloads the PDF binary directly from the API endpoint.
     */
    public function attach_pdf_to_email( $attachments, $email_id, $order, $email = null ) {
        // Local WP plugin setting - PDF attachment is managed here, not in dashboard
        if ( 'yes' !== get_option( 'mojefowo_attach_pdf', 'yes' ) ) {
            return $attachments;
        }

        if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
            return $attachments;
        }

        // Only attach to specific emails
        $allowed_emails = array(
            'customer_completed_order',
            'customer_processing_order',
            'customer_invoice',
            'customer_on_hold_order',
        );

        if ( ! in_array( $email_id, $allowed_emails, true ) ) {
            return $attachments;
        }

        // Get invoice ID (prefer invoice over proforma)
        $invoice_id     = $order->get_meta( '_mojefowo_invoice_id' );
        $invoice_number = $order->get_meta( '_mojefowo_invoice_number' );
        $doc_label      = 'faktúry';
        $doc_prefix     = 'faktura';
        if ( ! $invoice_id ) {
            $invoice_id     = $order->get_meta( '_mojefowo_proforma_id' );
            $invoice_number = $order->get_meta( '_mojefowo_proforma_number' );
            $doc_label      = 'zálohovej faktúry';
            $doc_prefix     = 'zalohova-faktura';
        }

        if ( ! $invoice_id ) {
            $this->log( 'Email attachment: No invoice/proforma found for order #' . $order->get_id() . ' (email: ' . $email_id . ')' );
            return $attachments;
        }

        $this->log( 'Email attachment: Downloading PDF for ' . $doc_label . ' ' . $invoice_id . ' (order #' . $order->get_id() . ')' );

        // Download PDF binary from API
        $api_client = MOJEFOWO_API_Client::instance();
        $pdf_data   = $api_client->get_invoice_pdf( $invoice_id );

        if ( is_wp_error( $pdf_data ) ) {
            $this->log( 'Email attachment: PDF download failed - ' . $pdf_data->get_error_message(), 'error' );
            $order->add_order_note(
                sprintf( 'MojeFaktury.sk: Nepodarilo sa priložiť PDF %s do emailu - %s', $doc_label, $pdf_data->get_error_message() )
            );
            return $attachments;
        }

        if ( empty( $pdf_data ) ) {
            $this->log( 'Email attachment: PDF data is empty for invoice ' . $invoice_id, 'error' );
            return $attachments;
        }

        // Save to temp file with proper name (e.g. faktura-20260001.pdf, zalohova-faktura-ZF20260001.pdf)
        $temp_file = $this->save_pdf_to_temp( $pdf_data, $doc_prefix, $invoice_number ?: $invoice_id );
        if ( $temp_file ) {
            $attachments[] = $temp_file;
            $this->log( 'Email attachment: PDF attached successfully (' . strlen( $pdf_data ) . ' bytes)' );
        }

        return $attachments;
    }

    /**
     * Save raw PDF data to temp directory
     *
     * @param string $pdf_data    Raw PDF binary
     * @param string $prefix      File prefix (faktura, zalohova-faktura)
     * @param string $identifier  Invoice number or ID for filename
     */
    private function save_pdf_to_temp( $pdf_data, $prefix, $identifier ) {
        $filesystem = mojefowo_filesystem();
        if ( ! $filesystem ) {
            $this->log( 'Email attachment: WP_Filesystem could not be initialized', 'error' );
            return false;
        }

        $temp_dir = mojefowo_get_temp_dir();
        if ( ! wp_mkdir_p( $temp_dir ) ) {
            $this->log( 'Email attachment: Cannot create temp directory ' . $temp_dir, 'error' );
            return false;
        }

        // Protect temp directory from direct access (Apache) and directory listing
        if ( ! $filesystem->exists( $temp_dir . '.htaccess' ) ) {
            $filesystem->put_contents(
                $temp_dir . '.htaccess',
                "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n",
                FS_CHMOD_FILE
            );
        }
        if ( ! $filesystem->exists( $temp_dir . 'index.php' ) ) {
            $filesystem->put_contents( $temp_dir . 'index.php', "<?php\n// Silence is golden.\n", FS_CHMOD_FILE );
        }

        // Unguessable subdirectory per file - the attachment keeps a readable name
        // (faktura-20260001.pdf), but its URL cannot be guessed on servers ignoring .htaccess (nginx)
        $file_dir = $temp_dir . wp_generate_password( 24, false ) . '/';
        if ( ! wp_mkdir_p( $file_dir ) ) {
            $this->log( 'Email attachment: Cannot create temp directory ' . $file_dir, 'error' );
            return false;
        }

        $file_path = $file_dir . sanitize_file_name( $prefix . '-' . $identifier ) . '.pdf';

        if ( ! $filesystem->put_contents( $file_path, $pdf_data, FS_CHMOD_FILE ) ) {
            $this->log( 'Email attachment: Cannot write PDF to ' . $file_path, 'error' );
            return false;
        }

        // Schedule cleanup, see mojefowo_cleanup_temp_pdfs()
        if ( ! wp_next_scheduled( 'mojefowo_cleanup_temp_pdfs' ) ) {
            wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'mojefowo_cleanup_temp_pdfs' );
        }

        return $file_path;
    }

    /**
     * Add invoice download link to order emails
     */
    public function add_invoice_link_to_email( $order, $sent_to_admin, $plain_text, $email ) {
        if ( $sent_to_admin || $plain_text ) {
            return;
        }

        $invoice_number = $order->get_meta( '_mojefowo_invoice_number' );
        $invoice_id     = $order->get_meta( '_mojefowo_invoice_id' );

        if ( ! $invoice_number ) {
            $invoice_number = $order->get_meta( '_mojefowo_proforma_number' );
            $invoice_id     = $order->get_meta( '_mojefowo_proforma_id' );
        }

        if ( $invoice_number && $invoice_id ) {
            printf(
                '<p style="margin-top: 16px;"><strong>Faktúra č. %s</strong></p>',
                esc_html( $invoice_number )
            );
        }
    }

    /**
     * Add invoice link to My Account order details
     */
    public function add_invoice_link_to_account( $order ) {
        $invoice_number = $order->get_meta( '_mojefowo_invoice_number' );
        $invoice_id     = $order->get_meta( '_mojefowo_invoice_id' );

        if ( ! $invoice_number ) {
            $invoice_number = $order->get_meta( '_mojefowo_proforma_number' );
            $invoice_id     = $order->get_meta( '_mojefowo_proforma_id' );
        }

        if ( $invoice_number ) {
            printf(
                '<p class="mojefowo-invoice-link"><strong>Faktúra č. %s</strong></p>',
                esc_html( $invoice_number )
            );
        }
    }

    /**
     * Log activity
     */
    private function log( $message, $level = 'info' ) {
        if ( function_exists( 'wc_get_logger' ) ) {
            wc_get_logger()->log( $level, $message, array( 'source' => 'mojefaktury-sk-for-woocommerce' ) );
        }
    }
}
