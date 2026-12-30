<?php
/**
 * Plugin settings: defaults, reading and cleaning.
 *
 * @package ReceiptEdit_Invoices
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings stored in the receiptedit_settings option.
 */
class ReceiptEdit_Settings {

	const OPTION = 'receiptedit_settings';

	/**
	 * Languages the ReceiptEdit API prints documents in.
	 *
	 * @var string[]
	 */
	const LANGUAGES = array( 'en', 'es', 'fr', 'de', 'pt', 'it', 'nl', 'hi', 'ar', 'zh', 'ja' );

	/**
	 * E-invoice formats the API makes.
	 *
	 * @var string[]
	 */
	const EINVOICE_FORMATS = array( 'off', 'facturx', 'zugferd', 'xrechnung', 'xrechnung_cii', 'peppol' );

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'auto_create'         => 'yes',
			'statuses'            => array( 'processing', 'completed' ),
			'paid_document'       => 'invoice',
			'numbering'           => 'order',
			'invoice_prefix'      => 'INV-',
			'credit_prefix'       => 'CN-',
			'invoice_date'        => 'created',
			'language'            => 'auto',
			'layout'              => '',
			'attach_emails'       => array( 'customer_completed_order' ),
			'credit_notes'        => 'yes',
			'attach_credit_notes' => 'yes',
			'my_account'          => 'yes',
			'notes'               => '',
			'eu_note'             => 'yes',
			'einvoice'            => 'yes',
			'einvoice_de'         => 'zugferd',
			'einvoice_be'         => 'peppol',
			'einvoice_fr'         => 'facturx',
			'einvoice_other'      => 'off',
			'seller_vat_id'       => '',
			'seller_contact'      => '',
			'seller_phone'        => '',
			'seller_peppol_id'    => '',
			'seller_iban'         => '',
			'seller_bic'          => '',
			'delete_files'        => 'no',
		);
	}

	/**
	 * All settings, with defaults for missing ones.
	 *
	 * @return array
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting name.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * True when a yes/no setting is on.
	 *
	 * @param string $key Setting name.
	 * @return bool
	 */
	public static function on( $key ) {
		return 'yes' === self::get( $key );
	}

	/**
	 * Order statuses an admin can pick (without the wc- prefix).
	 *
	 * @return array
	 */
	public static function status_choices() {
		$choices = array();
		foreach ( wc_get_order_statuses() as $key => $label ) {
			$choices[ preg_replace( '/^wc-/', '', $key ) ] = $label;
		}
		unset( $choices['pending'], $choices['failed'], $choices['cancelled'], $choices['refunded'], $choices['checkout-draft'] );
		return $choices;
	}

	/**
	 * Customer and admin emails invoices can be attached to.
	 *
	 * @return array
	 */
	public static function email_choices() {
		return array(
			'new_order'                 => __( 'New order (to the shop)', 'receiptedit-invoices-for-woocommerce' ),
			'customer_on_hold_order'    => __( 'Order on hold', 'receiptedit-invoices-for-woocommerce' ),
			'customer_processing_order' => __( 'Processing order', 'receiptedit-invoices-for-woocommerce' ),
			'customer_completed_order'  => __( 'Completed order', 'receiptedit-invoices-for-woocommerce' ),
			'customer_invoice'          => __( 'Order details (sent by hand from the order screen)', 'receiptedit-invoices-for-woocommerce' ),
		);
	}

	/**
	 * Language names for the language setting.
	 *
	 * @return array
	 */
	public static function language_choices() {
		return array(
			'auto' => __( 'Automatic: the customer\'s language, else the site language', 'receiptedit-invoices-for-woocommerce' ),
			'site' => __( 'Site language', 'receiptedit-invoices-for-woocommerce' ),
			'en'   => __( 'English', 'receiptedit-invoices-for-woocommerce' ),
			'es'   => __( 'Spanish', 'receiptedit-invoices-for-woocommerce' ),
			'fr'   => __( 'French', 'receiptedit-invoices-for-woocommerce' ),
			'de'   => __( 'German', 'receiptedit-invoices-for-woocommerce' ),
			'pt'   => __( 'Portuguese', 'receiptedit-invoices-for-woocommerce' ),
			'it'   => __( 'Italian', 'receiptedit-invoices-for-woocommerce' ),
			'nl'   => __( 'Dutch', 'receiptedit-invoices-for-woocommerce' ),
			'hi'   => __( 'Hindi', 'receiptedit-invoices-for-woocommerce' ),
			'ar'   => __( 'Arabic', 'receiptedit-invoices-for-woocommerce' ),
			'zh'   => __( 'Chinese (Simplified)', 'receiptedit-invoices-for-woocommerce' ),
			'ja'   => __( 'Japanese', 'receiptedit-invoices-for-woocommerce' ),
		);
	}

	/**
	 * E-invoice format names.
	 *
	 * @return array
	 */
	public static function einvoice_choices() {
		return array(
			'off'           => __( 'No e-invoice (PDF invoice only)', 'receiptedit-invoices-for-woocommerce' ),
			'zugferd'       => __( 'ZUGFeRD 2 (PDF with the XML inside)', 'receiptedit-invoices-for-woocommerce' ),
			'facturx'       => __( 'Factur-X (PDF with the XML inside)', 'receiptedit-invoices-for-woocommerce' ),
			'xrechnung'     => __( 'XRechnung 3.0, UBL XML (plus a PDF copy)', 'receiptedit-invoices-for-woocommerce' ),
			'xrechnung_cii' => __( 'XRechnung 3.0, CII XML (plus a PDF copy)', 'receiptedit-invoices-for-woocommerce' ),
			'peppol'        => __( 'Peppol BIS Billing 3.0, UBL XML (plus a PDF copy)', 'receiptedit-invoices-for-woocommerce' ),
		);
	}

	/**
	 * Cleans the settings form before saving. WordPress (options.php) has already removed the
	 * slashes, so values are only sanitized here.
	 *
	 * @param mixed $input Raw form values.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$defaults = self::defaults();
		$clean    = array();
		$yes_no   = array( 'auto_create', 'credit_notes', 'attach_credit_notes', 'my_account', 'eu_note', 'einvoice', 'delete_files' );
		foreach ( $yes_no as $key ) {
			$clean[ $key ] = ( isset( $input[ $key ] ) && 'yes' === $input[ $key ] ) ? 'yes' : 'no';
		}
		$statuses          = isset( $input['statuses'] ) ? array_map( 'sanitize_key', (array) $input['statuses'] ) : array();
		$clean['statuses'] = array_values( array_intersect( $statuses, array_keys( self::status_choices() ) ) );
		$emails            = isset( $input['attach_emails'] ) ? array_map( 'sanitize_key', (array) $input['attach_emails'] ) : array();

		$clean['attach_emails'] = array_values( array_intersect( $emails, array_keys( self::email_choices() ) ) );
		$clean['paid_document'] = ( isset( $input['paid_document'] ) && 'receipt' === $input['paid_document'] ) ? 'receipt' : 'invoice';
		$clean['numbering']     = ( isset( $input['numbering'] ) && 'receiptedit' === $input['numbering'] ) ? 'receiptedit' : 'order';
		$clean['invoice_date']  = ( isset( $input['invoice_date'] ) && 'order' === $input['invoice_date'] ) ? 'order' : 'created';

		foreach ( array( 'invoice_prefix', 'credit_prefix' ) as $key ) {
			$value         = isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? sanitize_text_field( (string) $input[ $key ] ) : $defaults[ $key ];
			$clean[ $key ] = substr( $value, 0, 20 );
		}
		$language          = isset( $input['language'] ) ? sanitize_key( $input['language'] ) : 'auto';
		$clean['language'] = array_key_exists( $language, self::language_choices() ) ? $language : 'auto';
		$layout            = isset( $input['layout'] ) ? sanitize_key( $input['layout'] ) : '';
		$clean['layout']   = preg_match( '/^[a-z0-9_-]{0,30}$/', $layout ) ? $layout : '';
		$notes             = isset( $input['notes'] ) && is_scalar( $input['notes'] ) ? sanitize_textarea_field( (string) $input['notes'] ) : '';
		$clean['notes']    = function_exists( 'mb_substr' ) ? mb_substr( $notes, 0, 600 ) : substr( $notes, 0, 600 );

		foreach ( array( 'einvoice_de', 'einvoice_be', 'einvoice_fr', 'einvoice_other' ) as $key ) {
			$value         = isset( $input[ $key ] ) ? sanitize_key( $input[ $key ] ) : $defaults[ $key ];
			$clean[ $key ] = in_array( $value, self::EINVOICE_FORMATS, true ) ? $value : $defaults[ $key ];
		}
		$texts = array(
			'seller_vat_id'    => 30,
			'seller_contact'   => 100,
			'seller_phone'     => 40,
			'seller_peppol_id' => 120,
			'seller_iban'      => 42,
			'seller_bic'       => 11,
		);
		foreach ( $texts as $key => $max ) {
			$value         = isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? trim( sanitize_text_field( (string) $input[ $key ] ) ) : '';
			$clean[ $key ] = substr( $value, 0, $max );
		}
		$clean['seller_iban'] = strtoupper( preg_replace( '/\s+/', '', $clean['seller_iban'] ) );
		$clean['seller_bic']  = strtoupper( preg_replace( '/\s+/', '', $clean['seller_bic'] ) );
		return $clean;
	}
}
