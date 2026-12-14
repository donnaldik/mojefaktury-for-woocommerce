<?php
/**
 * Plugin Name: MojeFaktury.sk for WooCommerce
 * Plugin URI: https://mojefaktury.sk/funkcie/eshop/woocommerce
 * Description: Automatic invoicing from WooCommerce orders via MojeFaktury.sk. Proforma invoices, custom number sequences, and PDF email attachments.
 * Version: 0.8.0
 * Author: NeoPixel.sk
 * Author URI: https://neopixel.sk
 * Text Domain: mojefaktury-sk-for-woocommerce
 * Domain Path: /languages
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 7.0
 * WC tested up to: 11.2
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Plugin constants
define( 'MOJEFOWO_VERSION', '0.8.0' );
define( 'MOJEFOWO_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'MOJEFOWO_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'MOJEFOWO_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Check if WooCommerce is active.
 *
 * WordPress 6.5+ enforces the "Requires Plugins" header, this is a fallback for older versions.
 */
function mojefowo_check_woocommerce() {
    if ( ! class_exists( 'WooCommerce' ) ) {
        add_action( 'admin_notices', 'mojefowo_woocommerce_missing_notice' );
        return false;
    }
    return true;
}

/**
 * Admin notice shown while WooCommerce is not active. Disappears once WooCommerce is activated.
 */
function mojefowo_woocommerce_missing_notice() {
    if ( ! current_user_can( 'activate_plugins' ) ) {
        return;
    }
    echo '<div class="notice notice-error"><p><strong>MojeFaktury.sk for WooCommerce</strong> vyžaduje aktívny plugin WooCommerce. Nainštalujte a aktivujte WooCommerce v menu Pluginy.</p></div>';
}

/**
 * Initialize the plugin
 */
function mojefowo_init() {
    if ( ! mojefowo_check_woocommerce() ) {
        return;
    }

    // Include core files
    require_once MOJEFOWO_PLUGIN_DIR . 'includes/class-mojefowo-api-client.php';
    require_once MOJEFOWO_PLUGIN_DIR . 'includes/class-mojefowo-settings.php';
    require_once MOJEFOWO_PLUGIN_DIR . 'includes/class-mojefowo-invoice-handler.php';
    require_once MOJEFOWO_PLUGIN_DIR . 'includes/class-mojefowo-checkout-fields.php';
    require_once MOJEFOWO_PLUGIN_DIR . 'includes/class-mojefowo-order-meta.php';

    // Initialize components
    MOJEFOWO_Settings::instance();
    MOJEFOWO_Invoice_Handler::instance();
    MOJEFOWO_Checkout_Fields::instance();
    MOJEFOWO_Order_Meta::instance();
}
add_action( 'plugins_loaded', 'mojefowo_init' );

/**
 * Activation hook
 */
function mojefowo_activate() {
    // Set default options - only local WP settings
    // All invoicing settings (triggers, auto-send, number sequences) are managed
    // in MojeFaktury.sk dashboard and fetched via /api/ecommerce/my-connection
    $defaults = array(
        'mojefowo_api_key'        => '',
        'mojefowo_attach_pdf'     => 'yes',
        'mojefowo_add_ico_fields' => 'yes',
    );

    foreach ( $defaults as $key => $value ) {
        if ( false === get_option( $key ) ) {
            add_option( $key, $value );
        }
    }
}
register_activation_hook( __FILE__, 'mojefowo_activate' );

/**
 * Deactivation hook - stop scheduled cleanup
 */
function mojefowo_deactivate() {
    wp_clear_scheduled_hook( 'mojefowo_cleanup_temp_pdfs' );
}
register_deactivation_hook( __FILE__, 'mojefowo_deactivate' );

/**
 * Add settings link to plugins page
 */
function mojefowo_settings_link( $links ) {
    $settings_link = '<a href="' . esc_url( admin_url( 'admin.php?page=mojefowo-settings' ) ) . '">Nastavenia</a>';
    array_unshift( $links, $settings_link );
    return $links;
}
add_filter( 'plugin_action_links_' . MOJEFOWO_PLUGIN_BASENAME, 'mojefowo_settings_link' );

/**
 * Declare HPOS compatibility
 */
function mojefowo_declare_hpos_compatibility() {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
    }
}
add_action( 'before_woocommerce_init', 'mojefowo_declare_hpos_compatibility' );

/**
 * Initialize and return the WP_Filesystem instance (null if it cannot be initialized)
 *
 * @return WP_Filesystem_Base|null
 */
function mojefowo_filesystem() {
    global $wp_filesystem;
    if ( empty( $wp_filesystem ) ) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        WP_Filesystem();
    }
    return $wp_filesystem;
}

/**
 * Directory for temporary PDF email attachments (inside uploads, never inside the plugin folder)
 */
function mojefowo_get_temp_dir() {
    $upload_dir = wp_upload_dir();
    return trailingslashit( $upload_dir['basedir'] ) . 'mojefowo-temp/';
}

/**
 * Delete temporary PDF attachments older than one hour (scheduled single event)
 *
 * Each PDF lives in its own random subdirectory, see MOJEFOWO_Invoice_Handler::save_pdf_to_temp().
 */
function mojefowo_cleanup_temp_pdfs() {
    $filesystem = mojefowo_filesystem();
    $temp_dir   = mojefowo_get_temp_dir();

    if ( ! $filesystem || ! $filesystem->is_dir( $temp_dir ) ) {
        return;
    }

    $entries = $filesystem->dirlist( $temp_dir );
    if ( ! is_array( $entries ) ) {
        return;
    }

    $remaining = false;
    foreach ( $entries as $name => $entry ) {
        if ( 'd' !== $entry['type'] ) {
            continue;
        }
        if ( (int) $entry['lastmodunix'] < time() - HOUR_IN_SECONDS ) {
            $filesystem->delete( $temp_dir . $name, true );
        } else {
            $remaining = true;
        }
    }

    // PDFs created after this run was scheduled are not old enough yet - check again later
    if ( $remaining && ! wp_next_scheduled( 'mojefowo_cleanup_temp_pdfs' ) ) {
        wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'mojefowo_cleanup_temp_pdfs' );
    }
}
add_action( 'mojefowo_cleanup_temp_pdfs', 'mojefowo_cleanup_temp_pdfs' );
