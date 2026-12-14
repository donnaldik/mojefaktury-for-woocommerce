<?php
/**
 * MojeFaktury.sk Settings Page
 *
 * Branded settings page with API connection, status rules,
 * email/checkout options. Status rules sync to MojeFaktury.sk API.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MOJEFOWO_Settings {

    private static $instance = null;

    public static function instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action( 'admin_menu', array( $this, 'add_menu' ) );
        add_action( 'admin_init', array( $this, 'register_settings' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
        add_action( 'wp_ajax_mojefowo_test_connection', array( $this, 'ajax_test_connection' ) );
        add_action( 'wp_ajax_mojefowo_save_status_rules', array( $this, 'ajax_save_status_rules' ) );
        add_action( 'admin_notices', array( $this, 'vat_mismatch_notice' ) );
    }

    /**
     * Add WooCommerce submenu page
     */
    public function add_menu() {
        add_submenu_page(
            'woocommerce',
            'MojeFaktury.sk',
            'MojeFaktury.sk',
            'manage_woocommerce',
            'mojefowo-settings',
            array( $this, 'render_page' )
        );
    }

    /**
     * Register WP settings (API key + local options)
     */
    public function register_settings() {
        register_setting( 'mojefowo_settings', 'mojefowo_api_key', array(
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_text_field',
            'default'           => '',
        ) );

        register_setting( 'mojefowo_settings', 'mojefowo_attach_pdf', array(
            'type'              => 'string',
            'sanitize_callback' => array( $this, 'sanitize_yes_no' ),
            'default'           => 'yes',
        ) );

        register_setting( 'mojefowo_settings', 'mojefowo_add_ico_fields', array(
            'type'              => 'string',
            'sanitize_callback' => array( $this, 'sanitize_yes_no' ),
            'default'           => 'yes',
        ) );
    }

    /**
     * Sanitize checkbox option - only "yes" or "no" is stored
     */
    public function sanitize_yes_no( $value ) {
        return 'yes' === $value ? 'yes' : 'no';
    }

    /**
     * Admin screens where the VAT mismatch warning is relevant:
     * plugin settings, WooCommerce settings (where taxes are enabled) and orders.
     */
    private function get_vat_notice_screens() {
        return array(
            'woocommerce_page_mojefowo-settings',
            'woocommerce_page_wc-settings',
            'woocommerce_page_wc-orders',
            'edit-shop_order',
            'shop_order',
        );
    }

    /**
     * Warn about VAT mismatch between MojeFaktury.sk and WooCommerce.
     *
     * Limited to plugin/WooCommerce screens and disappears automatically once the settings match.
     */
    public function vat_mismatch_notice() {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen || ! in_array( $screen->id, $this->get_vat_notice_screens(), true ) ) {
            return;
        }

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            return;
        }

        $client = MOJEFOWO_API_Client::instance();
        if ( ! $client->is_configured() ) {
            return;
        }

        // Handle "Overiť zmenu" click - clear cache and re-check
        if ( isset( $_GET['mojefowo_recheck_vat'], $_GET['_mojefowo_recheck_nonce'] )
            && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_mojefowo_recheck_nonce'] ) ), 'mojefowo_recheck_vat' )
        ) {
            $client->refresh();
        }

        $settings = $client->get_connection_settings();
        if ( is_wp_error( $settings ) || empty( $settings ) ) {
            return;
        }

        $is_vat_payer   = ! empty( $settings['isVatPayer'] );
        $wc_tax_enabled = (bool) wc_tax_enabled();

        if ( $is_vat_payer === $wc_tax_enabled ) {
            return;
        }

        $recheck_url = wp_nonce_url(
            add_query_arg( 'mojefowo_recheck_vat', '1' ),
            'mojefowo_recheck_vat',
            '_mojefowo_recheck_nonce'
        );
        ?>
        <div class="notice notice-warning">
            <p><strong>MojeFaktury.sk - nesúlad nastavení DPH</strong></p>
            <p>
                V MojeFaktury.sk je organizácia nastavená ako <strong><?php echo esc_html( $is_vat_payer ? 'platca DPH' : 'neplatca DPH' ); ?></strong>,
                ale vo WooCommerce sú dane (DPH) <strong><?php echo esc_html( $wc_tax_enabled ? 'zapnuté' : 'vypnuté' ); ?></strong>.
                Toto môže spôsobiť nesprávne sumy na faktúrach.
            </p>
            <p>
                Opravte nastavenie v <a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings' ) ); ?>">WooCommerce &rarr; Nastavenia &rarr; Všeobecné &rarr; Povoliť dane</a>
                alebo v <a href="https://mojefaktury.sk/dashboard/settings" target="_blank" rel="noopener noreferrer">MojeFaktury.sk dashboarde</a>.
                <a href="<?php echo esc_url( $recheck_url ); ?>">Overiť zmenu &rarr;</a>
            </p>
        </div>
        <?php
    }

    /**
     * Enqueue admin assets
     */
    public function enqueue_assets( $hook ) {
        if ( 'woocommerce_page_mojefowo-settings' !== $hook ) {
            return;
        }
        wp_enqueue_style( 'mojefowo-admin', MOJEFOWO_PLUGIN_URL . 'assets/css/admin.css', array(), MOJEFOWO_VERSION );
        wp_enqueue_script( 'mojefowo-admin', MOJEFOWO_PLUGIN_URL . 'assets/js/admin.js', array( 'jquery' ), MOJEFOWO_VERSION, true );
        wp_localize_script( 'mojefowo-admin', 'mojefowoData', array(
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'mojefowo_nonce' ),
        ) );
    }

    /**
     * AJAX test connection
     */
    public function ajax_test_connection() {
        check_ajax_referer( 'mojefowo_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Nemáte oprávnenie.' ) );
        }

        $client = MOJEFOWO_API_Client::instance();
        $client->refresh();
        $result = $client->test_connection();

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( array( 'message' => $result->get_error_message() ) );
        }

        if ( ! empty( $result['success'] ) ) {
            wp_send_json_success( array(
                'message'      => 'Pripojenie funguje!',
                'organization' => isset( $result['organization'] ) ? $result['organization'] : '',
                'connection'   => isset( $result['connection'] ) ? $result['connection'] : '',
            ) );
        }

        wp_send_json_error( array( 'message' => isset( $result['error'] ) ? $result['error'] : 'Neznáma chyba' ) );
    }

    /**
     * AJAX save status rules - syncs to MojeFaktury.sk API
     */
    public function ajax_save_status_rules() {
        check_ajax_referer( 'mojefowo_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Nemáte oprávnenie.' ) );
        }

        // status_rules[<order status>] = <document type>; omitted when no rule is set
        $rules = isset( $_POST['status_rules'] ) ? map_deep( wp_unslash( (array) $_POST['status_rules'] ), 'sanitize_key' ) : array();

        // Validate values
        $allowed_types = array( 'invoice', 'proforma' );
        $clean_rules = array();
        foreach ( $rules as $status => $type ) {
            $status = sanitize_key( $status );
            if ( '' !== $status && is_string( $type ) && in_array( $type, $allowed_types, true ) ) {
                $clean_rules[ $status ] = $type;
            }
        }

        $client = MOJEFOWO_API_Client::instance();
        if ( ! $client->is_configured() ) {
            wp_send_json_error( array( 'message' => 'API kľúč nie je nakonfigurovaný.' ) );
        }

        $update_data = array( 'statusRules' => $clean_rules );

        // Include number sequence if provided (only when no billing profile)
        $sequence_id = isset( $_POST['number_sequence_id'] ) ? sanitize_text_field( wp_unslash( $_POST['number_sequence_id'] ) ) : null;
        if ( null !== $sequence_id ) {
            $update_data['numberSequenceId'] = '' !== $sequence_id ? $sequence_id : null;
        }

        // Variable symbol source: invoice number (default) or WooCommerce order number
        $vs_source = isset( $_POST['variable_symbol_source'] ) ? sanitize_key( wp_unslash( $_POST['variable_symbol_source'] ) ) : '';
        if ( in_array( $vs_source, array( 'invoice_number', 'order_number' ), true ) ) {
            $update_data['variableSymbolSource'] = $vs_source;
        }

        $result = $client->update_connection_settings( $update_data );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( array( 'message' => 'Chyba pri synchronizácii: ' . $result->get_error_message() ) );
        }

        wp_send_json_success( array( 'message' => 'Pravidlá boli uložené a synchronizované.' ) );
    }

    /**
     * Render branded settings page
     */
    public function render_page() {
        $client = MOJEFOWO_API_Client::instance();
        $is_connected = false;
        $connection_info = null;

        if ( $client->is_configured() ) {
            // Always fresh on the settings page - a cached value could overwrite a newer one on save
            $settings = $client->get_connection_settings( true );
            if ( ! is_wp_error( $settings ) ) {
                $is_connected = true;
                $connection_info = $settings;
            }
        }

        $status_rules = array();
        $org_name = '';
        $connection_name = '';
        $number_sequences = array();
        $current_sequence_id = '';
        $has_billing_profile = false;
        $current_vs_source = 'invoice_number';
        if ( $is_connected && $connection_info ) {
            $status_rules = isset( $connection_info['connection']['statusRules'] ) ? $connection_info['connection']['statusRules'] : array();
            $org_name = isset( $connection_info['organizationName'] ) ? $connection_info['organizationName'] : '';
            $connection_name = isset( $connection_info['connection']['name'] ) ? $connection_info['connection']['name'] : '';
            $number_sequences = isset( $connection_info['numberSequences'] ) ? $connection_info['numberSequences'] : array();
            $current_sequence_id = isset( $connection_info['connection']['numberSequenceId'] ) ? $connection_info['connection']['numberSequenceId'] : '';
            $has_billing_profile = ! empty( $connection_info['connection']['billingProfileId'] );
            if ( isset( $connection_info['connection']['variableSymbolSource'] ) && 'order_number' === $connection_info['connection']['variableSymbolSource'] ) {
                $current_vs_source = 'order_number';
            }
        }

        $all_statuses = array(
            'processing' => 'Spracováva sa',
            'completed'  => 'Dokončená',
            'on-hold'    => 'Pozastavená',
        );
        $doc_types = array(
            ''         => '- Nevystavovať -',
            'invoice'  => 'Faktúra',
            'proforma' => 'Zálohová faktúra',
        );

        $attach_pdf    = get_option( 'mojefowo_attach_pdf', 'yes' );
        $add_ico       = get_option( 'mojefowo_add_ico_fields', 'yes' );
        $api_key_value = get_option( 'mojefowo_api_key', '' );
        ?>
        <div class="mojefowo-settings-wrap">
            <!-- Header -->
            <div class="mojefowo-header">
                <img src="<?php echo esc_url( MOJEFOWO_PLUGIN_URL . 'assets/img/logo.png' ); ?>" alt="MojeFaktury.sk" class="mojefowo-logo">
                <div class="mojefowo-header-text">
                    <h1>MojeFaktury.sk</h1>
                    <p>Automatická fakturácia pre WooCommerce</p>
                </div>
            </div>

            <?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check of standard WP settings redirect parameter. ?>
            <?php if ( isset( $_GET['settings-updated'] ) && 'true' === sanitize_text_field( wp_unslash( $_GET['settings-updated'] ) ) ) : ?>
                <div class="mojefowo-save-notice success">Nastavenia boli úspešne uložené.</div>
            <?php endif; ?>

            <!-- Connection status card -->
            <div class="mojefowo-card">
                <div class="mojefowo-card-header">
                    <h2>Prepojenie</h2>
                    <?php if ( $is_connected ) : ?>
                        <span class="mojefowo-badge mojefowo-badge-success"><span class="mojefowo-badge-dot"></span> Aktívne</span>
                    <?php else : ?>
                        <span class="mojefowo-badge mojefowo-badge-inactive"><span class="mojefowo-badge-dot"></span> Nepripojené</span>
                    <?php endif; ?>
                </div>
                <div class="mojefowo-card-body">
                    <?php if ( $is_connected ) : ?>
                        <div class="mojefowo-info-grid">
                            <div class="mojefowo-info-item">
                                <div class="mojefowo-info-label">Organizácia</div>
                                <div class="mojefowo-info-value"><?php echo esc_html( $org_name ?: '-' ); ?></div>
                            </div>
                            <div class="mojefowo-info-item">
                                <div class="mojefowo-info-label">Prepojenie</div>
                                <div class="mojefowo-info-value"><?php echo esc_html( $connection_name ?: '-' ); ?></div>
                            </div>
                        </div>
                    <?php else : ?>
                        <p style="margin: 0; color: #6b7280;">Zadajte API kľúč nižšie a otestujte pripojenie.</p>
                    <?php endif; ?>
                </div>
                <a href="https://mojefaktury.sk/dashboard" target="_blank" rel="noopener noreferrer" class="mojefowo-footer-link">
                    Otvoriť MojeFaktury.sk dashboard &rarr;
                </a>
            </div>

            <!-- API Key + Test -->
            <form method="post" action="options.php" id="mojefowo-settings-form">
                <?php settings_fields( 'mojefowo_settings' ); ?>

                <div class="mojefowo-card">
                    <div class="mojefowo-card-header">
                        <h2>API kľúč</h2>
                    </div>
                    <div class="mojefowo-card-body">
                        <div class="mojefowo-field-group">
                            <label class="mojefowo-field-label" for="mojefowo_api_key">API kľúč</label>
                            <input type="password" id="mojefowo_api_key" name="mojefowo_api_key" value="<?php echo esc_attr( $api_key_value ); ?>" autocomplete="off" />
                            <p class="mojefowo-field-help">
                                Kľúč získate v <a href="https://mojefaktury.sk/dashboard/integrations" target="_blank" rel="noopener noreferrer">MojeFaktury.sk &rarr; Nástroje &rarr; E-shop prepojenia</a>.
                            </p>
                        </div>
                        <div class="mojefowo-actions">
                            <button type="button" id="mojefowo-test-connection" class="mojefowo-btn mojefowo-btn-secondary">Otestovať pripojenie</button>
                            <span id="mojefowo-test-result" class="mojefowo-test-result"></span>
                        </div>
                    </div>
                </div>

                <!-- Status Rules -->
                <?php if ( $is_connected ) : ?>
                <div class="mojefowo-card">
                    <div class="mojefowo-card-header">
                        <h2>Automatické vystavovanie dokladov</h2>
                    </div>
                    <div class="mojefowo-card-body">
                        <p style="margin: 0 0 12px; font-size: 13px; color: #6b7280;">
                            Nastavte, aký doklad sa má automaticky vystaviť pri zmene stavu objednávky.
                        </p>
                        <table class="mojefowo-rules-table">
                            <thead>
                                <tr>
                                    <th>Stav objednávky</th>
                                    <th>Vystaviť doklad</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ( $all_statuses as $status_key => $status_label ) : ?>
                                <tr>
                                    <td><?php echo esc_html( $status_label ); ?></td>
                                    <td>
                                        <select data-rule-status="<?php echo esc_attr( $status_key ); ?>">
                                            <?php foreach ( $doc_types as $type_key => $type_label ) : ?>
                                            <option value="<?php echo esc_attr( $type_key ); ?>"
                                                <?php selected( isset( $status_rules[ $status_key ] ) ? $status_rules[ $status_key ] : '', $type_key ); ?>>
                                                <?php echo esc_html( $type_label ); ?>
                                            </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        <?php if ( ! empty( $number_sequences ) && ! $has_billing_profile ) : ?>
                        <div class="mojefowo-field-group" style="margin-top: 16px;">
                            <label class="mojefowo-field-label" for="mojefowo_number_sequence_id">Číselná rada</label>
                            <select id="mojefowo_number_sequence_id" name="mojefowo_number_sequence_id">
                                <option value="">- Predvolená číselná rada -</option>
                                <?php
                                $doc_type_labels = array( 'invoice' => 'Faktúra', 'proforma' => 'Zálohová faktúra' );
                                foreach ( $number_sequences as $seq ) :
                                    $type_label = isset( $doc_type_labels[ $seq['documentType'] ] ) ? $doc_type_labels[ $seq['documentType'] ] : $seq['documentType'];
                                ?>
                                <option value="<?php echo esc_attr( $seq['id'] ); ?>"
                                    <?php selected( $current_sequence_id, $seq['id'] ); ?>>
                                    <?php echo esc_html( $seq['name'] . ' (' . $type_label . ')' ); ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                            <p class="mojefowo-field-help">Číselná rada pre faktúry z tohto e-shopu. Ak nezvolíte, použije sa predvolená.</p>
                        </div>
                        <?php elseif ( $has_billing_profile ) : ?>
                        <p style="margin-top: 12px; font-size: 12px; color: #9ca3af;">Číselná rada a šablóna sa používajú z fakturačného profilu nastaveného v MojeFaktury.sk dashboarde.</p>
                        <?php endif; ?>
                        <div class="mojefowo-field-group" style="margin-top: 16px;">
                            <label class="mojefowo-field-label" for="mojefowo_variable_symbol_source">Variabilný symbol</label>
                            <select id="mojefowo_variable_symbol_source" name="mojefowo_variable_symbol_source">
                                <option value="invoice_number" <?php selected( $current_vs_source, 'invoice_number' ); ?>>Číslo faktúry (predvolené)</option>
                                <option value="order_number" <?php selected( $current_vs_source, 'order_number' ); ?>>Číslo objednávky</option>
                            </select>
                            <p class="mojefowo-field-help">Číslo objednávky použite, ak platby z platobnej brány (napr. Stripe) párujete podľa čísla objednávky. Platí pre nové doklady.</p>
                        </div>
                        <div id="mojefowo-rules-notice" class="mojefowo-save-notice"></div>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Email settings -->
                <div class="mojefowo-card">
                    <div class="mojefowo-card-header">
                        <h2>Email</h2>
                    </div>
                    <div class="mojefowo-card-body">
                        <div class="mojefowo-field-group">
                            <label class="mojefowo-checkbox-label">
                                <input type="checkbox" name="mojefowo_attach_pdf" value="yes" <?php checked( $attach_pdf, 'yes' ); ?> />
                                <span class="mojefowo-checkbox-text">
                                    Priložiť PDF faktúry do emailu
                                    <span class="mojefowo-checkbox-desc">Priloží PDF faktúry ako prílohu do emailov objednávok WooCommerce.</span>
                                </span>
                            </label>
                        </div>
                    </div>
                </div>

                <!-- Checkout settings -->
                <div class="mojefowo-card">
                    <div class="mojefowo-card-header">
                        <h2>Pokladňa</h2>
                    </div>
                    <div class="mojefowo-card-body">
                        <div class="mojefowo-field-group">
                            <label class="mojefowo-checkbox-label">
                                <input type="checkbox" name="mojefowo_add_ico_fields" value="yes" <?php checked( $add_ico, 'yes' ); ?> />
                                <span class="mojefowo-checkbox-text">
                                    Pridať polia IČO / DIČ / IČ DPH
                                    <span class="mojefowo-checkbox-desc">Pridá polia pre firemné údaje do pokladne WooCommerce.</span>
                                </span>
                            </label>
                        </div>
                    </div>
                </div>

                <!-- Submit -->
                <div class="mojefowo-actions" style="margin-top: 4px;">
                    <button type="submit" class="mojefowo-btn mojefowo-btn-primary">Uložiť nastavenia</button>
                </div>
            </form>
        </div>
        <?php
    }
}
