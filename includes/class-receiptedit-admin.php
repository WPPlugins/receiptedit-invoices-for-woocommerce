<?php
/**
 * WooCommerce > ReceiptEdit: account connection, settings, bulk download and the e-invoice checker.
 *
 * @package ReceiptEdit_Invoices
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin page.
 */
class ReceiptEdit_Admin {

	const CAP          = 'manage_woocommerce';
	const GROUP        = 'receiptedit_settings_group';
	const DISMISS_META = 'receiptedit_connect_notice_dismissed';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_init', array( __CLASS__, 'oauth_callback' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_receiptedit_connect', array( __CLASS__, 'connect' ) );
		add_action( 'admin_post_receiptedit_disconnect', array( __CLASS__, 'disconnect' ) );
		add_action( 'admin_post_receiptedit_refresh_account', array( __CLASS__, 'refresh_account' ) );
		add_action( 'admin_post_receiptedit_zip_range', array( __CLASS__, 'zip_range' ) );
		add_action( 'admin_post_receiptedit_check_einvoice', array( __CLASS__, 'check_einvoice' ) );
		add_action( 'admin_post_receiptedit_dismiss_notice', array( __CLASS__, 'dismiss_notice' ) );
		add_filter( 'option_page_capability_' . self::GROUP, array( __CLASS__, 'capability' ) );
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'redirect_hosts' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( RECEIPTEDIT_INVOICES_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
	}

	/**
	 * Capability for saving settings (shop managers too).
	 *
	 * @return string
	 */
	public static function capability() {
		return self::CAP;
	}

	/**
	 * Allows the redirect to the ReceiptEdit consent page.
	 *
	 * @param array $hosts Hosts.
	 * @return array
	 */
	public static function redirect_hosts( $hosts ) {
		$host = wp_parse_url( ReceiptEdit_Connection::base_url(), PHP_URL_HOST );
		if ( $host ) {
			$hosts[] = $host;
		}
		return $hosts;
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'receiptedit-invoices-for-woocommerce' ) . '</a>' );
		return $links;
	}

	/**
	 * Page address.
	 *
	 * @param string $tab  Tab.
	 * @param array  $args Extra query arguments.
	 * @return string
	 */
	public static function url( $tab = '', array $args = array() ) {
		$args = array_merge( array( 'page' => ReceiptEdit_Connection::PAGE_SLUG ), '' !== $tab ? array( 'tab' => $tab ) : array(), $args );
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Menu entry under WooCommerce.
	 */
	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'ReceiptEdit invoices', 'receiptedit-invoices-for-woocommerce' ), __( 'ReceiptEdit', 'receiptedit-invoices-for-woocommerce' ), self::CAP, ReceiptEdit_Connection::PAGE_SLUG, array( __CLASS__, 'page' ) );
	}

	/**
	 * Registers the settings option.
	 */
	public static function register() {
		register_setting(
			self::GROUP,
			ReceiptEdit_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'ReceiptEdit_Settings', 'sanitize' ),
				'default'           => ReceiptEdit_Settings::defaults(),
			)
		);
	}

	/**
	 * Admin CSS (bundled with the plugin).
	 *
	 * @param string $hook Screen hook.
	 */
	public static function assets( $hook ) {
		$screen = get_current_screen();
		$ours   = false !== strpos( (string) $hook, ReceiptEdit_Connection::PAGE_SLUG );
		$orders = $screen && in_array( $screen->id, array( 'shop_order', 'edit-shop_order', 'woocommerce_page_wc-orders' ), true );
		if ( $ours || $orders ) {
			wp_enqueue_style( 'receiptedit-invoices-admin', RECEIPTEDIT_INVOICES_URL . 'assets/css/admin.css', array(), RECEIPTEDIT_INVOICES_VERSION );
		}
	}

	/**
	 * Stores a one-time message for the current user.
	 *
	 * @param string $type    success, error, warning or info.
	 * @param string $message Message.
	 */
	public static function flash( $type, $message ) {
		set_transient(
			'receiptedit_flash_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			120
		);
	}

	/**
	 * Shows the result of the user's last action (once), and a "connect" hint on the Plugins screen
	 * only. The hint is gone for good once the account is connected or the user dismisses it.
	 */
	public static function notices() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$flash = get_transient( 'receiptedit_flash_' . get_current_user_id() );
		if ( is_array( $flash ) && isset( $flash['type'], $flash['message'] ) ) {
			delete_transient( 'receiptedit_flash_' . get_current_user_id() );
			$type = in_array( $flash['type'], array( 'success', 'error', 'warning', 'info' ), true ) ? $flash['type'] : 'info';
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $type ), esc_html( $flash['message'] ) );
		}
		$screen = get_current_screen();
		if ( ! $screen || 'plugins' !== $screen->id || ReceiptEdit_Connection::is_connected() || get_user_meta( get_current_user_id(), self::DISMISS_META, true ) ) {
			return;
		}
		$dismiss = wp_nonce_url( add_query_arg( 'action', 'receiptedit_dismiss_notice', admin_url( 'admin-post.php' ) ), 'receiptedit_dismiss_notice' );
		printf(
			'<div class="notice notice-info"><p>%1$s <a href="%2$s">%3$s</a> | <a href="%4$s">%5$s</a></p></div>',
			esc_html__( 'ReceiptEdit Invoices is installed. Connect your free ReceiptEdit account to start making invoices.', 'receiptedit-invoices-for-woocommerce' ),
			esc_url( self::url() ),
			esc_html__( 'Connect now', 'receiptedit-invoices-for-woocommerce' ),
			esc_url( $dismiss ),
			esc_html__( 'Dismiss', 'receiptedit-invoices-for-woocommerce' )
		);
	}

	/**
	 * Hides the "connect" hint on the Plugins screen for this user, for good.
	 */
	public static function dismiss_notice() {
		self::guard( 'receiptedit_dismiss_notice' );
		update_user_meta( get_current_user_id(), self::DISMISS_META, 1 );
		wp_safe_redirect( admin_url( 'plugins.php' ) );
		exit;
	}

	/**
	 * Stops unless the user may manage the shop and the nonce is valid.
	 *
	 * @param string $action Nonce action.
	 */
	private static function guard( $action = '' ) {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'receiptedit-invoices-for-woocommerce' ), 403 );
		}
		if ( '' !== $action ) {
			check_admin_referer( $action );
		}
	}

	/**
	 * Connect button: registers this site if needed and opens the ReceiptEdit consent page.
	 */
	public static function connect() {
		self::guard( 'receiptedit_connect' );
		$url = ReceiptEdit_Connection::authorize_url();
		if ( is_wp_error( $url ) ) {
			self::flash( 'error', $url->get_error_message() );
			wp_safe_redirect( self::url() );
			exit;
		}
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Back from the consent page (the registered redirect address is this admin page).
	 */
	public static function oauth_callback() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- OAuth callback: the one-time state value (checked against the stored request of this user) is the CSRF protection.
		$page  = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$oauth = isset( $_GET['receiptedit-oauth'] ) ? sanitize_key( wp_unslash( $_GET['receiptedit-oauth'] ) ) : '';
		if ( ReceiptEdit_Connection::PAGE_SLUG !== $page || 'callback' !== $oauth ) {
			return;
		}
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'receiptedit-invoices-for-woocommerce' ), 403 );
		}
		$state  = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code   = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$error  = isset( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : '';
		$iss    = isset( $_GET['iss'] ) ? esc_url_raw( wp_unslash( $_GET['iss'] ) ) : '';
		$result = ReceiptEdit_Connection::finish( $state, $code, $error, $iss );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( is_wp_error( $result ) ) {
			self::flash( 'error', $result->get_error_message() );
		} else {
			self::flash( 'success', __( 'Your ReceiptEdit account is connected. New orders now get invoices automatically.', 'receiptedit-invoices-for-woocommerce' ) );
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Disconnect button.
	 */
	public static function disconnect() {
		self::guard( 'receiptedit_disconnect' );
		ReceiptEdit_Connection::disconnect();
		self::flash( 'success', __( 'Disconnected. No more data is sent to ReceiptEdit until you connect again.', 'receiptedit-invoices-for-woocommerce' ) );
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Refresh button for the account details.
	 */
	public static function refresh_account() {
		self::guard( 'receiptedit_refresh_account' );
		$account = ReceiptEdit_Connection::account( true );
		if ( is_wp_error( $account ) ) {
			self::flash( 'error', $account->get_error_message() );
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * The page.
	 */
	public static function page() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tab switch only.
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'account';
		$tabs = array(
			'account'   => __( 'Account', 'receiptedit-invoices-for-woocommerce' ),
			'settings'  => __( 'Settings', 'receiptedit-invoices-for-woocommerce' ),
			'downloads' => __( 'Download for your accountant', 'receiptedit-invoices-for-woocommerce' ),
			'check'     => __( 'Check an e-invoice', 'receiptedit-invoices-for-woocommerce' ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'account';
		}
		echo '<div class="wrap receiptedit-wrap"><h1>' . esc_html__( 'ReceiptEdit invoices', 'receiptedit-invoices-for-woocommerce' ) . '</h1>';
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			printf( '<a href="%1$s" class="nav-tab%2$s">%3$s</a>', esc_url( self::url( $key ) ), $key === $tab ? ' nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav>';
		call_user_func( array( __CLASS__, 'tab_' . $tab ) );
		echo '</div>';
	}

	/**
	 * A button that posts to admin-post.php with a nonce.
	 *
	 * @param string $action  Action.
	 * @param string $label   Label.
	 * @param string $classes Button classes.
	 */
	private static function action_button( $action, $label, $classes = 'button' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="receiptedit-inline">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( $action );
		echo '<button type="submit" class="' . esc_attr( $classes ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * Account tab.
	 */
	private static function tab_account() {
		echo '<div class="receiptedit-card">';
		if ( ! ReceiptEdit_Connection::is_connected() ) {
			$ended = ReceiptEdit_Connection::ended_reason();
			if ( '' !== $ended ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The connection to your ReceiptEdit account ended:', 'receiptedit-invoices-for-woocommerce' ) . ' ' . esc_html( $ended ) . '</p></div>';
			}
			echo '<h2>' . esc_html__( 'Connect your ReceiptEdit account', 'receiptedit-invoices-for-woocommerce' ) . '</h2>';
			echo '<p>' . esc_html__( 'Invoices are made by your free ReceiptEdit account, with your business name, address, tax IDs and logo. One click, no API key. Nothing is sent to ReceiptEdit until you connect.', 'receiptedit-invoices-for-woocommerce' ) . '</p>';
			echo '<p>' . esc_html__( 'No account yet? You can create one for free on the next screen.', 'receiptedit-invoices-for-woocommerce' ) . '</p>';
			if ( ! ReceiptEdit_Connection::redirect_allowed() ) {
				echo '<div class="notice notice-error inline"><p>' . esc_html__( 'This site does not use https. ReceiptEdit can only send your account back to a secure address, so connecting will not work until the site uses https.', 'receiptedit-invoices-for-woocommerce' ) . '</p></div>';
			}
			self::action_button( 'receiptedit_connect', __( 'Connect your ReceiptEdit account', 'receiptedit-invoices-for-woocommerce' ), 'button button-primary button-hero' );
			echo '<p class="description">' . sprintf(
				/* translators: 1: terms link, 2: privacy link */
				esc_html__( 'By connecting you agree to the ReceiptEdit %1$s and %2$s.', 'receiptedit-invoices-for-woocommerce' ),
				'<a href="https://receiptedit.com/terms-and-conditions" target="_blank" rel="noopener noreferrer">' . esc_html__( 'terms', 'receiptedit-invoices-for-woocommerce' ) . '</a>',
				'<a href="https://receiptedit.com/privacy-policy" target="_blank" rel="noopener noreferrer">' . esc_html__( 'privacy policy', 'receiptedit-invoices-for-woocommerce' ) . '</a>'
			) . '</p></div>';
			return;
		}
		$account = ReceiptEdit_Connection::account();
		echo '<h2>' . esc_html__( 'Connected', 'receiptedit-invoices-for-woocommerce' ) . '</h2>';
		if ( is_wp_error( $account ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $account->get_error_message() ) . '</p></div>';
		} else {
			$email = isset( $account['account']['email'] ) ? $account['account']['email'] : '';
			echo '<p>' . esc_html__( 'Account:', 'receiptedit-invoices-for-woocommerce' ) . ' <strong>' . esc_html( $email ) . '</strong></p>';
			$usage = isset( $account['usage'] ) && is_array( $account['usage'] ) ? $account['usage'] : array();
			if ( ! empty( $usage['this_app_unlimited'] ) ) {
				echo '<p>' . esc_html__( 'Unlimited for your shop: invoices made by this plugin have no monthly limit.', 'receiptedit-invoices-for-woocommerce' ) . '</p>';
			} elseif ( isset( $usage['documents_this_month'], $usage['monthly_limit'] ) ) {
				/* translators: 1: documents made, 2: monthly limit */
				echo '<p>' . esc_html( sprintf( __( 'Documents this month: %1$d of %2$d free.', 'receiptedit-invoices-for-woocommerce' ), (int) $usage['documents_this_month'], (int) $usage['monthly_limit'] ) ) . '</p>';
			}
			$seller = isset( $account['business']['seller'] ) && is_array( $account['business']['seller'] ) ? $account['business']['seller'] : array();
			echo '<h3>' . esc_html__( 'Business details printed on your invoices', 'receiptedit-invoices-for-woocommerce' ) . '</h3>';
			if ( $seller ) {
				$labels = array(
					'name'               => __( 'Name', 'receiptedit-invoices-for-woocommerce' ),
					'address'            => __( 'Address', 'receiptedit-invoices-for-woocommerce' ),
					'street'             => __( 'Street', 'receiptedit-invoices-for-woocommerce' ),
					'postal_code'        => __( 'Postal code', 'receiptedit-invoices-for-woocommerce' ),
					'city'               => __( 'City', 'receiptedit-invoices-for-woocommerce' ),
					'country'            => __( 'Country', 'receiptedit-invoices-for-woocommerce' ),
					'tax_id'             => __( 'Tax ID / VAT ID', 'receiptedit-invoices-for-woocommerce' ),
					'email'              => __( 'Email', 'receiptedit-invoices-for-woocommerce' ),
					'phone'              => __( 'Phone', 'receiptedit-invoices-for-woocommerce' ),
					'contact_name'       => __( 'Contact name', 'receiptedit-invoices-for-woocommerce' ),
					'electronic_address' => __( 'Peppol ID', 'receiptedit-invoices-for-woocommerce' ),
				);
				echo '<table class="widefat striped receiptedit-details"><tbody>';
				foreach ( $labels as $key => $label ) {
					if ( ! empty( $seller[ $key ] ) ) {
						echo '<tr><th>' . esc_html( $label ) . '</th><td>' . nl2br( esc_html( $seller[ $key ] ) ) . '</td></tr>';
					}
				}
				$logo = ! empty( $account['business']['has_logo'] ) ? __( 'Yes', 'receiptedit-invoices-for-woocommerce' ) : __( 'No', 'receiptedit-invoices-for-woocommerce' );
				echo '<tr><th>' . esc_html__( 'Logo', 'receiptedit-invoices-for-woocommerce' ) . '</th><td>' . esc_html( $logo ) . '</td></tr>';
				echo '</tbody></table>';
			} else {
				echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Your ReceiptEdit business profile is empty, so invoices use the store name and address from WooCommerce > Settings > General. Add your business details on receiptedit.com for tax IDs and a logo.', 'receiptedit-invoices-for-woocommerce' ) . '</p></div>';
			}
			echo '<p><a class="button" href="https://receiptedit.com/account/business" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Edit on receiptedit.com', 'receiptedit-invoices-for-woocommerce' ) . '</a> ';
			self::action_button( 'receiptedit_refresh_account', __( 'Refresh', 'receiptedit-invoices-for-woocommerce' ) );
			echo '</p>';
		}
		echo '<hr><p>' . esc_html__( 'Disconnecting ends this site\'s access to your ReceiptEdit account. Invoices already made stay on your orders.', 'receiptedit-invoices-for-woocommerce' ) . '</p>';
		self::action_button( 'receiptedit_disconnect', __( 'Disconnect', 'receiptedit-invoices-for-woocommerce' ), 'button button-secondary' );
		echo '</div>';
	}

	/**
	 * Checkbox list.
	 *
	 * @param string $key     Setting.
	 * @param array  $choices Choices.
	 * @param array  $current Selected.
	 */
	private static function checkboxes( $key, array $choices, array $current ) {
		foreach ( $choices as $value => $label ) {
			printf(
				'<label class="receiptedit-check"><input type="checkbox" name="%1$s[%2$s][]" value="%3$s"%4$s> %5$s</label>',
				esc_attr( ReceiptEdit_Settings::OPTION ),
				esc_attr( $key ),
				esc_attr( $value ),
				checked( in_array( $value, $current, true ), true, false ),
				esc_html( $label )
			);
		}
	}

	/**
	 * Yes/no checkbox.
	 *
	 * @param string $key   Setting.
	 * @param string $label Label.
	 * @param array  $s     Settings.
	 */
	private static function toggle( $key, $label, array $s ) {
		printf(
			'<label><input type="checkbox" name="%1$s[%2$s]" value="yes"%3$s> %4$s</label>',
			esc_attr( ReceiptEdit_Settings::OPTION ),
			esc_attr( $key ),
			checked( $s[ $key ], 'yes', false ),
			esc_html( $label )
		);
	}

	/**
	 * Select field.
	 *
	 * @param string $key     Setting.
	 * @param array  $choices Choices.
	 * @param array  $s       Settings.
	 */
	private static function select( $key, array $choices, array $s ) {
		printf( '<select name="%1$s[%2$s]" id="receiptedit-%2$s">', esc_attr( ReceiptEdit_Settings::OPTION ), esc_attr( $key ) );
		foreach ( $choices as $value => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $value ), selected( $s[ $key ], $value, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	/**
	 * Text field.
	 *
	 * @param string $key   Setting.
	 * @param array  $s     Settings.
	 * @param string $css_class CSS class.
	 */
	private static function text( $key, array $s, $css_class = 'regular-text' ) {
		printf( '<input type="text" class="%3$s" name="%1$s[%2$s]" id="receiptedit-%2$s" value="%4$s">', esc_attr( ReceiptEdit_Settings::OPTION ), esc_attr( $key ), esc_attr( $css_class ), esc_attr( $s[ $key ] ) );
	}

	/**
	 * Settings tab.
	 */
	private static function tab_settings() {
		$s       = ReceiptEdit_Settings::all();
		$layouts = array( '' => __( 'My ReceiptEdit default', 'receiptedit-invoices-for-woocommerce' ) );
		// Not connected: the bundled list, no request. Connected: ReceiptEdit's current list (cached for a day).
		$data = ReceiptEdit_Connection::is_connected() ? ReceiptEdit_Api::layouts() : ReceiptEdit_Api::bundled_layouts();
		foreach ( isset( $data['invoice'] ) ? $data['invoice'] : array() as $layout ) {
			if ( isset( $layout['id'], $layout['name'] ) ) {
				$layouts[ sanitize_key( $layout['id'] ) ] = $layout['name'];
			}
		}
		if ( wc_tax_enabled() && 'yes' !== get_option( 'woocommerce_tax_round_at_subtotal' ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Tip: WooCommerce rounds tax on each line, ReceiptEdit rounds the total per tax rate (the EU e-invoice rule). They can differ by a cent. Turn on "Round tax at subtotal level" in WooCommerce > Settings > Tax so invoices match your orders exactly. Until then, a cent gap is shown as a rounding line so the invoice total always equals the order total.', 'receiptedit-invoices-for-woocommerce' ) . '</p></div>';
		}
		echo '<form method="post" action="options.php" class="receiptedit-card">';
		settings_fields( self::GROUP );
		echo '<h2>' . esc_html__( 'Invoices', 'receiptedit-invoices-for-woocommerce' ) . '</h2><table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row">' . esc_html__( 'Make invoices automatically', 'receiptedit-invoices-for-woocommerce' ) . '</th><td>';
		self::toggle( 'auto_create', __( 'Make the invoice when an order reaches one of these statuses:', 'receiptedit-invoices-for-woocommerce' ), $s );
		echo '<br>';
		self::checkboxes( 'statuses', ReceiptEdit_Settings::status_choices(), (array) $s['statuses'] );
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Attach to emails', 'receiptedit-invoices-for-woocommerce' ) . '</th><td>';
		self::checkboxes( 'attach_emails', ReceiptEdit_Settings::email_choices(), (array) $s['attach_emails'] );
		echo '<p class="description">' . esc_html__( 'If the invoice is not made yet when the email is sent, it is made right then. If ReceiptEdit cannot be reached, the email goes out without it and the invoice is made later.', 'receiptedit-invoices-for-woocommerce' ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="receiptedit-paid_document">' . esc_html__( 'Paid orders', 'receiptedit-invoices-for-woocommerce' ) . '</label></th><td>';
		self::select(
			'paid_document',
			array(
				'invoice' => __( 'Invoice marked as paid', 'receiptedit-invoices-for-woocommerce' ),
				'receipt' => __( 'Receipt instead of an invoice', 'receiptedit-invoices-for-woocommerce' ),
			),
			$s
		);
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="receiptedit-numbering">' . esc_html__( 'Numbering', 'receiptedit-invoices-for-woocommerce' ) . '</label></th><td>';
		self::select(
			'numbering',
			array(
				'order'       => __( 'Prefix plus the order number', 'receiptedit-invoices-for-woocommerce' ),
				'receiptedit' => __( 'My ReceiptEdit counter (no gaps, shared with my other ReceiptEdit apps)', 'receiptedit-invoices-for-woocommerce' ),
			),
			$s
		);
		echo '<p><label>' . esc_html__( 'Invoice prefix', 'receiptedit-invoices-for-woocommerce' ) . ' ';
		self::text( 'invoice_prefix', $s, 'small-text' );
		echo '</label> <label>' . esc_html__( 'Credit note prefix', 'receiptedit-invoices-for-woocommerce' ) . ' ';
		self::text( 'credit_prefix', $s, 'small-text' );
		echo '</label></p></td></tr>';

		echo '<tr><th scope="row"><label for="receiptedit-invoice_date">' . esc_html__( 'Invoice date', 'receiptedit-invoices-for-woocommerce' ) . '</label></th><td>';
		self::select(
			'invoice_date',
			array(
				'created' => __( 'The day the invoice is made', 'receiptedit-invoices-for-woocommerce' ),
				'order'   => __( 'The order date', 'receiptedit-invoices-for-woocommerce' ),
			),
			$s
		);
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="receiptedit-language">' . esc_html__( 'Language', 'receiptedit-invoices-for-woocommerce' ) . '</label></th><td>';
		self::select( 'language', ReceiptEdit_Settings::language_choices(), $s );
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="receiptedit-layout">' . esc_html__( 'Layout', 'receiptedit-invoices-for-woocommerce' ) . '</label></th><td>';
		self::select( 'layout', $layouts, $s );
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="receiptedit-notes">' . esc_html__( 'Note on every invoice', 'receiptedit-invoices-for-woocommerce' ) . '</label></th><td>';
		printf( '<textarea class="large-text" rows="3" name="%1$s[notes]" id="receiptedit-notes">%2$s</textarea>', esc_attr( ReceiptEdit_Settings::OPTION ), esc_textarea( $s['notes'] ) );
		echo '<p class="description">' . esc_html__( 'For example payment terms or a thank you. Leave empty to use the notes from your ReceiptEdit profile.', 'receiptedit-invoices-for-woocommerce' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'EU business sales', 'receiptedit-invoices-for-woocommerce' ) . '</th><td>';
		self::toggle( 'eu_note', __( 'Print the zero-rate VAT note on sales to businesses in other EU countries (intra-Community supply for goods, reverse charge for services).', 'receiptedit-invoices-for-woocommerce' ), $s );
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Refunds and customers', 'receiptedit-invoices-for-woocommerce' ) . '</th><td>';
		self::toggle( 'credit_notes', __( 'Make a credit note for each refund of an invoiced order', 'receiptedit-invoices-for-woocommerce' ), $s );
		echo '<br>';
		self::toggle( 'attach_credit_notes', __( 'Attach the credit note to the refund email', 'receiptedit-invoices-for-woocommerce' ), $s );
		echo '<br>';
		self::toggle( 'my_account', __( 'Customers can download their invoices in My Account > Orders', 'receiptedit-invoices-for-woocommerce' ), $s );
		echo '</td></tr></tbody></table>';

		echo '<h2>' . esc_html__( 'E-invoices for business customers', 'receiptedit-invoices-for-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'For orders with a company name and a VAT number, the invoice can be an EU e-invoice. Every file is checked against the official EN 16931 rules before it is used; if data is missing, the order screen says what to fix and a normal PDF invoice is made meanwhile.', 'receiptedit-invoices-for-woocommerce' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row">' . esc_html__( 'E-invoices', 'receiptedit-invoices-for-woocommerce' ) . '</th><td>';
		self::toggle( 'einvoice', __( 'Make e-invoices for business customers in these countries', 'receiptedit-invoices-for-woocommerce' ), $s );
		echo '</td></tr>';
		$countries = array(
			'einvoice_de'    => __( 'Germany', 'receiptedit-invoices-for-woocommerce' ),
			'einvoice_be'    => __( 'Belgium', 'receiptedit-invoices-for-woocommerce' ),
			'einvoice_fr'    => __( 'France', 'receiptedit-invoices-for-woocommerce' ),
			'einvoice_other' => __( 'Other EU countries', 'receiptedit-invoices-for-woocommerce' ),
		);
		foreach ( $countries as $key => $label ) {
			echo '<tr><th scope="row"><label for="receiptedit-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>';
			self::select( $key, ReceiptEdit_Settings::einvoice_choices(), $s );
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<h3>' . esc_html__( 'Your details for e-invoices', 'receiptedit-invoices-for-woocommerce' ) . '</h3>';
		echo '<p>' . esc_html__( 'Your ReceiptEdit business profile comes first. These fields only fill gaps in it; the address comes from WooCommerce > Settings > General.', 'receiptedit-invoices-for-woocommerce' ) . '</p><table class="form-table" role="presentation"><tbody>';
		$fields = array(
			'seller_vat_id'    => array( __( 'Your VAT ID', 'receiptedit-invoices-for-woocommerce' ), __( 'Like DE123456789.', 'receiptedit-invoices-for-woocommerce' ) ),
			'seller_contact'   => array( __( 'Contact name', 'receiptedit-invoices-for-woocommerce' ), __( 'XRechnung needs a contact person, phone and email.', 'receiptedit-invoices-for-woocommerce' ) ),
			'seller_phone'     => array( __( 'Contact phone', 'receiptedit-invoices-for-woocommerce' ), '' ),
			'seller_peppol_id' => array( __( 'Your Peppol ID', 'receiptedit-invoices-for-woocommerce' ), __( 'Like 0208:0123456789. Optional when your VAT ID is from an EU country.', 'receiptedit-invoices-for-woocommerce' ) ),
			'seller_iban'      => array( __( 'IBAN for payments', 'receiptedit-invoices-for-woocommerce' ), __( 'Optional. Without it the bank transfer account from WooCommerce is used, or the way the customer paid.', 'receiptedit-invoices-for-woocommerce' ) ),
			'seller_bic'       => array( __( 'BIC', 'receiptedit-invoices-for-woocommerce' ), '' ),
		);
		foreach ( $fields as $key => $info ) {
			echo '<tr><th scope="row"><label for="receiptedit-' . esc_attr( $key ) . '">' . esc_html( $info[0] ) . '</label></th><td>';
			self::text( $key, $s );
			if ( '' !== $info[1] ) {
				echo '<p class="description">' . esc_html( $info[1] ) . '</p>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'When the plugin is deleted', 'receiptedit-invoices-for-woocommerce' ) . '</h2><table class="form-table" role="presentation"><tbody><tr><th scope="row">' . esc_html__( 'Files', 'receiptedit-invoices-for-woocommerce' ) . '</th><td>';
		self::toggle( 'delete_files', __( 'Also delete the stored invoice files (settings and the connection are always removed)', 'receiptedit-invoices-for-woocommerce' ), $s );
		echo '</td></tr></tbody></table>';
		submit_button();
		echo '</form>';
	}

	/**
	 * Accountant download tab.
	 */
	private static function tab_downloads() {
		$from = gmdate( 'Y-m-01', strtotime( 'first day of last month' ) );
		$to   = gmdate( 'Y-m-t', strtotime( 'last day of last month' ) );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="receiptedit-card">';
		echo '<input type="hidden" name="action" value="receiptedit_zip_range">';
		wp_nonce_field( 'receiptedit_zip_range' );
		echo '<h2>' . esc_html__( 'Download invoices as a ZIP file', 'receiptedit-invoices-for-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'All invoices, e-invoices and credit notes of orders placed in the chosen dates, with a CSV list of numbers, dates and amounts. Up to 500 orders per file.', 'receiptedit-invoices-for-woocommerce' ) . '</p>';
		echo '<p><label>' . esc_html__( 'From', 'receiptedit-invoices-for-woocommerce' ) . ' <input type="date" name="from" value="' . esc_attr( $from ) . '" required></label> ';
		echo '<label>' . esc_html__( 'To', 'receiptedit-invoices-for-woocommerce' ) . ' <input type="date" name="to" value="' . esc_attr( $to ) . '" required></label></p>';
		if ( ! class_exists( 'ZipArchive' ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'This server has no ZIP support (the PHP zip extension). Ask your host to turn it on.', 'receiptedit-invoices-for-woocommerce' ) . '</p></div>';
		}
		submit_button( __( 'Download ZIP', 'receiptedit-invoices-for-woocommerce' ), 'primary', 'submit', false );
		echo '</form>';
	}

	/**
	 * E-invoice checker tab.
	 */
	private static function tab_check() {
		if ( ! ReceiptEdit_Connection::is_connected() ) {
			echo '<div class="receiptedit-card"><h2>' . esc_html__( 'Check an e-invoice', 'receiptedit-invoices-for-woocommerce' ) . '</h2>';
			echo '<p>' . esc_html__( 'The check is done by ReceiptEdit, so it needs a connected account. Nothing is sent to ReceiptEdit until you connect.', 'receiptedit-invoices-for-woocommerce' ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Connect your ReceiptEdit account', 'receiptedit-invoices-for-woocommerce' ) . '</a></p></div>';
			return;
		}
		$report = get_transient( 'receiptedit_check_' . get_current_user_id() );
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="receiptedit-card">';
		echo '<input type="hidden" name="action" value="receiptedit_check_einvoice">';
		wp_nonce_field( 'receiptedit_check_einvoice' );
		echo '<h2>' . esc_html__( 'Check an e-invoice', 'receiptedit-invoices-for-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'Upload an XRechnung, Peppol, UBL, CII, Factur-X or ZUGFeRD file (XML or PDF, up to 10 MB), for example one a supplier sent you. When you click "Check file", the file is sent to receiptedit.com and checked against EN 16931, XRechnung, Peppol and Factur-X rules. ReceiptEdit does not store it.', 'receiptedit-invoices-for-woocommerce' ) . '</p>';
		echo '<p><input type="file" name="einvoice_file" accept=".xml,.pdf,application/xml,text/xml,application/pdf" required></p>';
		submit_button( __( 'Check file', 'receiptedit-invoices-for-woocommerce' ), 'primary', 'submit', false );
		echo '</form>';
		if ( is_array( $report ) ) {
			delete_transient( 'receiptedit_check_' . get_current_user_id() );
			echo '<div class="receiptedit-card">';
			self::render_report( $report, isset( $report['file'] ) ? $report['file'] : '' );
			echo '</div>';
		}
	}

	/**
	 * Prints a validation report.
	 *
	 * @param array  $report Short report.
	 * @param string $file   File name.
	 */
	public static function render_report( array $report, $file = '' ) {
		$valid = ! empty( $report['valid'] );
		echo '<p class="receiptedit-' . ( $valid ? 'ok' : 'bad' ) . '"><strong>' . ( $valid ? esc_html__( 'Valid', 'receiptedit-invoices-for-woocommerce' ) : esc_html__( 'Not valid', 'receiptedit-invoices-for-woocommerce' ) ) . '</strong>';
		if ( '' !== $file ) {
			echo ' ' . esc_html( $file );
		}
		if ( ! empty( $report['format'] ) ) {
			echo ' (' . esc_html( $report['format'] ) . ')';
		}
		echo '</p>';
		if ( ! empty( $report['checks'] ) ) {
			echo '<p>' . esc_html__( 'Checked:', 'receiptedit-invoices-for-woocommerce' ) . ' ' . esc_html( implode( ', ', $report['checks'] ) ) . '</p>';
		}
		foreach ( array(
			'errors'   => __( 'Errors', 'receiptedit-invoices-for-woocommerce' ),
			'warnings' => __( 'Warnings', 'receiptedit-invoices-for-woocommerce' ),
		) as $key => $label ) {
			if ( ! empty( $report[ $key ] ) ) {
				echo '<p><strong>' . esc_html( $label ) . '</strong></p><ul class="receiptedit-list">';
				foreach ( $report[ $key ] as $issue ) {
					echo '<li>' . esc_html( $issue ) . '</li>';
				}
				echo '</ul>';
			}
		}
		if ( ! empty( $report['rules'] ) ) {
			echo '<p class="description">' . esc_html( $report['rules'] ) . '</p>';
		}
	}

	/**
	 * File types the e-invoice checker accepts.
	 *
	 * @return array Extension => MIME type.
	 */
	private static function check_mimes() {
		return array(
			'xml' => 'text/xml',
			'pdf' => 'application/pdf',
		);
	}

	/**
	 * True when the contents match the file type: a PDF starts with %PDF, an XML document with "<"
	 * (after an optional byte order mark and spaces).
	 *
	 * @param mixed  $bytes File contents.
	 * @param string $ext   pdf or xml.
	 * @return bool
	 */
	private static function contents_match( $bytes, $ext ) {
		if ( ! is_string( $bytes ) || '' === $bytes ) {
			return false;
		}
		if ( 'pdf' === $ext ) {
			return 0 === strpos( $bytes, '%PDF' );
		}
		return 'xml' === $ext && 0 === strpos( ltrim( substr( $bytes, 0, 4096 ), "\xEF\xBB\xBF \t\r\n" ), '<' );
	}

	/**
	 * Reads a file with the WordPress file system.
	 *
	 * @param string $path File path.
	 * @return string|false
	 */
	private static function read_file( $path ) {
		$fs = self::filesystem();
		return ( $fs && is_string( $path ) && '' !== $path ) ? $fs->get_contents( $path ) : false;
	}

	/**
	 * WordPress file system (direct access).
	 *
	 * @return WP_Filesystem_Base|null
	 */
	private static function filesystem() {
		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}
		return $wp_filesystem ? $wp_filesystem : null;
	}

	/**
	 * The uploaded e-invoice from the request, each field sanitized as it is received.
	 *
	 * WordPress does not add slashes to $_FILES, so the temporary path is not unslashed (that
	 * would break Windows paths). It is sanitized and must pass is_uploaded_file(); after that
	 * wp_handle_upload() checks it again and moves the file.
	 *
	 * @return array|null { name, type, tmp_name, error, size } or null when no file was sent.
	 */
	private static function received_upload() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the caller checked the nonce (check_admin_referer) and the capability.
		if ( ! isset( $_FILES['einvoice_file'] ) || ! is_array( $_FILES['einvoice_file'] ) ) {
			return null;
		}
		$upload = array(
			'name'     => isset( $_FILES['einvoice_file']['name'] ) && is_string( $_FILES['einvoice_file']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['einvoice_file']['name'] ) ) : '',
			'type'     => isset( $_FILES['einvoice_file']['type'] ) && is_string( $_FILES['einvoice_file']['type'] ) ? sanitize_mime_type( wp_unslash( $_FILES['einvoice_file']['type'] ) ) : '',
			'tmp_name' => isset( $_FILES['einvoice_file']['tmp_name'] ) && is_string( $_FILES['einvoice_file']['tmp_name'] ) ? sanitize_text_field( $_FILES['einvoice_file']['tmp_name'] ) : '',
			'error'    => isset( $_FILES['einvoice_file']['error'] ) ? absint( $_FILES['einvoice_file']['error'] ) : UPLOAD_ERR_NO_FILE,
			'size'     => isset( $_FILES['einvoice_file']['size'] ) ? absint( $_FILES['einvoice_file']['size'] ) : 0,
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( UPLOAD_ERR_OK !== $upload['error'] || '' === $upload['tmp_name'] || ! is_uploaded_file( $upload['tmp_name'] ) ) {
			return null;
		}
		return $upload;
	}

	/**
	 * Handles the e-invoice upload: checks the file with wp_handle_upload() (XML or PDF only), moves
	 * it into the plugin's private folder, reads it, deletes it and sends it to the validator.
	 */
	public static function check_einvoice() {
		self::guard( 'receiptedit_check_einvoice' );
		$back = self::url( 'check' );
		if ( ! ReceiptEdit_Connection::is_connected() ) {
			self::flash( 'error', __( 'Connect your ReceiptEdit account first. Nothing is sent to ReceiptEdit until you connect.', 'receiptedit-invoices-for-woocommerce' ) );
			wp_safe_redirect( $back );
			exit;
		}
		$upload = self::received_upload();
		if ( ! $upload ) {
			self::flash( 'error', __( 'Choose an XML or PDF file to check.', 'receiptedit-invoices-for-woocommerce' ) );
			wp_safe_redirect( $back );
			exit;
		}
		if ( $upload['size'] > 10 * MB_IN_BYTES || $upload['size'] < 1 ) {
			self::flash( 'error', __( 'The file must be 10 MB or smaller.', 'receiptedit-invoices-for-woocommerce' ) );
			wp_safe_redirect( $back );
			exit;
		}
		$mimes = self::check_mimes();
		$type  = wp_check_filetype( $upload['name'], $mimes );
		if ( empty( $type['ext'] ) || ! self::contents_match( self::read_file( $upload['tmp_name'] ), $type['ext'] ) ) {
			self::flash( 'error', __( 'This is not an XML or PDF file.', 'receiptedit-invoices-for-woocommerce' ) );
			wp_safe_redirect( $back );
			exit;
		}
		$private = ReceiptEdit_Storage::dir();
		if ( is_wp_error( $private ) ) {
			self::flash( 'error', $private->get_error_message() );
			wp_safe_redirect( $back );
			exit;
		}

		// For this one upload: only XML and PDF, stored in the private folder under a random name.
		$only_ours  = function () use ( $mimes ) {
			return $mimes;
		};
		$to_private = function ( $dirs ) use ( $private ) {
			$dirs['path']   = $private;
			$dirs['url']    = '';
			$dirs['subdir'] = '';
			$dirs['error']  = false;
			return $dirs;
		};
		// XML files are reported as text/xml, application/xml or text/plain depending on the server.
		// The content is checked here instead: it must start like an XML document.
		$xml_content = function ( $data, $file, $filename ) use ( $mimes ) {
			$ext = strtolower( (string) pathinfo( (string) $filename, PATHINFO_EXTENSION ) );
			if ( 'xml' === $ext && self::contents_match( self::read_file( $file ), 'xml' ) ) {
				$data['ext']  = 'xml';
				$data['type'] = $mimes['xml'];
			}
			return $data;
		};
		add_filter( 'upload_mimes', $only_ours, 999 );
		add_filter( 'upload_dir', $to_private, 999 );
		add_filter( 'wp_check_filetype_and_ext', $xml_content, 999, 3 );
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$moved = wp_handle_upload(
			$upload,
			array(
				'test_form'                => false,
				'test_size'                => true,
				'test_type'                => true,
				'mimes'                    => $mimes,
				'unique_filename_callback' => function ( $dir, $name, $ext ) {
					return 'check-' . strtolower( wp_generate_password( 20, false, false ) ) . strtolower( $ext );
				},
			)
		);
		remove_filter( 'upload_mimes', $only_ours, 999 );
		remove_filter( 'upload_dir', $to_private, 999 );
		remove_filter( 'wp_check_filetype_and_ext', $xml_content, 999 );

		if ( ! is_array( $moved ) || ! empty( $moved['error'] ) || empty( $moved['file'] ) ) {
			if ( is_array( $moved ) && ! empty( $moved['file'] ) ) {
				wp_delete_file( $moved['file'] );
			}
			self::flash( 'error', is_array( $moved ) && ! empty( $moved['error'] ) ? (string) $moved['error'] : __( 'The file could not be uploaded.', 'receiptedit-invoices-for-woocommerce' ) );
			wp_safe_redirect( $back );
			exit;
		}
		$stored = wp_basename( $moved['file'] );
		$bytes  = ReceiptEdit_Storage::read( $stored );
		ReceiptEdit_Storage::delete( $stored );
		if ( file_exists( $moved['file'] ) ) {
			wp_delete_file( $moved['file'] );
		}

		if ( ! self::contents_match( $bytes, $type['ext'] ) ) {
			self::flash( 'error', __( 'This is not an XML or PDF file.', 'receiptedit-invoices-for-woocommerce' ) );
			wp_safe_redirect( $back );
			exit;
		}
		$report = ReceiptEdit_Api::validate_einvoice( $bytes );
		if ( is_wp_error( $report ) ) {
			self::flash( 'error', $report->get_error_message() );
		} else {
			$short         = ReceiptEdit_Documents::short_report( $report );
			$short['file'] = $upload['name'];
			set_transient( 'receiptedit_check_' . get_current_user_id(), $short, 10 * MINUTE_IN_SECONDS );
		}
		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * ZIP of invoices for a date range.
	 */
	public static function zip_range() {
		self::guard();
		check_admin_referer( 'receiptedit_zip_range' );
		$from = isset( $_POST['from'] ) ? sanitize_text_field( wp_unslash( $_POST['from'] ) ) : '';
		$to   = isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '';
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) || $from > $to ) {
			self::flash( 'error', __( 'Choose a start and an end date.', 'receiptedit-invoices-for-woocommerce' ) );
			wp_safe_redirect( self::url( 'downloads' ) );
			exit;
		}
		$ids = wc_get_orders(
			array(
				'limit'        => 500,
				'type'         => 'shop_order',
				'status'       => 'any',
				'return'       => 'ids',
				'orderby'      => 'date',
				'order'        => 'ASC',
				'date_created' => $from . '...' . $to,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- only orders that have an invoice.
				'meta_query'   => array(
					array(
						'key'     => ReceiptEdit_Documents::META_INVOICE,
						'compare' => 'EXISTS',
					),
				),
			)
		);
		self::send_zip( $ids, 'receiptedit-invoices-' . $from . '-to-' . $to . '.zip', self::url( 'downloads' ) );
	}

	/**
	 * Builds a ZIP with the invoices, e-invoices and credit notes of orders, plus a CSV list, and sends it.
	 *
	 * @param int[]  $ids      Order IDs.
	 * @param string $filename Download name.
	 * @param string $back     Where to go when there is nothing to send.
	 */
	public static function send_zip( array $ids, $filename, $back ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			self::flash( 'error', __( 'This server has no ZIP support (the PHP zip extension).', 'receiptedit-invoices-for-woocommerce' ) );
			wp_safe_redirect( $back );
			exit;
		}
		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 300 );
		}
		$rows  = array( array( 'type', 'number', 'date', 'order', 'customer', 'currency', 'tax', 'total', 'e-invoice', 'file' ) );
		$files = array();
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order ) {
				continue;
			}
			$docs   = array();
			$record = ReceiptEdit_Documents::invoice( $order );
			if ( $record ) {
				$docs[] = array( 'invoice', $record );
			}
			foreach ( ReceiptEdit_Documents::credit_notes( $order ) as $credit ) {
				$docs[] = array( 'credit_note', $credit );
			}
			foreach ( $docs as $doc ) {
				list( $type, $rec ) = $doc;
				foreach ( array( 'pdf', 'xml' ) as $role ) {
					if ( empty( $rec['files'][ $role ] ) ) {
						continue;
					}
					$bytes = ReceiptEdit_Documents::file( $rec, $role );
					$name  = ReceiptEdit_Documents::download_name( $rec, $type, $role );
					if ( is_wp_error( $bytes ) ) {
						$name = 'missing: ' . $name;
					} else {
						$files[ $name ] = $bytes;
					}
					$customer = trim( $order->get_billing_company() ) ? $order->get_billing_company() : trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
					$rows[]   = array( 'credit_note' === $type ? 'credit note' : ( isset( $rec['kind'] ) && 'receipt' === $rec['kind'] ? 'receipt' : 'invoice' ), $rec['number'], isset( $rec['date'] ) ? $rec['date'] : '', $order->get_order_number(), $customer, isset( $rec['currency'] ) ? $rec['currency'] : $order->get_currency(), isset( $rec['tax'] ) ? wc_format_decimal( $rec['tax'], ReceiptEdit_Mapper::digits( isset( $rec['currency'] ) ? $rec['currency'] : $order->get_currency() ) ) : '', isset( $rec['total'] ) ? wc_format_decimal( $rec['total'], ReceiptEdit_Mapper::digits( isset( $rec['currency'] ) ? $rec['currency'] : $order->get_currency() ) ) : '', isset( $rec['einvoice']['status'] ) && 'made' === $rec['einvoice']['status'] ? ReceiptEdit_Einvoice::name( $rec['einvoice']['format'] ) : '', $name );
				}
			}
		}
		if ( ! $files ) {
			self::flash( 'warning', __( 'No invoices were found for these orders.', 'receiptedit-invoices-for-woocommerce' ) );
			wp_safe_redirect( $back );
			exit;
		}
		$csv = '';
		foreach ( $rows as $row ) {
			$cells = array();
			foreach ( $row as $cell ) {
				$cell    = (string) $cell;
				$cell    = preg_match( '/^[=+\-@]/', $cell ) ? "'" . $cell : $cell;
				$cells[] = '"' . str_replace( '"', '""', $cell ) . '"';
			}
			$csv .= implode( ',', $cells ) . "\r\n";
		}
		$dir = ReceiptEdit_Storage::dir();
		if ( is_wp_error( $dir ) ) {
			self::flash( 'error', $dir->get_error_message() );
			wp_safe_redirect( $back );
			exit;
		}
		$path = $dir . '/zip-' . strtolower( wp_generate_password( 20, false, false ) ) . '.zip';
		$zip  = new ZipArchive();
		if ( true !== $zip->open( $path, ZipArchive::CREATE ) ) {
			self::flash( 'error', __( 'Could not make the ZIP file.', 'receiptedit-invoices-for-woocommerce' ) );
			wp_safe_redirect( $back );
			exit;
		}
		$zip->addFromString( 'invoices.csv', $csv );
		foreach ( $files as $name => $bytes ) {
			$zip->addFromString( $name, $bytes );
		}
		$zip->close();
		global $wp_filesystem;
		$bytes = $wp_filesystem ? $wp_filesystem->get_contents( $path ) : false;
		wp_delete_file( $path );
		if ( ! is_string( $bytes ) ) {
			self::flash( 'error', __( 'Could not read the ZIP file.', 'receiptedit-invoices-for-woocommerce' ) );
			wp_safe_redirect( $back );
			exit;
		}
		ReceiptEdit_Storage::send( $bytes, $filename, 'application/zip' );
	}
}
