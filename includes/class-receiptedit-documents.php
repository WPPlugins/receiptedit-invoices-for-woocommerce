<?php
/**
 * Makes invoices, e-invoices, credit notes and packing slips, stores them and keeps their state
 * in order meta. Work runs in the background (Action Scheduler) and retries on its own when
 * ReceiptEdit is busy, down or the monthly limit is reached; checkout and emails never wait on a
 * failure.
 *
 * @package ReceiptEdit_Invoices
 */

defined( 'ABSPATH' ) || exit;

/**
 * Document service.
 */
class ReceiptEdit_Documents {

	const META_INVOICE      = '_receiptedit_invoice';
	const META_ERROR        = '_receiptedit_invoice_error';
	const META_CREDITS      = '_receiptedit_credit_notes';
	const META_CREDIT_ERROR = '_receiptedit_credit_errors';
	const META_PACKING      = '_receiptedit_packing_slip';
	const HOOK              = 'receiptedit_invoices_make_document';
	const GROUP             = 'receiptedit-invoices';
	const DOWN_FLAG         = 'receiptedit_api_down';

	/**
	 * Writes to the WooCommerce log (WooCommerce > Status > Logs, source receiptedit-invoices).
	 *
	 * @param string $level   info, warning or error.
	 * @param string $message Message (never tokens).
	 */
	public static function log( $level, $message ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => 'receiptedit-invoices' ) );
		}
	}

	// ---------- Records ----------

	/**
	 * Stored invoice of an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array|null
	 */
	public static function invoice( $order ) {
		$record = $order->get_meta( self::META_INVOICE, true );
		return is_array( $record ) && ! empty( $record['number'] ) ? $record : null;
	}

	/**
	 * Last invoice error of an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array|null
	 */
	public static function invoice_error( $order ) {
		$error = $order->get_meta( self::META_ERROR, true );
		return is_array( $error ) && ! empty( $error['message'] ) ? $error : null;
	}

	/**
	 * Credit notes of an order, by refund ID.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function credit_notes( $order ) {
		$notes = $order->get_meta( self::META_CREDITS, true );
		return is_array( $notes ) ? $notes : array();
	}

	/**
	 * Credit note errors of an order, by refund ID.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function credit_errors( $order ) {
		$errors = $order->get_meta( self::META_CREDIT_ERROR, true );
		return is_array( $errors ) ? $errors : array();
	}

	/**
	 * Stored packing slip.
	 *
	 * @param WC_Order $order Order.
	 * @return array|null
	 */
	public static function packing_slip( $order ) {
		$record = $order->get_meta( self::META_PACKING, true );
		return is_array( $record ) && ! empty( $record['files'] ) ? $record : null;
	}

	// ---------- Queue ----------

	/**
	 * Queues a document to be made in the background.
	 *
	 * @param int    $order_id  Order ID.
	 * @param string $type      invoice or credit_note.
	 * @param int    $refund_id Refund ID for credit notes.
	 * @param int    $delay     Seconds to wait.
	 * @return bool
	 */
	public static function queue( $order_id, $type = 'invoice', $refund_id = 0, $delay = 0 ) {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return false;
		}
		$args = array( (int) $order_id, (string) $type, (int) $refund_id );
		// Only a waiting job counts: a retry is queued from inside the running job, which must not block it.
		$waiting = function_exists( 'as_get_scheduled_actions' ) ? as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'args'     => $args,
				'group'    => self::GROUP,
				'status'   => 'pending',
				'per_page' => 1,
			),
			'ids'
		) : array();
		if ( $waiting ) {
			return true;
		}
		as_schedule_single_action( time() + max( 0, (int) $delay ), self::HOOK, $args, self::GROUP );
		return true;
	}

	/**
	 * True when a document of the order is waiting in the queue.
	 *
	 * @param int    $order_id  Order ID.
	 * @param string $type      Type.
	 * @param int    $refund_id Refund ID.
	 * @return int|false Time it runs, or false.
	 */
	public static function queued( $order_id, $type = 'invoice', $refund_id = 0 ) {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			return false;
		}
		$next = as_next_scheduled_action( self::HOOK, array( (int) $order_id, (string) $type, (int) $refund_id ), self::GROUP );
		return is_int( $next ) ? $next : ( true === $next ? time() : false );
	}

	/**
	 * Background job (Action Scheduler).
	 *
	 * @param int    $order_id  Order ID.
	 * @param string $type      invoice or credit_note.
	 * @param int    $refund_id Refund ID.
	 */
	public static function run_job( $order_id, $type = 'invoice', $refund_id = 0 ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || $order instanceof WC_Order_Refund ) {
			return;
		}
		if ( 'credit_note' === $type ) {
			$credits = self::credit_notes( $order );
			if ( isset( $credits[ $refund_id ] ) ) {
				return;
			}
			$refund = wc_get_order( $refund_id );
			$result = $refund ? self::make_credit_note( $order, $refund ) : new WP_Error( 'receiptedit_no_refund', __( 'The refund no longer exists.', 'receiptedit-invoices-for-woocommerce' ) );
		} else {
			if ( self::invoice( $order ) ) {
				return;
			}
			$result = self::make_invoice( $order );
		}
		if ( is_wp_error( $result ) ) {
			self::schedule_retry( $order, $type, (int) $refund_id, $result );
		}
	}

	/**
	 * Re-queues a failed document when the failure can pass (network, busy, limits).
	 *
	 * @param WC_Order $order     Order.
	 * @param string   $type      Type.
	 * @param int      $refund_id Refund ID.
	 * @param WP_Error $error     Error.
	 */
	private static function schedule_retry( $order, $type, $refund_id, WP_Error $error ) {
		$data     = $error->get_error_data();
		$retry    = is_array( $data ) && ! empty( $data['retry'] );
		$stored   = 'credit_note' === $type ? self::credit_errors( $order ) : array();
		$current  = 'credit_note' === $type ? ( isset( $stored[ $refund_id ] ) ? $stored[ $refund_id ] : array() ) : (array) self::invoice_error( $order );
		$attempts = isset( $current['attempts'] ) ? (int) $current['attempts'] : 1;
		if ( ! $retry || $attempts > 8 ) {
			return;
		}
		$backoff = array( 60, 300, 900, 3600, 10800, 21600, 43200, 86400 );
		$delay   = max( isset( $data['retry_after'] ) ? (int) $data['retry_after'] : 0, $backoff[ min( $attempts - 1, 7 ) ] );
		if ( 'RATE_LIMITED' === $error->get_error_code() ) {
			// Ten documents a minute per shop: spread the queue out a little.
			$delay = max( 60, isset( $data['retry_after'] ) ? (int) $data['retry_after'] : 60 ) + wp_rand( 0, 30 );
		}
		self::queue( $order->get_id(), $type, $refund_id, $delay );
		$current['next_retry'] = time() + $delay;
		if ( 'credit_note' === $type ) {
			$stored[ $refund_id ] = $current;
			$order->update_meta_data( self::META_CREDIT_ERROR, $stored );
		} else {
			$order->update_meta_data( self::META_ERROR, $current );
		}
		$order->save_meta_data();
	}

	// ---------- Locks ----------

	/**
	 * Takes a short lock so two requests never make the same document twice.
	 *
	 * @param string $name Lock name.
	 * @return bool
	 */
	private static function lock( $name ) {
		$option = 'receiptedit_lock_' . $name;
		if ( add_option( $option, time(), '', false ) ) {
			return true;
		}
		$since = (int) get_option( $option, 0 );
		if ( time() - $since > 180 ) {
			update_option( $option, time(), false );
			return true;
		}
		return false;
	}

	/**
	 * Releases a lock.
	 *
	 * @param string $name Lock name.
	 */
	private static function unlock( $name ) {
		delete_option( 'receiptedit_lock_' . $name );
	}

	// ---------- Totals check ----------

	/**
	 * Compares ReceiptEdit's totals with WooCommerce's.
	 *
	 * @param array $built  Mapper result.
	 * @param array $totals Totals answer.
	 * @return array { ok, total_ok, tax_ok, api_total, api_tax }
	 */
	private static function compare( array $built, array $totals ) {
		$tolerance = 0.5 / pow( 10, $built['digits'] );
		$api_total = isset( $totals['totals']['total'] ) ? (float) $totals['totals']['total'] : null;
		$api_tax   = isset( $totals['totals']['tax'] ) ? (float) $totals['totals']['tax'] : null;
		$total_ok  = null !== $api_total && abs( $api_total - $built['expected']['total'] ) < $tolerance;
		$tax_ok    = null !== $api_tax && abs( $api_tax - $built['expected']['tax'] ) < $tolerance;
		if ( $tax_ok && ! empty( $built['expected']['rates'] ) && ! empty( $totals['totals']['taxes'] ) ) {
			$by_rate = array();
			foreach ( $totals['totals']['taxes'] as $line ) {
				$key             = (string) round( (float) $line['rate'], 4 );
				$by_rate[ $key ] = ( isset( $by_rate[ $key ] ) ? $by_rate[ $key ] : 0 ) + (float) $line['amount'];
			}
			foreach ( $built['expected']['rates'] as $rate => $amount ) {
				$found = isset( $by_rate[ $rate ] ) ? $by_rate[ $rate ] : 0.0;
				if ( abs( $found - round( $amount, $built['digits'] ) ) >= $tolerance ) {
					$tax_ok = false;
				}
			}
		}
		return array(
			'ok'        => $total_ok && $tax_ok,
			'total_ok'  => $total_ok,
			'tax_ok'    => $tax_ok,
			'api_total' => $api_total,
			'api_tax'   => $api_tax,
		);
	}

	/**
	 * Checks a request with the free totals endpoint and fixes what can be fixed: an unknown
	 * locale is dropped, a tax-included rounding gap is retried with net prices, and a remaining
	 * cent gap gets a visible rounding line so the printed total equals the order total.
	 *
	 * @param array    $built   Mapper result.
	 * @param callable $rebuild Returns a new mapper result with net prices.
	 * @return array|WP_Error { built, check }
	 */
	private static function checked( array $built, $rebuild ) {
		$totals = ReceiptEdit_Api::totals( $built['kind'], $built['body'] );
		if ( is_wp_error( $totals ) ) {
			$data = $totals->get_error_data();
			if ( is_array( $data ) && isset( $data['field'] ) && 'locale' === $data['field'] ) {
				unset( $built['body']['locale'] );
				$totals = ReceiptEdit_Api::totals( $built['kind'], $built['body'] );
			}
			if ( is_wp_error( $totals ) ) {
				return $totals;
			}
		}
		$result = self::compare( $built, $totals );
		if ( ! $result['ok'] && $built['gross'] && is_callable( $rebuild ) ) {
			$net = call_user_func( $rebuild );
			if ( isset( $built['body']['locale'] ) === false ) {
				unset( $net['body']['locale'] );
			}
			$net_totals = ReceiptEdit_Api::totals( $net['kind'], $net['body'] );
			if ( ! is_wp_error( $net_totals ) ) {
				$net_result = self::compare( $net, $net_totals );
				if ( $net_result['ok'] || ( $net_result['tax_ok'] && ! $result['tax_ok'] ) ) {
					$built  = $net;
					$result = $net_result;
				}
			}
		}
		$message = '';
		if ( ! $result['ok'] ) {
			$language = isset( $built['body']['language'] ) ? $built['body']['language'] : 'en';
			$currency = isset( $built['body']['currency'] ) ? $built['body']['currency'] : '';
			if ( ! $result['total_ok'] && null !== $result['api_total'] ) {
				$gap = round( $built['expected']['total'] - $result['api_total'], $built['digits'] );
				if ( abs( $gap ) > 0 && abs( $gap ) <= 1 ) {
					$line = array(
						'description' => ReceiptEdit_Labels::get( $language, 'rounding' ),
						'quantity'    => 1,
						'unit_price'  => $gap,
					);
					if ( isset( $built['body']['taxes'] ) ) {
						$line['taxable'] = false;
					}
					$built['body']['items'][] = $line;
					$again                    = ReceiptEdit_Api::totals( $built['kind'], $built['body'] );
					if ( ! is_wp_error( $again ) ) {
						$result = self::compare( $built, $again );
					}
				}
			}
			$message = sprintf(
				/* translators: 1: ReceiptEdit total, 2: WooCommerce total, 3: ReceiptEdit tax, 4: WooCommerce tax */
				__( 'ReceiptEdit worked out total %1$s and tax %3$s; WooCommerce has total %2$s and tax %4$s. WooCommerce rounds tax on each line, ReceiptEdit rounds it once per tax rate. A rounding line was added where needed so the printed total matches the order.', 'receiptedit-invoices-for-woocommerce' ) . ( 'yes' !== get_option( 'woocommerce_tax_round_at_subtotal' ) ? ' ' . __( 'To match exactly, turn on "Round tax at subtotal level" in WooCommerce > Settings > Tax.', 'receiptedit-invoices-for-woocommerce' ) : '' ),
				null === $result['api_total'] ? '?' : $result['api_total'] . ' ' . $currency,
				$built['expected']['total'] . ' ' . $currency,
				null === $result['api_tax'] ? '?' : $result['api_tax'],
				$built['expected']['tax']
			);
			self::log( 'warning', 'Totals differ: ' . $message );
		}
		return array(
			'built' => $built,
			'check' => array(
				'ok'       => $result['total_ok'] && $result['tax_ok'],
				'total_ok' => $result['total_ok'],
				'message'  => $message,
			),
		);
	}

	// ---------- Making documents ----------

	/**
	 * Key so a retried request returns the same document instead of a second one.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $type  Type.
	 * @param array    $body  Request.
	 * @return string
	 */
	private static function idempotency_key( $order, $type, array $body ) {
		return 'wc-' . substr( hash( 'sha256', home_url() . '|' . $order->get_id() . '|' . $type . '|' . wp_json_encode( $body ) ), 0, 56 );
	}

	/**
	 * Remembers a network failure for a few minutes, so emails do not wait on a server that is down.
	 *
	 * @param mixed $result Result.
	 */
	private static function note_outage( $result ) {
		if ( is_wp_error( $result ) && 'receiptedit_network' === $result->get_error_code() ) {
			set_transient( self::DOWN_FLAG, 1, 5 * MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Saves made files.
	 *
	 * @param array  $made Create answer.
	 * @param string $hint File name start.
	 * @return array|WP_Error role => file name.
	 */
	private static function store_files( array $made, $hint ) {
		$files = array();
		foreach ( $made['files'] as $file ) {
			$name = ReceiptEdit_Storage::save( $file['bytes'], $hint, $file['ext'] );
			if ( is_wp_error( $name ) ) {
				return $name;
			}
			$files[ $file['role'] ] = $name;
		}
		return $files;
	}

	/**
	 * Seller to send on plain documents, or null to let ReceiptEdit use the business profile.
	 * Without a profile the shop's own details are used; an address or VAT ID missing from the
	 * profile is taken from the WooCommerce store address and the plugin settings.
	 *
	 * @return array|null
	 */
	private static function plain_seller() {
		$profile = ReceiptEdit_Connection::profile_seller();
		if ( ! $profile ) {
			return ReceiptEdit_Einvoice::seller();
		}
		// Fill what the profile lacks (address, VAT ID) from the shop settings.
		$no_address = empty( $profile['address'] ) && empty( $profile['street'] );
		$no_vat     = empty( $profile['tax_id'] ) && '' !== ReceiptEdit_Settings::get( 'seller_vat_id' );
		return ( $no_address || $no_vat ) ? ReceiptEdit_Einvoice::seller() : null;
	}

	/**
	 * Makes (or remakes) the invoice of an order.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $args  regenerate (bool).
	 * @return array|WP_Error Invoice record.
	 */
	public static function make_invoice( $order, array $args = array() ) {
		$lock = 'invoice_' . $order->get_id();
		if ( ! self::lock( $lock ) ) {
			return new WP_Error(
				'receiptedit_busy',
				__( 'This invoice is being made right now.', 'receiptedit-invoices-for-woocommerce' ),
				array(
					'retry'       => true,
					'retry_after' => 60,
				)
			);
		}
		try {
			$result = self::make_invoice_locked( $order, $args );
		} catch ( Throwable $e ) {
			self::log( 'error', 'Invoice for order ' . $order->get_id() . ' failed: ' . $e->getMessage() );
			$result = new WP_Error( 'receiptedit_internal', __( 'Something went wrong while making the invoice. See WooCommerce > Status > Logs.', 'receiptedit-invoices-for-woocommerce' ), array( 'retry' => false ) );
		}
		self::unlock( $lock );
		self::note_outage( $result );
		if ( is_wp_error( $result ) ) {
			$old = self::invoice_error( $order );
			$order->update_meta_data(
				self::META_ERROR,
				array(
					'code'     => $result->get_error_code(),
					'message'  => $result->get_error_message(),
					'time'     => time(),
					'attempts' => ( $old && isset( $old['attempts'] ) ? (int) $old['attempts'] : 0 ) + 1,
				)
			);
			$order->save_meta_data();
			self::log( 'error', 'Invoice for order ' . $order->get_id() . ': ' . $result->get_error_code() . ' ' . $result->get_error_message() );
		}
		return $result;
	}

	/**
	 * Makes the invoice (lock held).
	 *
	 * @param WC_Order $order Order.
	 * @param array    $args  Arguments.
	 * @return array|WP_Error
	 */
	private static function make_invoice_locked( $order, array $args ) {
		if ( ! ReceiptEdit_Connection::is_connected() ) {
			return new WP_Error( 'receiptedit_not_connected', __( 'Connect your ReceiptEdit account first (WooCommerce > ReceiptEdit).', 'receiptedit-invoices-for-woocommerce' ) );
		}
		$order    = wc_get_order( $order->get_id() );
		$old      = self::invoice( $order );
		$settings = ReceiptEdit_Settings::all();
		if ( $old && empty( $args['regenerate'] ) ) {
			return $old;
		}
		if ( $old ) {
			$number = $old['number'];
			$date   = $old['date'];
		} else {
			$number = 'receiptedit' === $settings['numbering'] ? 'auto' : $settings['invoice_prefix'] . $order->get_order_number();
			$date   = ( 'order' === $settings['invoice_date'] && $order->get_date_created() ) ? $order->get_date_created()->date( 'Y-m-d' ) : current_time( 'Y-m-d' );
		}
		$format   = ReceiptEdit_Einvoice::format( $order );
		$einvoice = null;
		if ( '' !== $format ) {
			$problems = ReceiptEdit_Einvoice::missing( $order, $format );
			if ( $problems ) {
				$einvoice = array(
					'format'  => $format,
					'status'  => 'blocked',
					'message' => implode( ' ', $problems ),
				);
				$format   = '';
			}
		}
		$make_args = array(
			'number'    => $number,
			'date'      => $date,
			'einvoice'  => $format,
			'document'  => $settings['paid_document'],
			'force_net' => '' !== $format,
		);
		$build     = function ( $net ) use ( $order, $make_args, $format ) {
			$built = ReceiptEdit_Mapper::invoice( $order, array_merge( $make_args, array( 'force_net' => $net || '' !== $format ) ) );
			if ( '' !== $format ) {
				$built = ReceiptEdit_Einvoice::apply( $built, $order, $format );
			} else {
				$seller = self::plain_seller();
				if ( $seller ) {
					$built['body']['seller']         = $seller;
					$built['body']['use_saved_logo'] = true;
				}
			}
			return $built;
		};
		$built     = $build( false );
		$checked   = self::checked(
			$built,
			function () use ( $build ) {
				return $build( true );
			}
		);
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		$built = $checked['built'];
		$made  = ReceiptEdit_Api::create( $built['kind'], $built['body'], self::idempotency_key( $order, 'invoice', $built['body'] ) );
		if ( is_wp_error( $made ) && '' !== $format && in_array( $made->get_error_code(), array( 'EINVOICE_INPUT', 'EINVOICE_RULES_FAILED', 'EINVOICE_FAILED', 'INVALID_INPUT' ), true ) ) {
			// The e-invoice could not be made: record why and make the readable PDF invoice instead.
			$einvoice = array(
				'format'  => $format,
				'status'  => 'failed',
				'message' => $made->get_error_message(),
			);
			$format   = '';
			$plain    = ReceiptEdit_Mapper::invoice( $order, $make_args );
			$seller   = self::plain_seller();
			if ( $seller ) {
				$plain['body']['seller']         = $seller;
				$plain['body']['use_saved_logo'] = true;
			}
			$rechecked = self::checked( $plain, null );
			if ( is_wp_error( $rechecked ) ) {
				return $rechecked;
			}
			$checked = $rechecked;
			$built   = $rechecked['built'];
			$made    = ReceiptEdit_Api::create( $built['kind'], $built['body'], self::idempotency_key( $order, 'invoice', $built['body'] ) );
		}
		if ( is_wp_error( $made ) ) {
			return $made;
		}
		$number = '' !== $made['number'] ? $made['number'] : $built['body']['number'];
		$files  = self::store_files( $made, ( 'receipt' === $built['kind'] ? 'receipt-' : 'invoice-' ) . $number );
		if ( is_wp_error( $files ) ) {
			return $files;
		}
		if ( '' !== $format ) {
			$einvoice = array(
				'format'   => $format,
				'status'   => 'made',
				'standard' => isset( $made['einvoice']['standard'] ) ? sanitize_text_field( $made['einvoice']['standard'] ) : ReceiptEdit_Einvoice::name( $format ),
				'valid'    => ! empty( $made['einvoice']['valid'] ),
			);
			$main     = ReceiptEdit_Einvoice::is_xml( $format ) ? $made['files'][0]['bytes'] : $made['files'][0]['bytes'];
			$report   = ReceiptEdit_Api::validate_einvoice( $main );
			if ( ! is_wp_error( $report ) ) {
				$einvoice['report'] = self::short_report( $report );
				$einvoice['valid']  = ! empty( $report['valid'] );
			} else {
				$einvoice['report_error'] = $report->get_error_message();
			}
		}
		if ( $old ) {
			foreach ( $old['files'] as $file ) {
				ReceiptEdit_Storage::delete( $file );
			}
		}
		$tolerance = 0.5 / pow( 10, $built['digits'] );
		$check     = $checked['check'];
		if ( null !== $made['total'] && abs( $made['total'] - $built['expected']['total'] ) >= $tolerance ) {
			$check['ok']       = false;
			$check['total_ok'] = false;
			/* translators: 1: total on the document, 2: order total */
			$check['message'] = sprintf( __( 'The document total %1$s differs from the order total %2$s.', 'receiptedit-invoices-for-woocommerce' ), $made['total'], $built['expected']['total'] );
		}
		$record = array(
			'document_id' => $made['document_id'],
			'number'      => $number,
			'date'        => $built['body']['date'],
			'kind'        => $built['kind'],
			'files'       => $files,
			'total'       => $made['total'],
			'currency'    => '' !== $made['currency'] ? $made['currency'] : $order->get_currency(),
			'tax'         => $built['expected']['tax'],
			'created'     => time(),
			'check'       => $check,
			'einvoice'    => $einvoice,
			'remaining'   => $made['remaining'],
		);
		$order->update_meta_data( self::META_INVOICE, $record );
		$order->delete_meta_data( self::META_ERROR );
		$order->save_meta_data();
		/* translators: 1: document number, 2: e-invoice format note */
		$order->add_order_note( sprintf( __( 'ReceiptEdit %1$s %2$s made%3$s.', 'receiptedit-invoices-for-woocommerce' ), 'receipt' === $built['kind'] ? __( 'receipt', 'receiptedit-invoices-for-woocommerce' ) : __( 'invoice', 'receiptedit-invoices-for-woocommerce' ), $number, $einvoice && 'made' === $einvoice['status'] ? ' (' . ReceiptEdit_Einvoice::name( $einvoice['format'] ) . ')' : '' ) );
		self::log( 'info', 'Invoice ' . $number . ' made for order ' . $order->get_id() . ( $check['ok'] ? ', totals match' : ', totals differ' ) );
		return $record;
	}

	/**
	 * The parts of a validation report worth keeping.
	 *
	 * @param array $report Report.
	 * @return array
	 */
	public static function short_report( array $report ) {
		$pick = function ( $issues ) {
			$out = array();
			foreach ( array_slice( is_array( $issues ) ? $issues : array(), 0, 10 ) as $issue ) {
				$out[] = sanitize_text_field( trim( ( isset( $issue['rule'] ) ? $issue['rule'] . ': ' : '' ) . ( isset( $issue['message'] ) ? $issue['message'] : '' ) ) );
			}
			return $out;
		};
		return array(
			'valid'    => ! empty( $report['valid'] ),
			'format'   => isset( $report['format'] ) ? sanitize_text_field( $report['format'] ) : '',
			'checks'   => self::check_names( isset( $report['checked'] ) ? $report['checked'] : ( isset( $report['checks'] ) ? $report['checks'] : array() ) ),
			'errors'   => $pick( isset( $report['errors'] ) ? $report['errors'] : array() ),
			'warnings' => $pick( isset( $report['warnings'] ) ? $report['warnings'] : array() ),
			'rules'    => isset( $report['rules'] ) ? sanitize_text_field( $report['rules'] ) : '',
			'time'     => time(),
		);
	}

	/**
	 * Names of the rule sets the validator ran, with pass or fail.
	 *
	 * @param mixed $checks Validator checks (strings or { check, passed }).
	 * @return string[]
	 */
	private static function check_names( $checks ) {
		$out = array();
		foreach ( array_slice( is_array( $checks ) ? $checks : array(), 0, 10 ) as $check ) {
			if ( is_array( $check ) ) {
				$name = isset( $check['check'] ) ? (string) $check['check'] : ( isset( $check['name'] ) ? (string) $check['name'] : '' );
				if ( '' !== $name ) {
					$out[] = sanitize_text_field( $name . ( isset( $check['passed'] ) ? ( $check['passed'] ? ': passed' : ': failed' ) : '' ) );
				}
			} elseif ( is_string( $check ) && '' !== $check ) {
				$out[] = sanitize_text_field( $check );
			}
		}
		return $out;
	}

	/**
	 * Makes the credit note of a refund.
	 *
	 * @param WC_Order        $order  Order.
	 * @param WC_Order_Refund $refund Refund.
	 * @return array|WP_Error
	 */
	public static function make_credit_note( $order, $refund ) {
		$lock = 'credit_' . $refund->get_id();
		if ( ! self::lock( $lock ) ) {
			return new WP_Error(
				'receiptedit_busy',
				__( 'This credit note is being made right now.', 'receiptedit-invoices-for-woocommerce' ),
				array(
					'retry'       => true,
					'retry_after' => 60,
				)
			);
		}
		try {
			$result = self::make_credit_note_locked( $order, $refund );
		} catch ( Throwable $e ) {
			self::log( 'error', 'Credit note for refund ' . $refund->get_id() . ' failed: ' . $e->getMessage() );
			$result = new WP_Error( 'receiptedit_internal', __( 'Something went wrong while making the credit note. See WooCommerce > Status > Logs.', 'receiptedit-invoices-for-woocommerce' ) );
		}
		self::unlock( $lock );
		self::note_outage( $result );
		if ( is_wp_error( $result ) ) {
			$order  = wc_get_order( $order->get_id() );
			$errors = self::credit_errors( $order );
			$old    = isset( $errors[ $refund->get_id() ] ) ? $errors[ $refund->get_id() ] : array();

			$errors[ $refund->get_id() ] = array(
				'code'     => $result->get_error_code(),
				'message'  => $result->get_error_message(),
				'time'     => time(),
				'attempts' => ( isset( $old['attempts'] ) ? (int) $old['attempts'] : 0 ) + 1,
			);
			$order->update_meta_data( self::META_CREDIT_ERROR, $errors );
			$order->save_meta_data();
			self::log( 'error', 'Credit note for refund ' . $refund->get_id() . ': ' . $result->get_error_code() . ' ' . $result->get_error_message() );
		}
		return $result;
	}

	/**
	 * Makes the credit note (lock held).
	 *
	 * @param WC_Order        $order  Order.
	 * @param WC_Order_Refund $refund Refund.
	 * @return array|WP_Error
	 */
	private static function make_credit_note_locked( $order, $refund ) {
		if ( ! ReceiptEdit_Connection::is_connected() ) {
			return new WP_Error( 'receiptedit_not_connected', __( 'Connect your ReceiptEdit account first (WooCommerce > ReceiptEdit).', 'receiptedit-invoices-for-woocommerce' ) );
		}
		$order   = wc_get_order( $order->get_id() );
		$credits = self::credit_notes( $order );
		if ( isset( $credits[ $refund->get_id() ] ) ) {
			return $credits[ $refund->get_id() ];
		}
		$invoice  = self::invoice( $order );
		$settings = ReceiptEdit_Settings::all();
		$index    = count( $credits ) + 1;
		$number   = 'receiptedit' === $settings['numbering'] ? 'auto' : $settings['credit_prefix'] . $order->get_order_number() . ( $index > 1 ? '-' . $index : '' );
		$date     = $refund->get_date_created() ? $refund->get_date_created()->date( 'Y-m-d' ) : current_time( 'Y-m-d' );
		$args     = array(
			'number'         => $number,
			'date'           => $date,
			'invoice_number' => $invoice ? $invoice['number'] : '',
		);
		$seller   = self::plain_seller();
		$build    = function ( $net ) use ( $order, $refund, $args, $seller ) {
			$built = ReceiptEdit_Mapper::credit_note( $order, $refund, array_merge( $args, array( 'force_net' => $net ) ) );
			if ( $seller ) {
				$built['body']['seller']         = $seller;
				$built['body']['use_saved_logo'] = true;
			}
			return $built;
		};
		$checked  = self::checked(
			$build( false ),
			function () use ( $build ) {
				return $build( true );
			}
		);
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		$built = $checked['built'];
		$made  = ReceiptEdit_Api::create( 'invoice', $built['body'], self::idempotency_key( $order, 'credit_' . $refund->get_id(), $built['body'] ) );
		if ( is_wp_error( $made ) ) {
			return $made;
		}
		$number = '' !== $made['number'] ? $made['number'] : $number;
		$files  = self::store_files( $made, 'credit-note-' . $number );
		if ( is_wp_error( $files ) ) {
			return $files;
		}
		$record  = array(
			'document_id' => $made['document_id'],
			'number'      => $number,
			'date'        => $date,
			'files'       => $files,
			'total'       => $made['total'],
			'currency'    => $order->get_currency(),
			'tax'         => $built['expected']['tax'],
			'created'     => time(),
			'check'       => $checked['check'],
			'refund'      => $refund->get_id(),
		);
		$order   = wc_get_order( $order->get_id() );
		$credits = self::credit_notes( $order );
		$errors  = self::credit_errors( $order );

		$credits[ $refund->get_id() ] = $record;
		unset( $errors[ $refund->get_id() ] );
		$order->update_meta_data( self::META_CREDITS, $credits );
		$order->update_meta_data( self::META_CREDIT_ERROR, $errors );
		$order->save_meta_data();
		/* translators: 1: credit note number, 2: refund amount */
		$order->add_order_note( sprintf( __( 'ReceiptEdit credit note %1$s made for the refund of %2$s.', 'receiptedit-invoices-for-woocommerce' ), $number, wp_strip_all_tags( wc_price( abs( (float) $refund->get_amount() ), array( 'currency' => $order->get_currency() ) ) ) ) );
		return $record;
	}

	/**
	 * Makes the packing slip (once; later downloads reuse the file).
	 *
	 * @param WC_Order $order Order.
	 * @return array|WP_Error
	 */
	public static function make_packing_slip( $order ) {
		$old = self::packing_slip( $order );
		if ( $old && ReceiptEdit_Storage::path( $old['files']['pdf'] ) ) {
			return $old;
		}
		if ( ! ReceiptEdit_Connection::is_connected() ) {
			return new WP_Error( 'receiptedit_not_connected', __( 'Connect your ReceiptEdit account first (WooCommerce > ReceiptEdit).', 'receiptedit-invoices-for-woocommerce' ) );
		}
		$settings = ReceiptEdit_Settings::all();
		$number   = 'receiptedit' === $settings['numbering'] ? 'auto' : 'PS-' . $order->get_order_number();
		$built    = ReceiptEdit_Mapper::packing_slip(
			$order,
			array(
				'number' => $old ? $old['number'] : $number,
				'date'   => current_time( 'Y-m-d' ),
			)
		);
		$seller   = self::plain_seller();
		if ( $seller ) {
			$built['body']['seller']         = $seller;
			$built['body']['use_saved_logo'] = true;
		}
		$made = ReceiptEdit_Api::create( 'invoice', $built['body'], self::idempotency_key( $order, 'packing', $built['body'] ) );
		if ( is_wp_error( $made ) && 'locale' === ( is_array( $made->get_error_data() ) && isset( $made->get_error_data()['field'] ) ? $made->get_error_data()['field'] : '' ) ) {
			unset( $built['body']['locale'] );
			$made = ReceiptEdit_Api::create( 'invoice', $built['body'], self::idempotency_key( $order, 'packing', $built['body'] ) );
		}
		self::note_outage( $made );
		if ( is_wp_error( $made ) ) {
			return $made;
		}
		$number = '' !== $made['number'] ? $made['number'] : $built['body']['number'];
		$files  = self::store_files( $made, 'packing-slip-' . $number );
		if ( is_wp_error( $files ) ) {
			return $files;
		}
		$record = array(
			'document_id' => $made['document_id'],
			'number'      => $number,
			'files'       => $files,
			'created'     => time(),
		);
		$order->update_meta_data( self::META_PACKING, $record );
		$order->save_meta_data();
		return $record;
	}

	/**
	 * File contents of a stored document, fetched again from ReceiptEdit when the local copy is gone.
	 *
	 * @param array  $record Record.
	 * @param string $role   pdf or xml.
	 * @return string|WP_Error
	 */
	public static function file( array $record, $role = 'pdf' ) {
		$name  = isset( $record['files'][ $role ] ) ? $record['files'][ $role ] : '';
		$bytes = '' !== $name ? ReceiptEdit_Storage::read( $name ) : false;
		if ( is_string( $bytes ) && '' !== $bytes ) {
			return $bytes;
		}
		$is_main = 'xml' === $role || empty( $record['files']['xml'] );
		if ( ! $is_main || empty( $record['document_id'] ) ) {
			return new WP_Error( 'receiptedit_file_missing', __( 'The file is missing. Use Regenerate to make it again.', 'receiptedit-invoices-for-woocommerce' ) );
		}
		$bytes = ReceiptEdit_Api::document_file( $record['document_id'] );
		if ( ! is_wp_error( $bytes ) && '' !== $name ) {
			$path = ReceiptEdit_Storage::dir();
			if ( ! is_wp_error( $path ) ) {
				global $wp_filesystem;
				if ( $wp_filesystem && preg_match( '/^[A-Za-z0-9_-]+\.(pdf|xml)$/', $name ) ) {
					$wp_filesystem->put_contents( $path . '/' . $name, $bytes, FS_CHMOD_FILE );
				}
			}
		}
		return $bytes;
	}

	/**
	 * Download name of a document.
	 *
	 * @param array  $record Record.
	 * @param string $type   invoice, credit_note or packing_slip.
	 * @param string $role   pdf or xml.
	 * @return string
	 */
	public static function download_name( array $record, $type, $role = 'pdf' ) {
		$start = array(
			'invoice'      => isset( $record['kind'] ) && 'receipt' === $record['kind'] ? 'Receipt' : 'Invoice',
			'credit_note'  => 'Credit-note',
			'packing_slip' => 'Packing-slip',
		);
		$base  = ( isset( $start[ $type ] ) ? $start[ $type ] : 'Document' ) . '-' . preg_replace( '/[^A-Za-z0-9_-]+/', '-', (string) $record['number'] );
		return $base . ( 'xml' === $role ? '.xml' : '.pdf' );
	}

	// ---------- Hooks ----------

	/**
	 * Order status changed: queue the invoice when the order reaches a chosen status.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $from     Old status.
	 * @param string $to       New status.
	 */
	public static function on_status( $order_id, $from, $to ) {
		try {
			if ( ! ReceiptEdit_Settings::on( 'auto_create' ) || ! in_array( $to, (array) ReceiptEdit_Settings::get( 'statuses' ), true ) || ! ReceiptEdit_Connection::is_connected() ) {
				return;
			}
			$order = wc_get_order( $order_id );
			if ( $order && ! self::invoice( $order ) ) {
				self::queue( $order_id, 'invoice' );
			}
		} catch ( Throwable $e ) {
			self::log( 'error', 'Could not queue the invoice of order ' . $order_id . ': ' . $e->getMessage() );
		}
	}

	/**
	 * Refund made: queue the credit note when the order has an invoice.
	 *
	 * @param int $order_id  Order ID.
	 * @param int $refund_id Refund ID.
	 */
	public static function on_refund( $order_id, $refund_id ) {
		try {
			if ( ! ReceiptEdit_Settings::on( 'credit_notes' ) || ! ReceiptEdit_Connection::is_connected() ) {
				return;
			}
			$order = wc_get_order( $order_id );
			if ( $order && self::invoice( $order ) ) {
				self::queue( $order_id, 'credit_note', $refund_id );
			}
		} catch ( Throwable $e ) {
			self::log( 'error', 'Could not queue the credit note of refund ' . $refund_id . ': ' . $e->getMessage() );
		}
	}

	/**
	 * Adds invoices to the chosen WooCommerce emails. Makes the invoice on the spot when it is not
	 * there yet; if that fails the email goes out without it and the invoice is queued.
	 *
	 * @param array  $attachments Files.
	 * @param string $email_id    Email ID.
	 * @param mixed  $order       Order (or other object).
	 * @param mixed  $email       The WC_Email object, when given.
	 * @return array
	 */
	public static function attach( $attachments, $email_id, $order, $email = null ) {
		try {
			if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
				return $attachments;
			}
			$attachments = is_array( $attachments ) ? $attachments : array();
			if ( in_array( $email_id, (array) ReceiptEdit_Settings::get( 'attach_emails' ), true ) ) {
				$record = self::invoice( $order );
				if ( ! $record && ReceiptEdit_Connection::is_connected() && ! get_transient( self::DOWN_FLAG ) && ! $order->has_status( array( 'pending', 'failed', 'cancelled', 'checkout-draft' ) ) ) {
					$made = self::make_invoice( $order );
					if ( is_wp_error( $made ) ) {
						self::schedule_retry( $order, 'invoice', 0, $made );
					} else {
						$record = $made;
					}
				}
				if ( $record ) {
					foreach ( array( 'pdf', 'xml' ) as $role ) {
						if ( ! empty( $record['files'][ $role ] ) ) {
							self::file( $record, $role );
							$path = ReceiptEdit_Storage::path( $record['files'][ $role ] );
							if ( $path ) {
								$attachments[] = $path;
							}
						}
					}
				}
			}
			if ( in_array( $email_id, array( 'customer_refunded_order', 'customer_partially_refunded_order' ), true ) && ReceiptEdit_Settings::on( 'attach_credit_notes' ) && ReceiptEdit_Settings::on( 'credit_notes' ) ) {
				// The refund this email is about (the email knows it); else the newest refund, read fresh.
				$refund = ( is_object( $email ) && isset( $email->refund ) && $email->refund instanceof WC_Order_Refund ) ? $email->refund : null;
				if ( ! $refund ) {
					$refunds = wc_get_orders(
						array(
							'type'    => 'shop_order_refund',
							'parent'  => $order->get_id(),
							'limit'   => 1,
							'orderby' => 'ID',
							'order'   => 'DESC',
						)
					);
					$refund  = $refunds ? reset( $refunds ) : null;
				}
				if ( $refund ) {
					$credits = self::credit_notes( $order );
					$record  = isset( $credits[ $refund->get_id() ] ) ? $credits[ $refund->get_id() ] : null;
					if ( ! $record && self::invoice( $order ) && ReceiptEdit_Connection::is_connected() && ! get_transient( self::DOWN_FLAG ) ) {
						$made   = self::make_credit_note( $order, $refund );
						$record = is_wp_error( $made ) ? null : $made;
					}
					$path = $record ? ReceiptEdit_Storage::path( $record['files']['pdf'] ) : '';
					if ( $path ) {
						$attachments[] = $path;
					}
				}
			}
		} catch ( Throwable $e ) {
			self::log( 'error', 'Attaching the invoice failed: ' . $e->getMessage() );
		}
		return $attachments;
	}
}
