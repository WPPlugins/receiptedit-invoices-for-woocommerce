<?php
/**
 * Wires the plugin into WordPress and WooCommerce.
 *
 * @package ReceiptEdit_Invoices
 */

defined( 'ABSPATH' ) || exit;

/**
 * Plugin bootstrap.
 */
class ReceiptEdit_Plugin {

	/**
	 * Starts the plugin once all plugins are loaded.
	 */
	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'needs_woocommerce' ) );
			return;
		}
		add_action( 'woocommerce_order_status_changed', array( 'ReceiptEdit_Documents', 'on_status' ), 20, 3 );
		add_action( 'woocommerce_order_refunded', array( 'ReceiptEdit_Documents', 'on_refund' ), 20, 2 );
		add_action( ReceiptEdit_Documents::HOOK, array( 'ReceiptEdit_Documents', 'run_job' ), 10, 3 );
		add_filter( 'woocommerce_email_attachments', array( 'ReceiptEdit_Documents', 'attach' ), 10, 4 );
		ReceiptEdit_Frontend::init();
		if ( is_admin() ) {
			ReceiptEdit_Admin::init();
			ReceiptEdit_Order_Admin::init();
		}
	}

	/**
	 * Notice on the Plugins screen while WooCommerce is not active (it goes away once it is).
	 */
	public static function needs_woocommerce() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'plugins' === $screen->id && current_user_can( 'activate_plugins' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'ReceiptEdit Invoices for WooCommerce needs WooCommerce. Please install and activate WooCommerce.', 'receiptedit-invoices-for-woocommerce' ) . '</p></div>';
		}
	}

	/**
	 * Activation: adds default settings.
	 */
	public static function activate() {
		add_option( ReceiptEdit_Settings::OPTION, ReceiptEdit_Settings::defaults() );
	}

	/**
	 * Deactivation: stops queued work (the connection and files stay).
	 */
	public static function deactivate() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( ReceiptEdit_Documents::HOOK );
		}
	}
}
