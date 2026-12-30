<?php
/**
 * Removes the plugin's settings and the ReceiptEdit connection when the plugin is deleted.
 * Invoice files stay unless "Also delete the stored invoice files" was turned on. Invoice
 * references on orders stay with the orders.
 *
 * @package ReceiptEdit_Invoices
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$receiptedit_settings = get_option( 'receiptedit_settings', array() );
$receiptedit_dir      = get_option( 'receiptedit_storage_dir', '' );

// End the connection on receiptedit.com (token revocation, sent only when this site is connected), then forget everything.
if ( ! defined( 'RECEIPTEDIT_INVOICES_VERSION' ) ) {
	define( 'RECEIPTEDIT_INVOICES_VERSION', '1.0.1' );
}
require_once __DIR__ . '/includes/class-receiptedit-connection.php';
require_once __DIR__ . '/includes/class-receiptedit-api.php';
ReceiptEdit_Connection::disconnect();

foreach ( array( 'receiptedit_settings', 'receiptedit_tokens', 'receiptedit_client', 'receiptedit_connection_status', 'receiptedit_refresh_lock', 'receiptedit_storage_dir' ) as $receiptedit_option ) {
	delete_option( $receiptedit_option );
}
delete_transient( 'receiptedit_account' );
delete_transient( 'receiptedit_layouts' );
delete_transient( 'receiptedit_api_down' );
delete_metadata( 'user', 0, 'receiptedit_connect_notice_dismissed', '', true );

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'receiptedit_invoices_make_document' );
}

if ( is_array( $receiptedit_settings ) && isset( $receiptedit_settings['delete_files'] ) && 'yes' === $receiptedit_settings['delete_files'] && is_string( $receiptedit_dir ) && preg_match( '/^receiptedit-[a-z0-9]{16}$/', $receiptedit_dir ) ) {
	$receiptedit_uploads = wp_upload_dir( null, false );
	$receiptedit_path    = trailingslashit( $receiptedit_uploads['basedir'] ) . $receiptedit_dir;
	if ( is_dir( $receiptedit_path ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( WP_Filesystem() ) {
			global $wp_filesystem;
			$wp_filesystem->delete( $receiptedit_path, true );
		}
	}
}
