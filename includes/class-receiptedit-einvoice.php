<?php
/**
 * EU e-invoices for B2B orders: picks the format for the customer's country, completes the
 * request with what EN 16931 needs, and lists missing data before anything is made.
 *
 * @package ReceiptEdit_Invoices
 */

defined( 'ABSPATH' ) || exit;

/**
 * E-invoice rules.
 */
class ReceiptEdit_Einvoice {

	/**
	 * Peppol address schemes ReceiptEdit builds from a VAT ID (same list as the API).
	 *
	 * @var string[]
	 */
	const VAT_SCHEMES = array( 'DE', 'FR', 'AT', 'IT', 'ES', 'NL', 'BE', 'LU', 'PT', 'IE', 'SE', 'DK', 'FI', 'PL', 'GR', 'EL', 'CY', 'CZ', 'EE', 'HR', 'HU', 'LT', 'LV', 'MT', 'RO', 'SI', 'SK', 'BG', 'GB' );

	/**
	 * True for a business customer: a company name and a VAT number.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_b2b( $order ) {
		return '' !== trim( $order->get_billing_company() ) && '' !== ReceiptEdit_Mapper::vat_number( $order );
	}

	/**
	 * The e-invoice format for an order, or '' for a plain PDF invoice.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function format( $order ) {
		$settings = ReceiptEdit_Settings::all();
		$format   = '';
		if ( 'yes' === $settings['einvoice'] && self::is_b2b( $order ) ) {
			$country = $order->get_billing_country();
			if ( 'DE' === $country ) {
				$format = $settings['einvoice_de'];
			} elseif ( 'BE' === $country ) {
				$format = $settings['einvoice_be'];
			} elseif ( 'FR' === $country ) {
				$format = $settings['einvoice_fr'];
			} elseif ( in_array( $country, ReceiptEdit_Mapper::EU, true ) ) {
				$format = $settings['einvoice_other'];
			}
		}
		if ( 'off' === $format ) {
			$format = '';
		}
		/**
		 * Filters the e-invoice format of an order: '', facturx, zugferd, xrechnung, xrechnung_cii or peppol.
		 *
		 * @param string   $format Format.
		 * @param WC_Order $order  Order.
		 */
		$format = (string) apply_filters( 'receiptedit_invoices_einvoice_format', $format, $order );
		return in_array( $format, ReceiptEdit_Settings::EINVOICE_FORMATS, true ) && 'off' !== $format ? $format : '';
	}

	/**
	 * Human name of a format.
	 *
	 * @param string $format Format.
	 * @return string
	 */
	public static function name( $format ) {
		$names = array(
			'facturx'       => 'Factur-X',
			'zugferd'       => 'ZUGFeRD',
			'xrechnung'     => 'XRechnung (UBL)',
			'xrechnung_cii' => 'XRechnung (CII)',
			'peppol'        => 'Peppol BIS 3.0',
		);
		return isset( $names[ $format ] ) ? $names[ $format ] : $format;
	}

	/**
	 * True when the format is an XML file (with a readable PDF copy).
	 *
	 * @param string $format Format.
	 * @return bool
	 */
	public static function is_xml( $format ) {
		return in_array( $format, array( 'xrechnung', 'xrechnung_cii', 'peppol' ), true );
	}

	/**
	 * Seller details for an e-invoice: the ReceiptEdit business profile, with gaps filled from the
	 * WooCommerce store address and the plugin's e-invoice settings.
	 *
	 * @return array
	 */
	public static function seller() {
		$settings = ReceiptEdit_Settings::all();
		$seller   = ReceiptEdit_Connection::profile_seller();
		$base     = explode( ':', (string) get_option( 'woocommerce_default_country', '' ) );
		$fill     = array(
			'name'               => get_bloginfo( 'name' ),
			'street'             => trim( get_option( 'woocommerce_store_address', '' ) . ( get_option( 'woocommerce_store_address_2', '' ) ? ', ' . get_option( 'woocommerce_store_address_2', '' ) : '' ) ),
			'city'               => (string) get_option( 'woocommerce_store_city', '' ),
			'postal_code'        => (string) get_option( 'woocommerce_store_postcode', '' ),
			'country'            => strtoupper( $base[0] ),
			'email'              => (string) get_option( 'woocommerce_email_from_address', get_option( 'admin_email' ) ),
			'tax_id'             => $settings['seller_vat_id'],
			'contact_name'       => $settings['seller_contact'],
			'phone'              => $settings['seller_phone'],
			'electronic_address' => $settings['seller_peppol_id'],
		);
		$limits   = array(
			'name'               => 100,
			'street'             => 100,
			'city'               => 60,
			'postal_code'        => 20,
			'country'            => 2,
			'email'              => 254,
			'tax_id'             => 60,
			'contact_name'       => 100,
			'phone'              => 40,
			'electronic_address' => 120,
		);
		// The address is one unit: when the profile has no full street address, the store's whole
		// address (with its country) is used, so parts of two addresses are never mixed.
		$group = array( 'street', 'city', 'postal_code', 'country' );
		if ( empty( $seller['street'] ) || empty( $seller['city'] ) || empty( $seller['postal_code'] ) ) {
			if ( '' !== $fill['street'] && '' !== $fill['city'] && '' !== $fill['country'] ) {
				foreach ( array_merge( $group, array( 'address' ) ) as $key ) {
					unset( $seller[ $key ] );
				}
			}
		} else {
			foreach ( $group as $key ) {
				unset( $fill[ $key ] );
			}
		}
		foreach ( $fill as $key => $value ) {
			if ( empty( $seller[ $key ] ) && '' !== trim( (string) $value ) ) {
				$seller[ $key ] = ReceiptEdit_Mapper::cut( $value, $limits[ $key ] );
			}
		}
		if ( ! empty( $seller['email'] ) && ! is_email( $seller['email'] ) ) {
			unset( $seller['email'] );
		}
		return $seller;
	}

	/**
	 * Payment facts: the shop's IBAN (settings, else the WooCommerce bank transfer account), else the way the order was paid.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function payment( $order ) {
		$settings = ReceiptEdit_Settings::all();
		$iban     = $settings['seller_iban'];
		$bic      = $settings['seller_bic'];
		$name     = '';
		if ( '' === $iban ) {
			$accounts = get_option( 'woocommerce_bacs_accounts', array() );
			foreach ( is_array( $accounts ) ? $accounts : array() as $account ) {
				if ( ! empty( $account['iban'] ) ) {
					$iban = strtoupper( preg_replace( '/\s+/', '', $account['iban'] ) );
					$bic  = isset( $account['bic'] ) ? strtoupper( preg_replace( '/\s+/', '', $account['bic'] ) ) : '';
					$name = isset( $account['account_name'] ) ? $account['account_name'] : '';
					break;
				}
			}
		}
		if ( '' !== $iban ) {
			$payment = array( 'iban' => $iban );
			if ( preg_match( '/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $bic ) ) {
				$payment['bic'] = $bic;
			}
			if ( '' !== $name ) {
				$payment['account_name'] = ReceiptEdit_Mapper::cut( $name, 100 );
			}
			return $payment;
		}
		// UNTDID 4461 payment means: 48 card, 68 online payment service, 10 cash, 20 cheque, 30 credit transfer, 1 not defined.
		$method = (string) $order->get_payment_method();
		$code   = '1';
		if ( preg_match( '/stripe|card|braintree|square|mollie_wc_gateway_creditcard|woocommerce_payments|ppcp-credit/', $method ) ) {
			$code = '48';
		} elseif ( preg_match( '/paypal|ppcp|klarna|mollie|amazon|apple|google/', $method ) ) {
			$code = '68';
		} elseif ( 'cod' === $method ) {
			$code = '10';
		} elseif ( 'cheque' === $method ) {
			$code = '20';
		} elseif ( 'bacs' === $method ) {
			$code = '30';
		}
		return array( 'means_code' => $code );
	}

	/**
	 * Reason code for lines without VAT (UNCL 5305).
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function zero_category( $order ) {
		if ( ReceiptEdit_Mapper::is_intra_eu_zero_rated( $order ) ) {
			return ReceiptEdit_Mapper::has_goods( $order ) ? 'K' : 'AE';
		}
		return in_array( $order->get_billing_country(), ReceiptEdit_Mapper::EU, true ) ? 'Z' : 'G';
	}

	/**
	 * The einvoice part of the request.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $format Format.
	 * @return array
	 */
	public static function options( $order, $format ) {
		$reference = '';
		foreach ( array( '_receiptedit_buyer_reference', '_billing_leitweg_id', 'leitweg_id', '_buyer_reference', 'buyer_reference' ) as $key ) {
			$value = $order->get_meta( $key, true );
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				$reference = trim( $value );
				break;
			}
		}
		if ( '' === $reference ) {
			$reference = (string) $order->get_order_number();
		}
		$date = $order->get_date_completed() ? $order->get_date_completed() : ( $order->get_date_paid() ? $order->get_date_paid() : $order->get_date_created() );
		return array(
			'format'             => $format,
			'buyer_reference'    => ReceiptEdit_Mapper::cut( $reference, 100 ),
			'order_reference'    => ReceiptEdit_Mapper::cut( (string) $order->get_order_number(), 100 ),
			'delivery_date'      => $date ? $date->date( 'Y-m-d' ) : current_time( 'Y-m-d' ),
			'payment'            => self::payment( $order ),
			'zero_rate_category' => self::zero_category( $order ),
		);
	}

	/**
	 * Turns an invoice request into an e-invoice request.
	 *
	 * @param array    $built  Result of ReceiptEdit_Mapper::invoice().
	 * @param WC_Order $order  Order.
	 * @param string   $format Format.
	 * @return array
	 */
	public static function apply( array $built, $order, $format ) {
		$built['body']['seller']         = self::seller();
		$built['body']['use_saved_logo'] = true;
		$built['body']['einvoice']       = self::options( $order, $format );
		return $built;
	}

	/**
	 * What is missing for an e-invoice, as plain sentences. Empty when it can be made.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $format Format.
	 * @return string[]
	 */
	public static function missing( $order, $format ) {
		$problems       = array();
		$seller         = self::seller();
		$buyer          = ReceiptEdit_Mapper::party( $order, 'billing' );
		$buyer          = $buyer ? $buyer : array();
		$xr             = in_array( $format, array( 'xrechnung', 'xrechnung_cii' ), true );
		$vat_ok         = function ( $value ) {
			return (bool) preg_match( '/^(?:[A-Z]{2}|EL)[0-9A-Z+*.]{2,13}$/', strtoupper( preg_replace( '/\s+/', '', (string) $value ) ) );
		};
		$labels         = array(
			'street'      => __( 'street', 'receiptedit-invoices-for-woocommerce' ),
			'city'        => __( 'city', 'receiptedit-invoices-for-woocommerce' ),
			'postal_code' => __( 'postal code', 'receiptedit-invoices-for-woocommerce' ),
			'country'     => __( 'country', 'receiptedit-invoices-for-woocommerce' ),
		);
		$seller_missing = array();
		foreach ( $labels as $key => $label ) {
			if ( empty( $seller[ $key ] ) ) {
				$seller_missing[] = $label;
			}
		}
		if ( empty( $seller['tax_id'] ) || ! $vat_ok( $seller['tax_id'] ) ) {
			$seller_missing[] = __( 'VAT ID', 'receiptedit-invoices-for-woocommerce' );
		}
		if ( $xr ) {
			foreach ( array(
				'contact_name' => __( 'contact name', 'receiptedit-invoices-for-woocommerce' ),
				'phone'        => __( 'phone', 'receiptedit-invoices-for-woocommerce' ),
				'email'        => __( 'email', 'receiptedit-invoices-for-woocommerce' ),
			) as $key => $label ) {
				if ( empty( $seller[ $key ] ) ) {
					$seller_missing[] = $label;
				}
			}
		}
		if ( 'peppol' === $format && empty( $seller['electronic_address'] ) && ! ( ! empty( $seller['tax_id'] ) && $vat_ok( $seller['tax_id'] ) && in_array( strtoupper( substr( preg_replace( '/\s+/', '', $seller['tax_id'] ), 0, 2 ) ), self::VAT_SCHEMES, true ) ) ) {
			$seller_missing[] = __( 'Peppol ID', 'receiptedit-invoices-for-woocommerce' );
		}
		if ( $seller_missing ) {
			/* translators: %s: list of missing fields */
			$problems[] = sprintf( __( 'Your business details are missing: %s. Add them to your ReceiptEdit business profile or in the e-invoice settings of this plugin.', 'receiptedit-invoices-for-woocommerce' ), implode( ', ', $seller_missing ) );
		}
		$buyer_missing = array();
		foreach ( $labels as $key => $label ) {
			if ( empty( $buyer[ $key ] ) ) {
				$buyer_missing[] = $label;
			}
		}
		if ( '' === trim( $order->get_billing_company() ) ) {
			$buyer_missing[] = __( 'company name', 'receiptedit-invoices-for-woocommerce' );
		}
		if ( empty( $buyer['tax_id'] ) || ! $vat_ok( $buyer['tax_id'] ) ) {
			$buyer_missing[] = __( 'valid VAT ID (like DE123456789)', 'receiptedit-invoices-for-woocommerce' );
		}
		if ( $xr && empty( $buyer['email'] ) ) {
			$buyer_missing[] = __( 'email', 'receiptedit-invoices-for-woocommerce' );
		}
		if ( 'peppol' === $format && ! empty( $buyer['tax_id'] ) && ! in_array( strtoupper( substr( preg_replace( '/\s+/', '', $buyer['tax_id'] ), 0, 2 ) ), self::VAT_SCHEMES, true ) ) {
			$buyer_missing[] = __( 'Peppol ID', 'receiptedit-invoices-for-woocommerce' );
		}
		if ( $buyer_missing ) {
			/* translators: %s: list of missing fields */
			$problems[] = sprintf( __( 'The customer\'s billing details are missing: %s.', 'receiptedit-invoices-for-woocommerce' ), implode( ', ', $buyer_missing ) );
		}
		if ( ReceiptEdit_Mapper::digits( $order->get_currency() ) > 2 ) {
			$problems[] = __( 'E-invoices allow at most 2 decimals; this order currency uses 3.', 'receiptedit-invoices-for-woocommerce' );
		}
		$rates = ReceiptEdit_Mapper::rates( $order );
		$mode  = ReceiptEdit_Mapper::tax_mode( ReceiptEdit_Mapper::lines( $order, 1, 'en', $rates ), $rates );
		if ( in_array( $mode, array( 'multi', 'combined' ), true ) ) {
			$problems[] = __( 'Some lines carry more than one tax. E-invoices need one VAT rate per line.', 'receiptedit-invoices-for-woocommerce' );
		}
		if ( ! wc_tax_enabled() && ! ReceiptEdit_Mapper::is_intra_eu_zero_rated( $order ) && ! empty( $seller['country'] ) && $order->get_billing_country() === $seller['country'] ) {
			$problems[] = __( 'Taxes are turned off in WooCommerce, so this domestic e-invoice would show no VAT. Turn on taxes in WooCommerce > Settings > General.', 'receiptedit-invoices-for-woocommerce' );
		}
		return $problems;
	}
}
