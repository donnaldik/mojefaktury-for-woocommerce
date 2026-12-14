<?php
/**
 * MojeFaktury.sk for WooCommerce - Uninstall
 *
 * Vymazanie vsetkych dat pluginu pri odinstalovani.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

// Remove plugin options
delete_option( 'mojefowo_api_key' );
delete_option( 'mojefowo_attach_pdf' );
delete_option( 'mojefowo_add_ico_fields' );

// Remove transients
delete_transient( 'mojefowo_connection_settings' );

// Remove scheduled events
wp_clear_scheduled_hook( 'mojefowo_cleanup_temp_pdfs' );

// Remove temporary PDF attachments directory
$mojefowo_upload_dir = wp_upload_dir();
$mojefowo_temp_dir   = trailingslashit( $mojefowo_upload_dir['basedir'] ) . 'mojefowo-temp/';

require_once ABSPATH . 'wp-admin/includes/file.php';
global $wp_filesystem;
if ( WP_Filesystem() && $wp_filesystem->is_dir( $mojefowo_temp_dir ) ) {
    $wp_filesystem->delete( $mojefowo_temp_dir, true );
}
