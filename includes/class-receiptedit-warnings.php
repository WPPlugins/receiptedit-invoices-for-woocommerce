<?php
/**
 * Plain checks shown in the order box before an invoice goes out.
 *
 * @package ReceiptEdit_Invoices
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order warnings.
 */
class ReceiptEdit_Warnings {

	/**
	 * Countries where shops usually charge VAT or GST on sales to consumers there.
	 *
	 * @var string[]
	 */
	const VAT_COUNTRIES = array( 'GB', 'NO', 'CH', 'CA', 'AU', 'NZ', 'IN', 'SG', 'JP', 'ZA', 'AE', 'SA', 'MX', 'BR', 'TR', 'IS' );

	/**
	 * Warnings for an order.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	public static function for_order( $order ) {
		$warnings = array();
		$country  = $order->get_billing_country();
		$company  = trim( $order->get_billing_company() );
		$vat      = ReceiptEdit_Mapper::vat_number( $order );
		$european = in_array( $country, ReceiptEdit_Mapper::EU, true ) || 'GB' === $country;

		if ( '' !== $company && $european && '' === $vat ) {
			$warnings[] = __( 'Business order from the EU or UK without a VAT number. If the customer is VAT registered, ask for the number (it is printed on the invoice and needed for zero-rated EU sales and e-invoices).', 'receiptedit-invoices-for-woocommerce' );
		}
		if ( '' !== $vat && preg_match( '/^[A-Z]{2}/i', $vat ) && $european ) {
			$prefix = strtoupper( substr( $vat, 0, 2 ) );
			$expect = 'GR' === $country ? 'EL' : $country;
			if ( $prefix !== $expect && ! ( 'GB' === $country && 'XI' === $prefix ) ) {
				/* translators: 1: VAT number, 2: country code */
				$warnings[] = sprintf( __( 'The VAT number %1$s does not start with the billing country code %2$s.', 'receiptedit-invoices-for-woocommerce' ), $vat, $expect );
			}
		}

		$missing = array();
		if ( '' === $company && '' === trim( $order->get_billing_first_name() . $order->get_billing_last_name() ) ) {
			$missing[] = __( 'name', 'receiptedit-invoices-for-woocommerce' );
		}
		if ( '' === trim( $order->get_billing_address_1() ) ) {
			$missing[] = __( 'street', 'receiptedit-invoices-for-woocommerce' );
		}
		if ( '' === trim( $order->get_billing_city() ) ) {
			$missing[] = __( 'city', 'receiptedit-invoices-for-woocommerce' );
		}
		if ( '' === trim( $order->get_billing_postcode() ) && self::postcode_required( $country ) ) {
			$missing[] = __( 'postal code', 'receiptedit-invoices-for-woocommerce' );
		}
		if ( '' === $country ) {
			$missing[] = __( 'country', 'receiptedit-invoices-for-woocommerce' );
		}
		if ( $missing ) {
			/* translators: %s: list of missing address parts */
			$warnings[] = sprintf( __( 'The billing address is missing: %s.', 'receiptedit-invoices-for-woocommerce' ), implode( ', ', $missing ) );
		}

		if ( ! wc_tax_enabled() && '' !== $country && ( in_array( $country, ReceiptEdit_Mapper::EU, true ) || in_array( $country, self::VAT_COUNTRIES, true ) ) && ! ReceiptEdit_Mapper::is_intra_eu_zero_rated( $order ) ) {
			/* translators: %s: country name */
			$warnings[] = sprintf( __( 'Taxes are turned off in WooCommerce, so this invoice shows no VAT or GST. If you are registered for VAT or GST for sales to %s, turn on taxes in WooCommerce > Settings > General.', 'receiptedit-invoices-for-woocommerce' ), self::country_name( $country ) );
		}

		$format = ReceiptEdit_Einvoice::format( $order );
		if ( '' !== $format ) {
			foreach ( ReceiptEdit_Einvoice::missing( $order, $format ) as $problem ) {
				/* translators: 1: e-invoice format, 2: what is missing */
				$warnings[] = sprintf( __( 'E-invoice (%1$s) cannot be made yet: %2$s', 'receiptedit-invoices-for-woocommerce' ), ReceiptEdit_Einvoice::name( $format ), $problem );
			}
		}
		return $warnings;
	}

	/**
	 * True when WooCommerce asks for a postcode in that country.
	 *
	 * @param string $country Country.
	 * @return bool
	 */
	private static function postcode_required( $country ) {
		if ( '' === $country ) {
			return true;
		}
		$locale = WC()->countries->get_country_locale();
		if ( isset( $locale[ $country ]['postcode'] ) ) {
			$field = $locale[ $country ]['postcode'];
			if ( ( isset( $field['hidden'] ) && $field['hidden'] ) || ( isset( $field['required'] ) && ! $field['required'] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Country name.
	 *
	 * @param string $code Country code.
	 * @return string
	 */
	private static function country_name( $code ) {
		$countries = WC()->countries->get_countries();
		return isset( $countries[ $code ] ) ? html_entity_decode( $countries[ $code ], ENT_QUOTES, 'UTF-8' ) : $code;
	}
}
