<?php
/**
 * MojeFaktury.sk API Client
 *
 * Single API key auth - all settings fetched from /api/ecommerce/my-connection.
 * The API key is auto-generated when creating an e-shop connection in MojeFaktury.sk dashboard.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MOJEFOWO_API_Client {

    private static $instance = null;
    private $api_url;
    private $api_key;

    // Cached connection settings from API
    private $connection_settings = null;

    public static function instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->api_url = apply_filters( 'mojefowo_api_url', 'https://mojefaktury.sk' );
        $this->api_key = get_option( 'mojefowo_api_key', '' );
    }

    /**
     * Fetch connection settings from MojeFaktury.sk API.
     * Cached per request + stored as transient for 5 minutes.
     *
     * @param bool $force_refresh Skip cache
     * @return array|WP_Error Connection settings or error
     */
    public function get_connection_settings( $force_refresh = false ) {
        if ( null !== $this->connection_settings && ! $force_refresh ) {
            return $this->connection_settings;
        }

        if ( ! $force_refresh ) {
            $cached = get_transient( 'mojefowo_connection_settings' );
            if ( false !== $cached ) {
                $this->connection_settings = $cached;
                return $cached;
            }
        }

        $response = $this->request( 'GET', '/api/ecommerce/my-connection' );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        if ( empty( $response['success'] ) || empty( $response['data'] ) ) {
            return new WP_Error( 'mojefowo_no_connection', isset( $response['error'] ) ? $response['error'] : 'Nepodarilo sa načítať nastavenia prepojenia.' );
        }

        $this->connection_settings = $response['data'];

        // Cache for 5 minutes
        set_transient( 'mojefowo_connection_settings', $this->connection_settings, 5 * MINUTE_IN_SECONDS );

        return $this->connection_settings;
    }

    /**
     * Get organization ID from connection settings
     */
    public function get_organization_id() {
        $settings = $this->get_connection_settings();
        if ( is_wp_error( $settings ) ) {
            return '';
        }
        return isset( $settings['organizationId'] ) ? $settings['organizationId'] : '';
    }

    /**
     * Test API connection by fetching connection settings
     */
    public function test_connection() {
        $response = $this->get_connection_settings( true );

        if ( is_wp_error( $response ) ) {
            return array(
                'success' => false,
                'error'   => $response->get_error_message(),
            );
        }

        return array(
            'success'      => true,
            'organization' => isset( $response['organizationName'] ) ? $response['organizationName'] : '',
            'connection'   => isset( $response['connection']['name'] ) ? $response['connection']['name'] : '',
        );
    }

    /**
     * Find existing client by email or create a new one
     *
     * @param array $customer_data Customer data from WooCommerce order
     * @return string|WP_Error Client ID or error
     */
    public function find_or_create_client( $customer_data ) {
        $org_id = $this->get_organization_id();
        if ( empty( $org_id ) ) {
            return new WP_Error( 'mojefowo_not_configured', 'Prepojenie nie je nakonfigurované.' );
        }

        // Search existing clients by email (server-side filter)
        if ( ! empty( $customer_data['email'] ) ) {
            $clients_response = $this->request(
                'GET',
                '/api/clients/list?organizationId=' . rawurlencode( $org_id ) . '&email=' . rawurlencode( $customer_data['email'] )
            );

            if ( ! is_wp_error( $clients_response ) && ! empty( $clients_response['data'] ) ) {
                return $clients_response['data'][0]['id'];
            }
        }

        // Client not found, create new one
        $client_payload = array(
            'organizationId' => $org_id,
            'name'           => $customer_data['name'],
            'companyName'    => ! empty( $customer_data['company'] ) ? $customer_data['company'] : null,
            'ico'            => ! empty( $customer_data['ico'] ) ? $customer_data['ico'] : null,
            'dic'            => ! empty( $customer_data['dic'] ) ? $customer_data['dic'] : null,
            'icDph'          => ! empty( $customer_data['icDph'] ) ? $customer_data['icDph'] : null,
            'email'          => ! empty( $customer_data['email'] ) ? $customer_data['email'] : null,
            'phone'          => ! empty( $customer_data['phone'] ) ? $customer_data['phone'] : null,
            'address'        => ! empty( $customer_data['address']['street'] ) ? $customer_data['address']['street'] : null,
            'city'           => ! empty( $customer_data['address']['city'] ) ? $customer_data['address']['city'] : null,
            'postalCode'     => ! empty( $customer_data['address']['postalCode'] ) ? $customer_data['address']['postalCode'] : null,
            'country'        => ! empty( $customer_data['address']['country'] ) ? $customer_data['address']['country'] : 'Slovakia',
        );

        // Remove null values - API uses Zod .optional() which rejects null
        $client_payload = array_filter( $client_payload, function( $v ) { return null !== $v; } );

        $create_response = $this->request( 'POST', '/api/clients/create', $client_payload );

        if ( is_wp_error( $create_response ) ) {
            return $create_response;
        }

        if ( ! empty( $create_response['data']['id'] ) ) {
            return $create_response['data']['id'];
        }

        return new WP_Error( 'mojefowo_client_create_failed', 'Nepodarilo sa vytvoriť klienta.' );
    }

    /**
     * Create invoice via /api/invoices/create
     */
    public function create_invoice( $invoice_data ) {
        return $this->request( 'POST', '/api/invoices/create', $invoice_data );
    }

    /**
     * Mark invoice as paid via /api/invoices/{id}/mark-paid
     */
    public function mark_invoice_paid( $invoice_id, $amount, $payment_date, $payment_method = 'bankový prevod' ) {
        return $this->request( 'POST', '/api/invoices/' . rawurlencode( $invoice_id ) . '/mark-paid', array(
            'amount'        => (string) $amount,
            'paymentDate'   => $payment_date,
            'paymentMethod' => $payment_method,
        ) );
    }

    /**
     * Update invoice status via /api/invoices/{id}/status
     */
    public function update_invoice_status( $invoice_id, $status ) {
        return $this->request( 'PATCH', '/api/invoices/' . rawurlencode( $invoice_id ) . '/status', array(
            'status' => $status,
        ) );
    }

    /**
     * Update connection settings (statusRules, etc.) via PATCH /api/ecommerce/my-connection
     */
    public function update_connection_settings( $data ) {
        $result = $this->request( 'PATCH', '/api/ecommerce/my-connection', $data );
        if ( ! is_wp_error( $result ) ) {
            // Clear cached settings so next fetch gets fresh data
            $this->connection_settings = null;
            delete_transient( 'mojefowo_connection_settings' );
        }
        return $result;
    }

    /**
     * Download invoice PDF as binary data
     */
    public function get_invoice_pdf( $invoice_id ) {
        $url = $this->api_url . '/api/invoices/' . rawurlencode( $invoice_id ) . '/pdf?download=true';

        $args = array(
            'method'  => 'GET',
            'timeout' => 30,
            'headers' => $this->get_auth_headers(),
        );

        $response = wp_remote_request( $url, $args );

        if ( is_wp_error( $response ) ) {
            $this->log( 'PDF Download Error: ' . $response->get_error_message(), 'error' );
            return $response;
        }

        $code         = wp_remote_retrieve_response_code( $response );
        $content_type = wp_remote_retrieve_header( $response, 'content-type' );

        if ( $code >= 400 ) {
            $body = wp_remote_retrieve_body( $response );
            $data = json_decode( $body, true );
            $error_msg = isset( $data['error'] ) ? $data['error'] : 'Chyba pri sťahovaní PDF (HTTP ' . $code . ')';
            return new WP_Error( 'mojefowo_pdf_error', $error_msg );
        }

        if ( false === strpos( $content_type, 'application/pdf' ) ) {
            return new WP_Error( 'mojefowo_pdf_error', 'Odpoveď nie je PDF súbor.' );
        }

        return wp_remote_retrieve_body( $response );
    }

    /**
     * Get auth headers with Bearer token
     */
    private function get_auth_headers() {
        return array(
            'Content-Type'  => 'application/json',
            'Authorization' => 'Bearer ' . $this->api_key,
        );
    }

    /**
     * Make API request with Bearer token auth
     */
    private function request( $method, $endpoint, $body = null ) {
        if ( empty( $this->api_key ) ) {
            return new WP_Error( 'mojefowo_not_configured', 'MojeFaktury.sk API kľúč nie je nastavený.' );
        }

        $url = $this->api_url . $endpoint;

        $args = array(
            'method'  => $method,
            'timeout' => 30,
            'headers' => $this->get_auth_headers(),
        );

        if ( $body && in_array( $method, array( 'POST', 'PUT', 'PATCH' ), true ) ) {
            $args['body'] = wp_json_encode( $body );
        }

        $response = wp_remote_request( $url, $args );

        if ( is_wp_error( $response ) ) {
            $this->log( 'API Error: ' . $response->get_error_message(), 'error' );
            return $response;
        }

        $code = wp_remote_retrieve_response_code( $response );
        $body = wp_remote_retrieve_body( $response );
        $data = json_decode( $body, true );

        if ( $code >= 400 ) {
            $error_msg = isset( $data['error'] ) ? $data['error'] : 'Neznáma chyba (HTTP ' . $code . ')';
            $this->log( 'API Error ' . $code . ': ' . $error_msg, 'error' );
            return new WP_Error( 'mojefowo_api_error', $error_msg, array( 'status' => $code ) );
        }

        return $data;
    }

    private function log( $message, $level = 'info' ) {
        if ( function_exists( 'wc_get_logger' ) ) {
            wc_get_logger()->log( $level, $message, array( 'source' => 'mojefaktury-sk-for-woocommerce' ) );
        }
    }

    /**
     * Check if the API key is configured
     */
    public function is_configured() {
        return ! empty( $this->api_key );
    }

    /**
     * Refresh credentials from options + clear settings cache
     */
    public function refresh() {
        $this->api_key = get_option( 'mojefowo_api_key', '' );
        $this->connection_settings = null;
        delete_transient( 'mojefowo_connection_settings' );
    }
}
