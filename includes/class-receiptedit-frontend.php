<?php
/**
 * My Account: the customer's own invoice and credit note downloads.
 *
 * @package ReceiptEdit_Invoices
 */

defined( 'ABSPATH' ) || exit;

/**
 * Customer downloads.
 */
class ReceiptEdit_Frontend {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'woocommerce_my_account_my_orders_actions', array( __CLASS__, 'order_actions' ), 10, 2 );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'order_details' ) );
		add_action( 'template_redirect', array( __CLASS__, 'download' ) );
	}

	/**
	 * Customer download link (works only for the signed-in customer of the order).
	 *
	 * @param WC_Order $order     Order.
	 * @param string   $doc       invoice or credit_note.
	 * @param string   $role      pdf or xml.
	 * @param int      $refund_id Refund ID.
	 * @return string
	 */
	public static function url( $order, $doc = 'invoice', $role = 'pdf', $refund_id = 0 ) {
		$url = add_query_arg(
			array(
				'receiptedit-document' => $order->get_id(),
				'doc'                  => $doc,
				'role'                 => $role,
				'refund'               => (int) $refund_id,
			),
			wc_get_page_permalink( 'myaccount' )
		);
		return wp_nonce_url( $url, 'receiptedit_customer_' . $order->get_id() );
	}

	/**
	 * True when downloads are on and the order belongs to the signed-in customer.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function allowed( $order ) {
		return ReceiptEdit_Settings::on( 'my_account' ) && is_user_logged_in() && $order instanceof WC_Order && ! $order instanceof WC_Order_Refund
			&& $order->get_customer_id() && (int) $order->get_customer_id() === get_current_user_id();
	}

	/**
	 * Adds an Invoice button to My Account > Orders.
	 *
	 * @param array    $actions Actions.
	 * @param WC_Order $order   Order.
	 * @return array
	 */
	public static function order_actions( $actions, $order ) {
		if ( self::allowed( $order ) ) {
			$record = ReceiptEdit_Documents::invoice( $order );
			if ( $record ) {
				$actions['receiptedit-invoice'] = array(
					'url'  => self::url( $order ),
					'name' => isset( $record['kind'] ) && 'receipt' === $record['kind'] ? __( 'Receipt', 'receiptedit-invoices-for-woocommerce' ) : __( 'Invoice', 'receiptedit-invoices-for-woocommerce' ),
				);
			}
		}
		return $actions;
	}

	/**
	 * Download buttons on the order details page.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function order_details( $order ) {
		if ( ! self::allowed( $order ) ) {
			return;
		}
		$record = ReceiptEdit_Documents::invoice( $order );
		if ( ! $record ) {
			return;
		}
		echo '<p class="receiptedit-downloads">';
		/* translators: %s: invoice number */
		echo '<a class="button" href="' . esc_url( self::url( $order ) ) . '">' . esc_html( sprintf( __( 'Download invoice %s', 'receiptedit-invoices-for-woocommerce' ), $record['number'] ) ) . '</a> ';
		if ( ! empty( $record['files']['xml'] ) ) {
			echo '<a class="button" href="' . esc_url( self::url( $order, 'invoice', 'xml' ) ) . '">' . esc_html__( 'Download e-invoice (XML)', 'receiptedit-invoices-for-woocommerce' ) . '</a> ';
		}
		foreach ( ReceiptEdit_Documents::credit_notes( $order ) as $refund_id => $credit ) {
			/* translators: %s: credit note number */
			echo '<a class="button" href="' . esc_url( self::url( $order, 'credit_note', 'pdf', $refund_id ) ) . '">' . esc_html( sprintf( __( 'Download credit note %s', 'receiptedit-invoices-for-woocommerce' ), $credit['number'] ) ) . '</a> ';
		}
		echo '</p>';
	}

	/**
	 * Sends the file when a customer clicks a download link.
	 */
	public static function download() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the nonce is read here and verified below, before anything is sent.
		if ( ! isset( $_GET['receiptedit-document'] ) ) {
			return;
		}
		$order_id = absint( wp_unslash( $_GET['receiptedit-document'] ) );
		$nonce    = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		$doc      = isset( $_GET['doc'] ) ? sanitize_key( wp_unslash( $_GET['doc'] ) ) : '';
		$role     = isset( $_GET['role'] ) ? sanitize_key( wp_unslash( $_GET['role'] ) ) : '';
		$refund   = isset( $_GET['refund'] ) ? absint( wp_unslash( $_GET['refund'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wc_get_page_permalink( 'myaccount' ) );
			exit;
		}
		$order = wc_get_order( $order_id );
		if ( ! wp_verify_nonce( $nonce, 'receiptedit_customer_' . $order_id ) || ! $order || ! self::allowed( $order ) ) {
			wp_die( esc_html__( 'You cannot download this document.', 'receiptedit-invoices-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		$doc  = 'credit_note' === $doc ? 'credit_note' : 'invoice';
		$role = 'xml' === $role ? 'xml' : 'pdf';
		if ( 'credit_note' === $doc ) {
			$credits = ReceiptEdit_Documents::credit_notes( $order );
			$record  = isset( $credits[ $refund ] ) ? $credits[ $refund ] : null;
		} else {
			$record = ReceiptEdit_Documents::invoice( $order );
		}
		$bytes = $record ? ReceiptEdit_Documents::file( $record, $role ) : null;
		if ( ! $record || is_wp_error( $bytes ) ) {
			wp_die( esc_html__( 'This document is not available right now. Please try again later or contact the shop.', 'receiptedit-invoices-for-woocommerce' ), '', array( 'response' => 404 ) );
		}
		ReceiptEdit_Storage::send( $bytes, ReceiptEdit_Documents::download_name( $record, $doc, $role ), 'xml' === $role ? 'application/xml' : 'application/pdf' );
	}
}
