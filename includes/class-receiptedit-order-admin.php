<?php
/**
 * Order screens: the ReceiptEdit box on each order, bulk actions and the Invoice column.
 *
 * @package ReceiptEdit_Invoices
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order admin.
 */
class ReceiptEdit_Order_Admin {

	/**
	 * WooCommerce capability for working with orders.
	 */
	const ORDER_CAP = 'edit_shop_orders';

	/**
	 * Hooks (both order storage screens: HPOS and the classic posts screen).
	 */
	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_box' ) );
		add_action( 'admin_post_receiptedit_order_action', array( __CLASS__, 'order_action' ) );
		add_action( 'admin_post_receiptedit_download', array( __CLASS__, 'download' ) );
		foreach ( array( 'edit-shop_order', 'woocommerce_page_wc-orders' ) as $screen ) {
			add_filter( 'bulk_actions-' . $screen, array( __CLASS__, 'bulk_actions' ) );
			add_filter( 'handle_bulk_actions-' . $screen, array( __CLASS__, 'handle_bulk' ), 10, 3 );
		}
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_action( 'admin_notices', array( __CLASS__, 'bulk_notice' ) );
	}

	/**
	 * Adds the box to the order screen.
	 */
	public static function meta_box() {
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		add_meta_box( 'receiptedit-invoices', __( 'ReceiptEdit invoice', 'receiptedit-invoices-for-woocommerce' ), array( __CLASS__, 'render' ), $screen, 'side', 'high' );
	}

	/**
	 * Link to an order action.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $op    Operation.
	 * @param array    $args  Extra arguments.
	 * @return string
	 */
	private static function action_url( $order, $op, array $args = array() ) {
		$url = add_query_arg(
			array_merge(
				array(
					'action'   => 'receiptedit_order_action',
					'op'       => $op,
					'order_id' => $order->get_id(),
				),
				$args
			),
			admin_url( 'admin-post.php' )
		);
		return wp_nonce_url( $url, 'receiptedit_order_' . $order->get_id() );
	}

	/**
	 * Admin download link.
	 *
	 * @param WC_Order $order     Order.
	 * @param string   $doc       invoice, credit_note or packing_slip.
	 * @param string   $role      pdf or xml.
	 * @param int      $refund_id Refund ID.
	 * @return string
	 */
	public static function download_url( $order, $doc, $role = 'pdf', $refund_id = 0 ) {
		$url = add_query_arg(
			array(
				'action'   => 'receiptedit_download',
				'order_id' => $order->get_id(),
				'doc'      => $doc,
				'role'     => $role,
				'refund'   => (int) $refund_id,
			),
			admin_url( 'admin-post.php' )
		);
		return wp_nonce_url( $url, 'receiptedit_download_' . $order->get_id() );
	}

	/**
	 * Box contents.
	 *
	 * @param WP_Post|WC_Order $post_or_order Post (classic screen) or order (HPOS).
	 */
	public static function render( $post_or_order ) {
		$order = ( $post_or_order instanceof WP_Post ) ? wc_get_order( $post_or_order->ID ) : $post_or_order;
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		if ( ! ReceiptEdit_Connection::is_connected() ) {
			echo '<p>' . esc_html__( 'Connect your ReceiptEdit account to make invoices.', 'receiptedit-invoices-for-woocommerce' ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( ReceiptEdit_Admin::url() ) . '">' . esc_html__( 'Connect', 'receiptedit-invoices-for-woocommerce' ) . '</a></p>';
			return;
		}
		$record = ReceiptEdit_Documents::invoice( $order );
		$error  = ReceiptEdit_Documents::invoice_error( $order );
		$queued = ReceiptEdit_Documents::queued( $order->get_id() );

		$warnings = ReceiptEdit_Warnings::for_order( $order );
		if ( $warnings ) {
			echo '<div class="receiptedit-warnings"><strong>' . esc_html__( 'Check before sending', 'receiptedit-invoices-for-woocommerce' ) . '</strong><ul>';
			foreach ( $warnings as $warning ) {
				echo '<li>' . esc_html( $warning ) . '</li>';
			}
			echo '</ul></div>';
		}

		if ( $record ) {
			$kind = isset( $record['kind'] ) && 'receipt' === $record['kind'] ? __( 'Receipt', 'receiptedit-invoices-for-woocommerce' ) : __( 'Invoice', 'receiptedit-invoices-for-woocommerce' );
			echo '<p class="receiptedit-doc"><strong>' . esc_html( $kind . ' ' . $record['number'] ) . '</strong><br>';
			echo esc_html( isset( $record['date'] ) ? $record['date'] : '' );
			if ( isset( $record['total'] ) && null !== $record['total'] ) {
				echo ' &middot; ' . wp_kses_post( wc_price( $record['total'], array( 'currency' => $record['currency'] ) ) );
			}
			echo '</p>';
			if ( ! empty( $record['check'] ) && empty( $record['check']['ok'] ) && ! empty( $record['check']['message'] ) ) {
				echo '<div class="receiptedit-error"><p>' . esc_html( $record['check']['message'] ) . '</p></div>';
			} elseif ( ! empty( $record['check']['ok'] ) ) {
				echo '<p class="receiptedit-ok">' . esc_html__( 'Totals and taxes match the order.', 'receiptedit-invoices-for-woocommerce' ) . '</p>';
			}
			echo '<p><a class="button button-primary" href="' . esc_url( self::download_url( $order, 'invoice' ) ) . '">' . esc_html__( 'Download PDF', 'receiptedit-invoices-for-woocommerce' ) . '</a> ';
			if ( ! empty( $record['files']['xml'] ) ) {
				echo '<a class="button" href="' . esc_url( self::download_url( $order, 'invoice', 'xml' ) ) . '">' . esc_html__( 'Download XML', 'receiptedit-invoices-for-woocommerce' ) . '</a> ';
			}
			echo '</p>';
			self::render_einvoice( isset( $record['einvoice'] ) ? $record['einvoice'] : null );
			echo '<p><a class="button" href="' . esc_url( self::action_url( $order, 'regenerate' ) ) . '">' . esc_html__( 'Regenerate', 'receiptedit-invoices-for-woocommerce' ) . '</a></p>';
		} else {
			echo '<p>' . esc_html__( 'No invoice yet.', 'receiptedit-invoices-for-woocommerce' ) . '</p>';
			$format = ReceiptEdit_Einvoice::format( $order );
			if ( '' !== $format ) {
				/* translators: %s: e-invoice format */
				echo '<p>' . esc_html( sprintf( __( 'This order gets an e-invoice: %s.', 'receiptedit-invoices-for-woocommerce' ), ReceiptEdit_Einvoice::name( $format ) ) ) . '</p>';
			}
			echo '<p><a class="button button-primary" href="' . esc_url( self::action_url( $order, 'create' ) ) . '">' . esc_html__( 'Create invoice', 'receiptedit-invoices-for-woocommerce' ) . '</a></p>';
		}
		if ( $error ) {
			echo '<div class="receiptedit-error"><p>' . esc_html( $error['message'] ) . '</p>';
			if ( $queued ) {
				/* translators: %s: time */
				echo '<p>' . esc_html( sprintf( __( 'Trying again at %s.', 'receiptedit-invoices-for-woocommerce' ), wp_date( ( $queued - time() < 20 * HOUR_IN_SECONDS ? '' : get_option( 'date_format' ) . ' ' ) . get_option( 'time_format' ), $queued ) ) ) . '</p>';
			}
			echo '</div>';
		} elseif ( ! $record && $queued ) {
			echo '<p>' . esc_html__( 'Queued: the invoice is being made in the background.', 'receiptedit-invoices-for-woocommerce' ) . '</p>';
		}

		$credits = ReceiptEdit_Documents::credit_notes( $order );
		$errors  = ReceiptEdit_Documents::credit_errors( $order );
		if ( $credits || $errors || $order->get_refunds() ) {
			echo '<hr><p><strong>' . esc_html__( 'Credit notes', 'receiptedit-invoices-for-woocommerce' ) . '</strong></p><ul class="receiptedit-list">';
			foreach ( $order->get_refunds() as $refund ) {
				$id = $refund->get_id();
				echo '<li>' . wp_kses_post( wc_price( abs( (float) $refund->get_amount() ), array( 'currency' => $order->get_currency() ) ) ) . ': ';
				if ( isset( $credits[ $id ] ) ) {
					echo '<a href="' . esc_url( self::download_url( $order, 'credit_note', 'pdf', $id ) ) . '">' . esc_html( $credits[ $id ]['number'] ) . '</a>';
					if ( isset( $credits[ $id ]['check'] ) && empty( $credits[ $id ]['check']['ok'] ) && ! empty( $credits[ $id ]['check']['message'] ) ) {
						echo '<br><span class="receiptedit-bad">' . esc_html( $credits[ $id ]['check']['message'] ) . '</span>';
					}
				} else {
					if ( isset( $errors[ $id ] ) ) {
						echo '<span class="receiptedit-bad">' . esc_html( $errors[ $id ]['message'] ) . '</span> ';
					} elseif ( ReceiptEdit_Documents::queued( $order->get_id(), 'credit_note', $id ) ) {
						echo esc_html__( 'queued', 'receiptedit-invoices-for-woocommerce' ) . ' ';
					}
					if ( $record ) {
						echo '<a href="' . esc_url( self::action_url( $order, 'credit_note', array( 'refund' => $id ) ) ) . '">' . esc_html__( 'Create credit note', 'receiptedit-invoices-for-woocommerce' ) . '</a>';
					} else {
						echo esc_html__( 'make the invoice first', 'receiptedit-invoices-for-woocommerce' );
					}
				}
				echo '</li>';
			}
			echo '</ul>';
		}
		echo '<hr><p><a class="button" href="' . esc_url( self::download_url( $order, 'packing_slip' ) ) . '">' . esc_html__( 'Packing slip', 'receiptedit-invoices-for-woocommerce' ) . '</a></p>';
	}

	/**
	 * E-invoice part of the box.
	 *
	 * @param array|null $einvoice E-invoice state.
	 */
	private static function render_einvoice( $einvoice ) {
		if ( ! is_array( $einvoice ) || empty( $einvoice['format'] ) ) {
			return;
		}
		$name = ReceiptEdit_Einvoice::name( $einvoice['format'] );
		echo '<div class="receiptedit-einvoice">';
		if ( 'made' === $einvoice['status'] ) {
			$valid = ! empty( $einvoice['valid'] );
			/* translators: %s: e-invoice format */
			$valid_text = __( 'E-invoice %s: valid', 'receiptedit-invoices-for-woocommerce' );
			/* translators: %s: e-invoice format */
			$invalid_text = __( 'E-invoice %s: not valid', 'receiptedit-invoices-for-woocommerce' );
			echo '<p class="receiptedit-' . ( $valid ? 'ok' : 'bad' ) . '">' . esc_html( sprintf( $valid ? $valid_text : $invalid_text, $name ) ) . '</p>';
			if ( ! empty( $einvoice['report'] ) ) {
				$report = $einvoice['report'];
				if ( ! empty( $report['checks'] ) ) {
					echo '<p class="description">' . esc_html__( 'Checked:', 'receiptedit-invoices-for-woocommerce' ) . ' ' . esc_html( implode( ', ', $report['checks'] ) ) . '</p>';
				}
				foreach ( array_merge( (array) $report['errors'], (array) $report['warnings'] ) as $issue ) {
					echo '<p class="description">' . esc_html( $issue ) . '</p>';
				}
			} elseif ( ! empty( $einvoice['report_error'] ) ) {
				echo '<p class="description">' . esc_html__( 'Made and checked by ReceiptEdit. The second check could not run:', 'receiptedit-invoices-for-woocommerce' ) . ' ' . esc_html( $einvoice['report_error'] ) . '</p>';
			}
		} else {
			/* translators: %s: e-invoice format */
			echo '<p class="receiptedit-bad">' . esc_html( sprintf( __( 'E-invoice %s not made. A PDF invoice was made instead.', 'receiptedit-invoices-for-woocommerce' ), $name ) ) . '</p>';
			echo '<p class="description">' . esc_html( $einvoice['message'] ) . '</p>';
			echo '<p class="description">' . esc_html__( 'Fix this, then click Regenerate.', 'receiptedit-invoices-for-woocommerce' ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Create, regenerate and credit note buttons.
	 */
	public static function order_action() {
		$order_id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0;
		check_admin_referer( 'receiptedit_order_' . $order_id );
		if ( ! current_user_can( self::ORDER_CAP ) && ! current_user_can( ReceiptEdit_Admin::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'receiptedit-invoices-for-woocommerce' ), 403 );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || $order instanceof WC_Order_Refund ) {
			wp_die( esc_html__( 'Order not found.', 'receiptedit-invoices-for-woocommerce' ), 404 );
		}
		$op = isset( $_GET['op'] ) ? sanitize_key( wp_unslash( $_GET['op'] ) ) : '';
		if ( 'credit_note' === $op ) {
			$refund = wc_get_order( isset( $_GET['refund'] ) ? absint( wp_unslash( $_GET['refund'] ) ) : 0 );
			$result = ( $refund instanceof WC_Order_Refund && $refund->get_parent_id() === $order->get_id() ) ? ReceiptEdit_Documents::make_credit_note( $order, $refund ) : new WP_Error( 'receiptedit_no_refund', __( 'Refund not found.', 'receiptedit-invoices-for-woocommerce' ) );
			$done   = __( 'Credit note made.', 'receiptedit-invoices-for-woocommerce' );
		} else {
			$result = ReceiptEdit_Documents::make_invoice( $order, array( 'regenerate' => 'regenerate' === $op ) );
			$done   = __( 'Invoice made.', 'receiptedit-invoices-for-woocommerce' );
		}
		if ( is_wp_error( $result ) ) {
			ReceiptEdit_Admin::flash( 'error', $result->get_error_message() );
		} else {
			ReceiptEdit_Admin::flash( 'success', $done );
		}
		wp_safe_redirect( $order->get_edit_order_url() );
		exit;
	}

	/**
	 * Admin download of an invoice, e-invoice XML, credit note or packing slip.
	 */
	public static function download() {
		$order_id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0;
		check_admin_referer( 'receiptedit_download_' . $order_id );
		if ( ! current_user_can( self::ORDER_CAP ) && ! current_user_can( ReceiptEdit_Admin::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'receiptedit-invoices-for-woocommerce' ), 403 );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || $order instanceof WC_Order_Refund ) {
			wp_die( esc_html__( 'Order not found.', 'receiptedit-invoices-for-woocommerce' ), 404 );
		}
		$doc  = isset( $_GET['doc'] ) ? sanitize_key( wp_unslash( $_GET['doc'] ) ) : 'invoice';
		$role = isset( $_GET['role'] ) ? sanitize_key( wp_unslash( $_GET['role'] ) ) : '';
		$role = 'xml' === $role ? 'xml' : 'pdf';
		if ( 'packing_slip' === $doc ) {
			$record = ReceiptEdit_Documents::make_packing_slip( $order );
		} elseif ( 'credit_note' === $doc ) {
			$credits = ReceiptEdit_Documents::credit_notes( $order );
			$refund  = isset( $_GET['refund'] ) ? absint( wp_unslash( $_GET['refund'] ) ) : 0;
			$record  = isset( $credits[ $refund ] ) ? $credits[ $refund ] : new WP_Error( 'receiptedit_missing', __( 'There is no credit note for this refund yet.', 'receiptedit-invoices-for-woocommerce' ) );
		} else {
			$doc    = 'invoice';
			$record = ReceiptEdit_Documents::invoice( $order );
			$record = $record ? $record : new WP_Error( 'receiptedit_missing', __( 'This order has no invoice yet.', 'receiptedit-invoices-for-woocommerce' ) );
		}
		$bytes = is_wp_error( $record ) ? $record : ReceiptEdit_Documents::file( $record, $role );
		if ( is_wp_error( $bytes ) ) {
			ReceiptEdit_Admin::flash( 'error', $bytes->get_error_message() );
			wp_safe_redirect( $order->get_edit_order_url() );
			exit;
		}
		ReceiptEdit_Storage::send( $bytes, ReceiptEdit_Documents::download_name( $record, $doc, $role ), 'xml' === $role ? 'application/xml' : 'application/pdf' );
	}

	/**
	 * Bulk actions on the orders list.
	 *
	 * @param array $actions Actions.
	 * @return array
	 */
	public static function bulk_actions( $actions ) {
		$actions['receiptedit_create'] = __( 'Create ReceiptEdit invoices', 'receiptedit-invoices-for-woocommerce' );
		$actions['receiptedit_zip']    = __( 'Download ReceiptEdit invoices (ZIP)', 'receiptedit-invoices-for-woocommerce' );
		return $actions;
	}

	/**
	 * Runs a bulk action. WordPress has already checked the list nonce.
	 *
	 * @param string $redirect Return address.
	 * @param string $action   Action.
	 * @param array  $ids      Order IDs.
	 * @return string
	 */
	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( ! in_array( $action, array( 'receiptedit_create', 'receiptedit_zip' ), true ) ) {
			return $redirect;
		}
		if ( ! current_user_can( self::ORDER_CAP ) && ! current_user_can( ReceiptEdit_Admin::CAP ) ) {
			return $redirect;
		}
		$ids = array_map( 'absint', (array) $ids );
		if ( 'receiptedit_zip' === $action ) {
			ReceiptEdit_Admin::send_zip( $ids, 'receiptedit-invoices-' . gmdate( 'Y-m-d' ) . '.zip', $redirect );
		}
		$queued = 0;
		foreach ( $ids as $index => $id ) {
			$order = wc_get_order( $id );
			if ( $order && ! ReceiptEdit_Documents::invoice( $order ) ) {
				// Ten documents a minute per shop: spread big batches over time.
				ReceiptEdit_Documents::queue( $id, 'invoice', 0, (int) floor( $index / 9 ) * 65 );
				++$queued;
			}
		}
		return add_query_arg( 'receiptedit_queued', $queued, $redirect );
	}

	/**
	 * Notice after the bulk action.
	 */
	public static function bulk_notice() {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'edit-shop_order', 'woocommerce_page_wc-orders' ), true ) ) {
			return;
		}
		$count = isset( $_GET['receiptedit_queued'] ) ? absint( wp_unslash( $_GET['receiptedit_queued'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a count shown once on the orders list after the bulk action, nothing is changed.
		if ( ! $count || ( ! current_user_can( self::ORDER_CAP ) && ! current_user_can( ReceiptEdit_Admin::CAP ) ) ) {
			return;
		}
		/* translators: %d: number of orders */
		$text = sprintf( _n( '%d invoice is being made in the background.', '%d invoices are being made in the background.', $count, 'receiptedit-invoices-for-woocommerce' ), $count );
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Adds the Invoice column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public static function columns( $columns ) {
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$out['receiptedit_invoice'] = __( 'Invoice', 'receiptedit-invoices-for-woocommerce' );
			}
		}
		if ( ! isset( $out['receiptedit_invoice'] ) ) {
			$out['receiptedit_invoice'] = __( 'Invoice', 'receiptedit-invoices-for-woocommerce' );
		}
		return $out;
	}

	/**
	 * Invoice column cell.
	 *
	 * @param string       $column Column.
	 * @param int|WC_Order $post_or_order Post ID or order.
	 */
	public static function column( $column, $post_or_order ) {
		if ( 'receiptedit_invoice' !== $column ) {
			return;
		}
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order );
		if ( ! $order ) {
			return;
		}
		$record = ReceiptEdit_Documents::invoice( $order );
		if ( $record ) {
			echo '<a href="' . esc_url( self::download_url( $order, 'invoice' ) ) . '">' . esc_html( $record['number'] ) . '</a>';
			if ( ! empty( $record['einvoice']['status'] ) && 'made' === $record['einvoice']['status'] ) {
				echo ' <span class="receiptedit-tag">' . esc_html( ReceiptEdit_Einvoice::name( $record['einvoice']['format'] ) ) . '</span>';
			}
		} elseif ( ReceiptEdit_Documents::invoice_error( $order ) ) {
			echo '<span class="receiptedit-bad">' . esc_html__( 'Failed', 'receiptedit-invoices-for-woocommerce' ) . '</span>';
		}
	}
}
