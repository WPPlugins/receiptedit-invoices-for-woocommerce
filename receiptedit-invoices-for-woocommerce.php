<?php
/**
 * Plugin Name:          ReceiptEdit Invoices for WooCommerce
 * Plugin URI:           https://receiptedit.com/developers
 * Description:          Correct invoices, EU e-invoices, credit notes and packing slips for your WooCommerce orders, made automatically with your free ReceiptEdit account.
 * Version:              1.0.1
 * Requires at least:    6.4
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               ReceiptEdit
 * Author URI:           https://receiptedit.com
 * License:              GPLv2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          receiptedit-invoices-for-woocommerce
 * Domain Path:          /languages
 * WC requires at least: 8.0
 * WC tested up to:      11.4
 *
 * @package ReceiptEdit_Invoices
 */

defined( 'ABSPATH' ) || exit;

define( 'RECEIPTEDIT_INVOICES_VERSION', '1.0.1' );
define( 'RECEIPTEDIT_INVOICES_FILE', __FILE__ );
define( 'RECEIPTEDIT_INVOICES_DIR', plugin_dir_path( __FILE__ ) );
define( 'RECEIPTEDIT_INVOICES_URL', plugin_dir_url( __FILE__ ) );

require_once RECEIPTEDIT_INVOICES_DIR . 'includes/class-receiptedit-settings.php';
require_once RECEIPTEDIT_INVOICES_DIR . 'includes/class-receiptedit-connection.php';
require_once RECEIPTEDIT_INVOICES_DIR . 'includes/class-receiptedit-api.php';
require_once RECEIPTEDIT_INVOICES_DIR . 'includes/class-receiptedit-storage.php';
require_once RECEIPTEDIT_INVOICES_DIR . 'includes/class-receiptedit-labels.php';
require_once RECEIPTEDIT_INVOICES_DIR . 'includes/class-receiptedit-mapper.php';
require_once RECEIPTEDIT_INVOICES_DIR . 'includes/class-receiptedit-einvoice.php';
require_once RECEIPTEDIT_INVOICES_DIR . 'includes/class-receiptedit-warnings.php';
require_once RECEIPTEDIT_INVOICES_DIR . 'includes/class-receiptedit-documents.php';
require_once RECEIPTEDIT_INVOICES_DIR . 'includes/class-receiptedit-admin.php';
require_once RECEIPTEDIT_INVOICES_DIR . 'includes/class-receiptedit-order-admin.php';
require_once RECEIPTEDIT_INVOICES_DIR . 'includes/class-receiptedit-frontend.php';
require_once RECEIPTEDIT_INVOICES_DIR . 'includes/class-receiptedit-plugin.php';

/**
 * Declares support for WooCommerce High-Performance Order Storage and the block checkout.
 */
function receiptedit_invoices_declare_compatibility() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', RECEIPTEDIT_INVOICES_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', RECEIPTEDIT_INVOICES_FILE, true );
	}
}
add_action( 'before_woocommerce_init', 'receiptedit_invoices_declare_compatibility' );

add_action( 'plugins_loaded', array( 'ReceiptEdit_Plugin', 'init' ) );
register_activation_hook( __FILE__, array( 'ReceiptEdit_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'ReceiptEdit_Plugin', 'deactivate' ) );
