<?php
/**
 * Turns WooCommerce orders and refunds into ReceiptEdit document requests.
 *
 * Amounts come from what WooCommerce stored on the order (line totals, line taxes, shipping, fees),
 * never recalculated from the catalog. Every line keeps its own tax rate so the printed tax lines
 * match WooCommerce's; the result is checked against the order total before a document is made.
 *
 * @package ReceiptEdit_Invoices
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order to document mapping.
 */
class ReceiptEdit_Mapper {

	/**
	 * EU member states (VAT area).
	 *
	 * @var string[]
	 */
	const EU = array( 'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE' );

	/**
	 * Order meta keys that common VAT number plugins use.
	 *
	 * @var string[]
	 */
	const VAT_KEYS = array( '_billing_vat_number', '_vat_number', 'vat_number', 'billing_eu_vat_number', '_billing_eu_vat_number', 'billing_vat_number', '_billing_vat', 'billing_vat', 'VAT Number', '_vat_id', 'vat_id', '_billing_vat_id', '_wc_billing/address/vat_number' );

	/**
	 * Customer VAT number from the order, if a plugin or the checkout stored one.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function vat_number( $order ) {
		$found = '';
		foreach ( self::VAT_KEYS as $key ) {
			$value = $order->get_meta( $key, true );
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				$found = trim( $value );
				break;
			}
		}
		/**
		 * Filters the customer VAT number printed on documents.
		 *
		 * @param string   $found VAT number.
		 * @param WC_Order $order Order.
		 */
		$found = (string) apply_filters( 'receiptedit_invoices_vat_number', $found, $order );
		return substr( sanitize_text_field( $found ), 0, 60 );
	}

	/**
	 * Number of decimals ReceiptEdit uses for a currency (ISO 4217 minor units).
	 *
	 * @param string $currency Currency code.
	 * @return int
	 */
	public static function digits( $currency ) {
		$zero  = array( 'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' );
		$three = array( 'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND' );
		if ( in_array( $currency, $zero, true ) ) {
			return 0;
		}
		return in_array( $currency, $three, true ) ? 3 : 2;
	}

	/**
	 * Document language for an order.
	 *
	 * @param WC_Order $order Order.
	 * @return string API language code.
	 */
	public static function language( $order ) {
		$setting = ReceiptEdit_Settings::get( 'language' );
		if ( in_array( $setting, ReceiptEdit_Settings::LANGUAGES, true ) ) {
			return $setting;
		}
		$locale = get_locale();
		if ( 'auto' === $setting ) {
			foreach ( array( 'wpml_language', '_wpml_language', 'pll_language', '_customer_locale', 'customer_locale' ) as $key ) {
				$value = $order->get_meta( $key, true );
				if ( is_string( $value ) && preg_match( '/^[a-z]{2}/', $value ) ) {
					$locale = $value;
					break;
				}
			}
			$customer = $order->get_customer_id();
			if ( $customer && get_locale() === $locale ) {
				$user_locale = get_user_meta( $customer, 'locale', true );
				if ( is_string( $user_locale ) && '' !== $user_locale ) {
					$locale = $user_locale;
				}
			}
		}
		$code = strtolower( substr( (string) $locale, 0, 2 ) );
		return in_array( $code, ReceiptEdit_Settings::LANGUAGES, true ) ? $code : 'en';
	}

	/**
	 * Number and date format: the document language with the customer's country.
	 *
	 * @param string $language API language.
	 * @param string $country  Two-letter country.
	 * @return string
	 */
	public static function locale( $language, $country ) {
		return preg_match( '/^[A-Z]{2}$/', (string) $country ) ? $language . '-' . $country : '';
	}

	/**
	 * Shortens text to a number of characters.
	 *
	 * @param string $text Text.
	 * @param int    $max  Characters.
	 * @return string
	 */
	public static function cut( $text, $max ) {
		$text = trim( preg_replace( '/[\x00-\x09\x0b-\x1f\x7f]/', ' ', (string) $text ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
	}

	/**
	 * One line of text (no line breaks).
	 *
	 * @param string $text Text.
	 * @param int    $max  Characters.
	 * @return string
	 */
	private static function line( $text, $max ) {
		return self::cut( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $text ) ), $max );
	}

	/**
	 * Countries that write the city before the postcode (New York, NY 10118). Same list as ReceiptEdit.
	 */
	const CITY_FIRST = array( 'US', 'CA', 'GB', 'AU', 'NZ', 'IE', 'IN', 'ZA', 'SG', 'MY', 'PH', 'PK', 'NG', 'KE', 'AE', 'SA', 'HK', 'JM', 'TT', 'PR' );

	/**
	 * Country name in the document language (CLDR names when PHP intl is available, else WooCommerce's).
	 *
	 * @param string $country Two letter code.
	 * @param string $locale  Locale or language code.
	 * @return string
	 */
	public static function country_name( $country, $locale ) {
		if ( '' === $country ) {
			return '';
		}
		if ( class_exists( 'Locale' ) ) {
			$name = Locale::getDisplayRegion( 'und-' . $country, str_replace( '-', '_', (string) $locale ) );
			if ( is_string( $name ) && '' !== $name && $name !== $country ) {
				return $name;
			}
		}
		$names = WC()->countries ? WC()->countries->get_countries() : array();
		$name  = isset( $names[ $country ] ) ? html_entity_decode( $names[ $country ], ENT_QUOTES, 'UTF-8' ) : $country;
		return trim( preg_replace( '/\s*\([A-Z]{2,3}\)$/', '', $name ) );
	}

	/**
	 * A party (buyer or ship-to) from an order address.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $type   billing or shipping.
	 * @param string   $locale Document locale or language, for the country name.
	 * @return array|null
	 */
	public static function party( $order, $type, $locale = 'en' ) {
		$get     = function ( $field ) use ( $order, $type ) {
			$method = 'get_' . $type . '_' . $field;
			return is_callable( array( $order, $method ) ) ? trim( (string) $order->$method() ) : '';
		};
		$company = $get( 'company' );
		$person  = trim( $get( 'first_name' ) . ' ' . $get( 'last_name' ) );
		$email   = 'billing' === $type ? $order->get_billing_email() : '';
		$name    = '' !== $company ? $company : ( '' !== $person ? $person : $email );
		if ( '' === $name && '' === $get( 'address_1' ) ) {
			return null;
		}
		$country = strtoupper( $get( 'country' ) );
		$state   = $get( 'state' );
		$city    = $get( 'city' );
		if ( '' !== $state && in_array( $country, array( 'US', 'CA', 'AU' ), true ) ) {
			$city = trim( $city . ', ' . $state, ', ' );
		}
		// The printed address is complete on its own: street lines, then city and postcode in the
		// local order, then the country name in the document language.
		$city_line = in_array( $country, self::CITY_FIRST, true ) ? trim( $city . ' ' . $get( 'postcode' ) ) : trim( $get( 'postcode' ) . ' ' . $city );
		$lines     = array_filter( array( '' !== $company && '' !== $person ? $person : '', $get( 'address_1' ), $get( 'address_2' ), $city_line, self::country_name( $country, $locale ) ) );
		$party     = array(
			'name'        => self::line( '' !== $name ? $name : __( 'Customer', 'receiptedit-invoices-for-woocommerce' ), 100 ),
			'address'     => self::cut( implode( "\n", array_map( array( __CLASS__, 'one_line' ), $lines ) ), 300 ),
			'street'      => self::line( trim( $get( 'address_1' ) . ( '' !== $get( 'address_2' ) ? ', ' . $get( 'address_2' ) : '' ) ), 100 ),
			'city'        => self::line( $city, 60 ),
			'postal_code' => self::line( $get( 'postcode' ), 20 ),
			'country'     => preg_match( '/^[A-Z]{2}$/', $country ) ? $country : '',
		);
		if ( '' !== $company && '' !== $person ) {
			$party['contact_name'] = self::line( $person, 100 );
		}
		if ( 'billing' === $type ) {
			if ( is_email( $email ) ) {
				$party['email'] = self::line( $email, 254 );
			}
			$phone = self::line( $order->get_billing_phone(), 40 );
			if ( '' !== $phone ) {
				$party['phone'] = $phone;
			}
			$vat = self::vat_number( $order );
			if ( '' !== $vat ) {
				$party['tax_id'] = $vat;
			}
		}
		return array_filter(
			$party,
			function ( $value ) {
				return '' !== $value;
			}
		);
	}

	/**
	 * Single line helper for array_map.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function one_line( $text ) {
		return self::line( $text, 100 );
	}

	/**
	 * Tax rates used on an order: rate ID => label, percent, compound.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function rates( $order ) {
		$rates = array();
		foreach ( $order->get_items( 'tax' ) as $tax ) {
			$id      = (int) $tax->get_rate_id();
			$percent = is_callable( array( $tax, 'get_rate_percent' ) ) ? $tax->get_rate_percent() : null;
			if ( null === $percent || '' === $percent ) {
				$percent = WC_Tax::get_rate_percent_value( $id );
			}
			$label        = $tax->get_label() ? $tax->get_label() : WC_Tax::get_rate_label( $id );
			$rates[ $id ] = array(
				'label'    => self::line( $label, 30 ),
				'percent'  => round( (float) $percent, 4 ),
				'compound' => (bool) $tax->is_compound(),
				'amount'   => (float) $tax->get_tax_total() + (float) $tax->get_shipping_tax_total(),
			);
		}
		return $rates;
	}

	/**
	 * Lines of an order or refund with their stored amounts and taxes.
	 *
	 * @param WC_Order|WC_Order_Refund $source   Order or refund.
	 * @param int                      $sign     1 for orders, -1 for refunds (their amounts are negative).
	 * @param string                   $language Document language.
	 * @param array                    $rates    Rates of the order.
	 * @return array
	 */
	public static function lines( $source, $sign, $language, array $rates ) {
		$lines = array();
		foreach ( $source->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			$type   = $item->get_type();
			$taxes  = $item->get_taxes();
			$total  = (float) $item->get_total() * $sign;
			$tax_t  = array();
			$tax_s  = array();
			$totals = isset( $taxes['total'] ) && is_array( $taxes['total'] ) ? $taxes['total'] : array();
			$subs   = isset( $taxes['subtotal'] ) && is_array( $taxes['subtotal'] ) ? $taxes['subtotal'] : $totals;
			foreach ( $totals as $rate_id => $amount ) {
				$tax_t[ (int) $rate_id ] = (float) $amount * $sign;
			}
			foreach ( $subs as $rate_id => $amount ) {
				$tax_s[ (int) $rate_id ] = (float) $amount * $sign;
			}
			if ( 'line_item' === $type ) {
				$subtotal    = (float) $item->get_subtotal() * $sign;
				$quantity    = (float) $item->get_quantity() * $sign;
				$description = $item->get_name();
				$product     = $item->get_product();
				if ( $product && $product->get_sku() ) {
					$description .= ' (' . ReceiptEdit_Labels::get( $language, 'sku' ) . ' ' . $product->get_sku() . ')';
				}
			} elseif ( 'shipping' === $type ) {
				$subtotal    = $total;
				$tax_s       = $tax_t;
				$quantity    = 1;
				$description = ReceiptEdit_Labels::get( $language, 'shipping' ) . ': ' . $item->get_name();
			} else {
				$subtotal    = $total;
				$tax_s       = $tax_t;
				$quantity    = 1;
				$description = $item->get_name();
			}
			if ( 'shipping' === $type && abs( $total ) < 0.00001 && ! array_filter( $tax_t ) && $sign < 0 ) {
				continue;
			}
			$used = array();
			foreach ( $tax_t as $rate_id => $amount ) {
				if ( ! isset( $rates[ $rate_id ] ) || $rates[ $rate_id ]['percent'] <= 0 ) {
					continue;
				}
				if ( abs( $amount ) > 0.000001 || abs( $total ) < 0.005 ) {
					$used[] = $rate_id;
				}
			}
			$lines[] = array(
				'type'        => $type,
				'description' => self::line( $description, 200 ),
				'quantity'    => abs( $quantity ) < 0.000001 ? 0 : $quantity,
				'subtotal'    => $subtotal,
				'total'       => $total,
				'tax_sub'     => array_sum( $tax_s ),
				'tax_total'   => array_sum( $tax_t ),
				'rates'       => $used,
			);
		}
		return $lines;
	}

	/**
	 * How taxes can be sent: none, single (one rate per line), multi (same set of up to 3 rates on
	 * every taxed line) or combined (anything else: one combined rate per line plus a breakdown note).
	 *
	 * @param array $lines Lines.
	 * @param array $rates Rates.
	 * @return string
	 */
	public static function tax_mode( array $lines, array $rates ) {
		$sets = array();
		foreach ( $lines as $line ) {
			if ( $line['rates'] ) {
				$ids = $line['rates'];
				sort( $ids );
				$sets[ implode( ',', $ids ) ] = $ids;
			}
		}
		if ( ! $sets ) {
			return 'none';
		}
		foreach ( $rates as $rate ) {
			if ( $rate['compound'] ) {
				return 'combined';
			}
		}
		$single = true;
		foreach ( $sets as $ids ) {
			if ( count( $ids ) > 1 ) {
				$single = false;
			}
		}
		if ( $single ) {
			return 'single';
		}
		return ( 1 === count( $sets ) && count( reset( $sets ) ) <= 3 ) ? 'multi' : 'combined';
	}

	/**
	 * Document items from lines.
	 *
	 * @param array $lines  Lines.
	 * @param array $rates  Rates.
	 * @param array $args   mode, gross (bool), digits, items_only (packing slip).
	 * @return array { items, taxes, tax_label, breakdown }
	 */
	public static function items( array $lines, array $rates, array $args ) {
		$mode      = $args['mode'];
		$gross     = ! empty( $args['gross'] );
		$digits    = (int) $args['digits'];
		$items     = array();
		$labels    = array();
		$breakdown = array();
		foreach ( $lines as $line ) {
			$quantity = $line['quantity'] ? $line['quantity'] : 1;
			$sub      = $gross ? $line['subtotal'] + $line['tax_sub'] : $line['subtotal'];
			$tot      = $gross ? $line['total'] + $line['tax_total'] : $line['total'];
			$discount = round( $sub - $tot, $digits );
			$item     = array(
				'description' => '' !== $line['description'] ? $line['description'] : '-',
				'quantity'    => $quantity,
			);
			if ( $discount > 0 && $sub > 0 && $quantity > 0 ) {
				$item['unit_price'] = round( $sub / $quantity, 8 );
				$item['discount']   = $discount;
			} else {
				$item['unit_price'] = round( $tot / $quantity, 8 );
			}
			if ( $quantity < 0 ) {
				// ReceiptEdit takes quantities of 0 or more: a negative line is one negative amount.
				$item['quantity']   = 1;
				$item['unit_price'] = round( $tot, 8 );
				unset( $item['discount'] );
			}
			$percents = array();
			foreach ( $line['rates'] as $rate_id ) {
				$percents[]                            = $rates[ $rate_id ]['percent'];
				$labels[ $rates[ $rate_id ]['label'] ] = true;
			}
			if ( 'single' === $mode && $percents ) {
				$item['tax_rate'] = $percents[0];
			} elseif ( 'multi' === $mode && ! $percents ) {
				$item['taxable'] = false;
			} elseif ( 'combined' === $mode && $percents ) {
				$item['tax_rate'] = abs( $line['total'] ) > 0.0001 ? round( $line['tax_total'] / $line['total'] * 100, 4 ) : array_sum( $percents );
			}
			$items[] = $item;
		}
		$taxes = array();
		if ( 'multi' === $mode ) {
			foreach ( $lines as $line ) {
				if ( $line['rates'] ) {
					foreach ( $line['rates'] as $rate_id ) {
						$taxes[] = array(
							'label' => '' !== $rates[ $rate_id ]['label'] ? $rates[ $rate_id ]['label'] : 'Tax',
							'rate'  => $rates[ $rate_id ]['percent'],
						);
					}
					break;
				}
			}
		}
		if ( 'combined' === $mode ) {
			foreach ( $rates as $rate ) {
				$breakdown[] = $rate;
			}
		}
		return array(
			'items'     => $items,
			'taxes'     => $taxes,
			'tax_label' => 1 === count( $labels ) ? (string) key( $labels ) : '',
			'breakdown' => $breakdown,
		);
	}

	/**
	 * Formats an amount for a note.
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency Currency.
	 * @return string
	 */
	private static function money_text( $amount, $currency ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $currency ) ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * True for a B2B sale between two different EU countries with a VAT number and no VAT charged.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_intra_eu_zero_rated( $order ) {
		$base    = WC()->countries->get_base_country();
		$country = $order->get_billing_country();
		return in_array( $base, self::EU, true ) && in_array( $country, self::EU, true ) && $base !== $country
			&& '' !== self::vat_number( $order ) && abs( (float) $order->get_total_tax() ) < 0.005 && (float) $order->get_total() > 0;
	}

	/**
	 * True when the order sells physical goods (it has shipping or a shippable product).
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function has_goods( $order ) {
		if ( $order->get_items( 'shipping' ) ) {
			return true;
		}
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			if ( $product && ! $product->is_virtual() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The invoice (or receipt) request for an order.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $args  number, date, force_net (bool), einvoice (format or ''), document (invoice|receipt).
	 * @return array { kind, body, expected, mode, gross, digits }
	 */
	public static function invoice( $order, array $args = array() ) {
		$settings = ReceiptEdit_Settings::all();
		$language = self::language( $order );
		$currency = $order->get_currency();
		$digits   = self::digits( $currency );
		$rates    = self::rates( $order );
		$lines    = self::lines( $order, 1, $language, $rates );
		$mode     = self::tax_mode( $lines, $rates );
		$einvoice = isset( $args['einvoice'] ) ? (string) $args['einvoice'] : '';
		$gross    = $order->get_prices_include_tax() && in_array( $mode, array( 'single', 'multi' ), true ) && empty( $args['force_net'] ) && '' === $einvoice;
		$paid     = $order->is_paid() || ( $order->get_date_paid() && ! $order->has_status( array( 'pending', 'failed', 'cancelled' ) ) );
		$kind     = ( 'receipt' === ( isset( $args['document'] ) ? $args['document'] : '' ) && $paid && '' === $einvoice ) ? 'receipt' : 'invoice';
		$built    = self::items( $lines, $rates, compact( 'mode', 'gross', 'digits' ) );

		$body   = array(
			'document_type' => $kind,
			'number'        => $args['number'],
			'date'          => $args['date'],
			'currency'      => $currency,
			'language'      => $language,
			'items'         => $built['items'],
		);
		$locale = self::locale( $language, $order->get_billing_country() );
		if ( '' !== $locale ) {
			$body['locale'] = $locale;
		}
		if ( 'receipt' === $kind ) {
			$body['layout'] = 'simple';
		} elseif ( '' !== $settings['layout'] ) {
			$body['layout'] = $settings['layout'];
		}
		$buyer = self::party( $order, 'billing', '' !== $locale ? $locale : $language );
		if ( $buyer ) {
			$body['buyer'] = $buyer;
		}
		if ( 'invoice' === $kind && $order->has_shipping_address() ) {
			$ship = self::party( $order, 'shipping', '' !== $locale ? $locale : $language );
			if ( $ship && ( ! $buyer || self::address_key( $ship ) !== self::address_key( $buyer ) ) ) {
				$body['ship_to'] = $ship;
			}
		}
		if ( $gross ) {
			$body['prices_include_tax'] = true;
		}
		if ( 'single' === $mode && '' !== $built['tax_label'] ) {
			$body['tax_label'] = $built['tax_label'];
		}
		if ( 'multi' === $mode ) {
			$body['taxes'] = $built['taxes'];
		}
		$notes = array();
		$eu    = self::is_intra_eu_zero_rated( $order );
		if ( 'none' === $mode && ( $rates || $eu ) ) {
			$body['tax_rate']  = 0;
			$body['tax_label'] = $eu ? ReceiptEdit_Labels::get( $language, 'vat' ) : ( $rates ? (string) reset( $rates )['label'] : ReceiptEdit_Labels::get( $language, 'vat' ) );
			if ( '' === $body['tax_label'] ) {
				unset( $body['tax_label'] );
			}
		}
		if ( $eu && 'yes' === $settings['eu_note'] ) {
			$notes[] = ReceiptEdit_Labels::get( $language, self::has_goods( $order ) ? 'rc_goods' : 'rc_services' );
		}
		if ( 'combined' === $mode && $built['breakdown'] ) {
			$parts = array();
			foreach ( $built['breakdown'] as $rate ) {
				$parts[] = $rate['label'] . ' ' . wc_format_localized_decimal( $rate['percent'] ) . '%: ' . self::money_text( $rate['amount'], $currency );
			}
			$notes[] = ReceiptEdit_Labels::get( $language, 'tax_breakdown' ) . ': ' . implode( '; ', $parts );
		}
		if ( '' !== $settings['notes'] ) {
			$notes[] = $settings['notes'];
		}
		if ( $notes ) {
			$body['notes'] = self::cut( implode( "\n\n", $notes ), 1000 );
		}

		$fields  = array(
			array(
				'label' => ReceiptEdit_Labels::get( $language, 'order' ),
				'value' => '#' . $order->get_order_number(),
			),
		);
		$created = $order->get_date_created();
		if ( $created && $created->date( 'Y-m-d' ) !== $args['date'] ) {
			$fields[] = array(
				'label' => ReceiptEdit_Labels::get( $language, 'order_date' ),
				'value' => $created->date_i18n( wc_date_format() ),
			);
		}
		$method = self::line( $order->get_payment_method_title(), 60 );
		if ( '' !== $method ) {
			if ( 'receipt' === $kind ) {
				$body['payment_method'] = $method;
			} else {
				$fields[] = array(
					'label' => ReceiptEdit_Labels::get( $language, 'payment_method' ),
					'value' => $method,
				);
			}
		}
		$coupons = $order->get_coupon_codes();
		if ( $coupons ) {
			$fields[] = array(
				'label' => ReceiptEdit_Labels::get( $language, 'coupons' ),
				'value' => self::line( implode( ', ', $coupons ), 100 ),
			);
		}
		foreach ( $fields as $index => $field ) {
			$fields[ $index ]['label'] = self::line( $field['label'], 40 );
			$fields[ $index ]['value'] = self::line( $field['value'], 100 );
		}
		$body['custom_fields'] = array_slice( $fields, 0, 8 );
		if ( $paid ) {
			$body['amount_paid'] = round( (float) $order->get_total(), $digits );
		}

		$expected = array(
			'total' => round( (float) $order->get_total(), $digits ),
			'tax'   => round( (float) $order->get_total_tax(), $digits ),
			'rates' => array(),
		);
		if ( in_array( $mode, array( 'single', 'multi' ), true ) ) {
			foreach ( $rates as $rate ) {
				$key = (string) $rate['percent'];
				if ( ! isset( $expected['rates'][ $key ] ) ) {
					$expected['rates'][ $key ] = 0.0;
				}
				$expected['rates'][ $key ] += $rate['amount'];
			}
		}
		return array(
			'kind'     => $kind,
			'body'     => $body,
			'expected' => $expected,
			'mode'     => $mode,
			'gross'    => $gross,
			'digits'   => $digits,
		);
	}

	/**
	 * Comparable form of an address.
	 *
	 * @param array $party Party.
	 * @return string
	 */
	private static function address_key( array $party ) {
		$keys = array( 'name', 'street', 'city', 'postal_code', 'country' );
		$out  = array();
		foreach ( $keys as $key ) {
			$out[] = isset( $party[ $key ] ) ? strtolower( $party[ $key ] ) : '';
		}
		return implode( '|', $out );
	}

	/**
	 * The credit note request for a refund.
	 *
	 * @param WC_Order        $order   Order.
	 * @param WC_Order_Refund $refund  Refund.
	 * @param array           $args    number, date, invoice_number.
	 * @return array { kind, body, expected, mode, gross, digits }
	 */
	public static function credit_note( $order, $refund, array $args ) {
		$settings = ReceiptEdit_Settings::all();
		$language = self::language( $order );
		$currency = $order->get_currency();
		$digits   = self::digits( $currency );
		$rates    = self::rates( $order );
		$lines    = self::lines( $refund, -1, $language, $rates );
		$amount   = round( abs( (float) $refund->get_amount() ), $digits );
		if ( ! $lines ) {
			$lines[] = array(
				'type'        => 'fee',
				'description' => self::line( sprintf( ReceiptEdit_Labels::get( $language, 'refund_for' ), '#' . $order->get_order_number() ), 200 ),
				'quantity'    => 1,
				'subtotal'    => $amount,
				'total'       => $amount,
				'tax_sub'     => 0,
				'tax_total'   => 0,
				'rates'       => array(),
			);
		}
		$mode   = self::tax_mode( $lines, $rates );
		$gross  = $order->get_prices_include_tax() && in_array( $mode, array( 'single', 'multi' ), true ) && empty( $args['force_net'] );
		$built  = self::items( $lines, $rates, compact( 'mode', 'gross', 'digits' ) );
		$body   = array(
			'document_type' => 'credit_note',
			'number'        => $args['number'],
			'date'          => $args['date'],
			'currency'      => $currency,
			'language'      => $language,
			'items'         => $built['items'],
		);
		$locale = self::locale( $language, $order->get_billing_country() );
		if ( '' !== $locale ) {
			$body['locale'] = $locale;
		}
		if ( '' !== $settings['layout'] ) {
			$body['layout'] = $settings['layout'];
		}
		$buyer = self::party( $order, 'billing', '' !== $locale ? $locale : $language );
		if ( $buyer ) {
			$body['buyer'] = $buyer;
		}
		if ( $gross ) {
			$body['prices_include_tax'] = true;
		}
		if ( 'single' === $mode && '' !== $built['tax_label'] ) {
			$body['tax_label'] = $built['tax_label'];
		}
		if ( 'multi' === $mode ) {
			$body['taxes'] = $built['taxes'];
		}
		$notes = array();
		if ( '' !== $args['invoice_number'] ) {
			$notes[] = sprintf( ReceiptEdit_Labels::get( $language, 'credit_for' ), $args['invoice_number'] );
		}
		if ( $refund->get_reason() ) {
			$notes[] = ReceiptEdit_Labels::get( $language, 'reason' ) . ': ' . self::line( $refund->get_reason(), 300 );
		}
		if ( 'combined' === $mode ) {
			$notes[] = ReceiptEdit_Labels::get( $language, 'tax_breakdown' ) . ': ' . self::money_text( abs( (float) $refund->get_total_tax() ), $currency );
		}
		if ( $notes ) {
			$body['notes'] = self::cut( implode( "\n", $notes ), 1000 );
		}
		$fields                = array(
			array(
				'label' => ReceiptEdit_Labels::get( $language, 'invoice' ),
				'value' => self::line( $args['invoice_number'], 100 ),
			),
			array(
				'label' => ReceiptEdit_Labels::get( $language, 'order' ),
				'value' => '#' . $order->get_order_number(),
			),
		);
		$body['custom_fields'] = array_values(
			array_filter(
				$fields,
				function ( $field ) {
					return '' !== $field['value'];
				}
			)
		);
		return array(
			'kind'     => 'invoice',
			'body'     => $body,
			'expected' => array(
				'total' => $amount,
				'tax'   => round( abs( (float) $refund->get_total_tax() ), $digits ),
				'rates' => array(),
			),
			'mode'     => $mode,
			'gross'    => $gross,
			'digits'   => $digits,
		);
	}

	/**
	 * The packing slip request for an order (items and quantities, no prices).
	 *
	 * @param WC_Order $order Order.
	 * @param array    $args  number, date.
	 * @return array { kind, body }
	 */
	public static function packing_slip( $order, array $args ) {
		$language = self::language( $order );
		$items    = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$quantity = (float) $item->get_quantity() + (float) $order->get_qty_refunded_for_item( $item_id );
			if ( $quantity <= 0 ) {
				continue;
			}
			$description = $item->get_name();
			$product     = $item->get_product();
			if ( $product && $product->get_sku() ) {
				$description .= ' (' . ReceiptEdit_Labels::get( $language, 'sku' ) . ' ' . $product->get_sku() . ')';
			}
			$items[] = array(
				'description' => self::line( $description, 200 ),
				'quantity'    => $quantity,
			);
		}
		if ( ! $items ) {
			$items[] = array(
				'description' => '#' . $order->get_order_number(),
				'quantity'    => 0,
			);
		}
		$body   = array(
			'document_type' => 'packing_slip',
			'number'        => $args['number'],
			'date'          => $args['date'],
			'currency'      => $order->get_currency(),
			'language'      => $language,
			'items'         => $items,
			'custom_fields' => array(
				array(
					'label' => self::line( ReceiptEdit_Labels::get( $language, 'order' ), 40 ),
					'value' => '#' . $order->get_order_number(),
				),
			),
		);
		$locale = self::locale( $language, $order->get_billing_country() );
		if ( '' !== $locale ) {
			$body['locale'] = $locale;
		}
		$buyer = self::party( $order, 'billing', '' !== $locale ? $locale : $language );
		if ( $buyer ) {
			$body['buyer'] = $buyer;
		}
		$ship = $order->has_shipping_address() ? self::party( $order, 'shipping', '' !== $locale ? $locale : $language ) : null;
		if ( $ship ) {
			$body['ship_to'] = $ship;
		}
		if ( $order->get_customer_note() ) {
			$body['notes'] = self::cut( ReceiptEdit_Labels::get( $language, 'customer_note' ) . ': ' . $order->get_customer_note(), 1000 );
		}
		return array(
			'kind' => 'invoice',
			'body' => $body,
		);
	}
}
