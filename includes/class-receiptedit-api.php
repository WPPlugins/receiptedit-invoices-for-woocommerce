<?php
/**
 * Small client for the ReceiptEdit API (https://receiptedit.com/api/v1/openapi.json).
 *
 * @package ReceiptEdit_Invoices
 */

defined( 'ABSPATH' ) || exit;

/**
 * HTTP calls to receiptedit.com. Every failure comes back as a WP_Error with the API's error code,
 * a readable message and data: status, retry (bool), retry_after (seconds), field.
 */
class ReceiptEdit_Api {

	/**
	 * User agent: plugin and platform versions only (no site address).
	 *
	 * @return string
	 */
	public static function user_agent() {
		$wc = defined( 'WC_VERSION' ) ? WC_VERSION : 'unknown';
		return 'ReceiptEditInvoicesForWooCommerce/' . RECEIPTEDIT_INVOICES_VERSION . ' WordPress/' . get_bloginfo( 'version' ) . ' WooCommerce/' . $wc;
	}

	/**
	 * Sends one request.
	 *
	 * @param string $method  HTTP method.
	 * @param string $path    Path starting with /api/v1.
	 * @param array  $options body (array, sent as JSON), raw (string), content_type, auth (bool), timeout, idempotency_key, accept.
	 * @return array|WP_Error { status, headers, body }
	 */
	public static function request( $method, $path, array $options = array() ) {
		// Nothing goes to ReceiptEdit before the site owner has connected an account.
		if ( ! ReceiptEdit_Connection::is_connected() ) {
			return new WP_Error( 'receiptedit_not_connected', __( 'Connect your ReceiptEdit account first (WooCommerce > ReceiptEdit).', 'receiptedit-invoices-for-woocommerce' ) );
		}
		$auth    = ! empty( $options['auth'] );
		$headers = array(
			'Accept'     => isset( $options['accept'] ) ? $options['accept'] : 'application/json',
			'User-Agent' => self::user_agent(),
		);
		$body    = null;
		if ( isset( $options['body'] ) ) {
			$headers['Content-Type'] = 'application/json';
			$body                    = wp_json_encode( $options['body'] );
		} elseif ( isset( $options['raw'] ) ) {
			$headers['Content-Type'] = isset( $options['content_type'] ) ? $options['content_type'] : 'application/octet-stream';
			$body                    = $options['raw'];
		}
		if ( ! empty( $options['idempotency_key'] ) ) {
			$headers['Idempotency-Key'] = $options['idempotency_key'];
		}
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			if ( $auth ) {
				$token = ReceiptEdit_Connection::access_token( $attempt > 0 );
				if ( is_wp_error( $token ) ) {
					return $token;
				}
				$headers['Authorization'] = 'Bearer ' . $token;
			}
			$args = array(
				'method'      => $method,
				'timeout'     => isset( $options['timeout'] ) ? (int) $options['timeout'] : 45,
				'redirection' => 0,
				'headers'     => $headers,
			);
			if ( null !== $body ) {
				$args['body'] = $body;
			}
			$response = wp_remote_request( ReceiptEdit_Connection::base_url() . $path, $args );
			if ( is_wp_error( $response ) ) {
				return new WP_Error(
					'receiptedit_network',
					/* translators: %s: technical error message */
					sprintf( __( 'Could not reach receiptedit.com (%s).', 'receiptedit-invoices-for-woocommerce' ), $response->get_error_message() ),
					array(
						'retry'       => true,
						'retry_after' => 300,
					)
				);
			}
			$status = (int) wp_remote_retrieve_response_code( $response );
			if ( 401 === $status && $auth && 0 === $attempt ) {
				continue;
			}
			$result = array(
				'status'  => $status,
				'headers' => wp_remote_retrieve_headers( $response ),
				'body'    => wp_remote_retrieve_body( $response ),
			);
			if ( $status >= 200 && $status < 300 ) {
				return $result;
			}
			return self::error( $result );
		}
		return new WP_Error( 'receiptedit_not_connected', __( 'The connection to your ReceiptEdit account has ended. Connect it again.', 'receiptedit-invoices-for-woocommerce' ) );
	}

	/**
	 * Turns a failed answer into a WP_Error.
	 *
	 * @param array $result Answer.
	 * @return WP_Error
	 */
	private static function error( array $result ) {
		$status = $result['status'];
		$json   = json_decode( $result['body'], true );
		$error  = is_array( $json ) && isset( $json['error'] ) ? $json['error'] : null;
		$code   = is_array( $error ) && ! empty( $error['code'] ) ? (string) $error['code'] : ( is_string( $error ) ? strtoupper( $error ) : 'HTTP_' . $status );
		/* translators: %d: HTTP status code */
		$message = is_array( $error ) && ! empty( $error['message'] ) ? (string) $error['message'] : sprintf( __( 'ReceiptEdit answered with HTTP %d.', 'receiptedit-invoices-for-woocommerce' ), $status );
		if ( is_array( $error ) && ! empty( $error['details'] ) && is_array( $error['details'] ) ) {
			$rules = array();
			foreach ( array_slice( $error['details'], 0, 5 ) as $detail ) {
				if ( is_array( $detail ) ) {
					$rule = trim( ( isset( $detail['rule'] ) ? $detail['rule'] . ' ' : '' ) . ( isset( $detail['message'] ) ? $detail['message'] : '' ) );
					// Skip rules the message already quotes, and repeats.
					if ( '' !== $rule && false === strpos( $message, $rule ) && ! in_array( $rule, $rules, true ) ) {
						$rules[] = $rule;
					}
				}
			}
			if ( $rules ) {
				$message .= ' ' . implode( ' | ', $rules );
			}
		}
		$retry_after = isset( $result['headers']['retry-after'] ) ? (int) $result['headers']['retry-after'] : 0;
		$retry       = $status >= 500 || in_array( $code, array( 'RATE_LIMITED', 'MONTHLY_LIMIT', 'BUSY', 'IDEMPOTENCY_IN_PROGRESS', 'TIMEOUT' ), true );
		if ( 'MONTHLY_LIMIT' === $code ) {
			/* translators: %s: message from ReceiptEdit */
			$message = sprintf( __( 'Monthly document limit reached: %s Invoices will be made automatically when the limit resets.', 'receiptedit-invoices-for-woocommerce' ), $message );
		}
		return new WP_Error(
			$code,
			sanitize_text_field( $message ),
			array(
				'status'      => $status,
				'retry'       => $retry,
				'retry_after' => $retry_after > 0 ? $retry_after : ( $retry ? 60 : 0 ),
				'field'       => is_array( $error ) && isset( $error['field'] ) ? (string) $error['field'] : '',
			)
		);
	}

	/**
	 * GET a JSON resource with the account token.
	 *
	 * @param string $path Path.
	 * @return array|WP_Error
	 */
	public static function get_json( $path ) {
		$result = self::request( 'GET', $path, array( 'auth' => true ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$json = json_decode( $result['body'], true );
		return is_array( $json ) ? $json : new WP_Error( 'receiptedit_bad_answer', __( 'ReceiptEdit sent an answer this plugin could not read.', 'receiptedit-invoices-for-woocommerce' ) );
	}

	/**
	 * Invoice layouts that come with the plugin. Used while no account is connected, and whenever
	 * the list cannot be loaded.
	 *
	 * @return array
	 */
	public static function bundled_layouts() {
		return array(
			'invoice' => array(
				array(
					'id'   => 'classic',
					'name' => __( 'Classic invoice', 'receiptedit-invoices-for-woocommerce' ),
				),
				array(
					'id'   => 'modern',
					'name' => __( 'Modern invoice', 'receiptedit-invoices-for-woocommerce' ),
				),
			),
		);
	}

	/**
	 * Document layouts. Before an account is connected this is the bundled list and no request is
	 * made. After connecting, the current list is loaded from ReceiptEdit and kept for a day.
	 *
	 * @return array
	 */
	public static function layouts() {
		if ( ! ReceiptEdit_Connection::is_connected() ) {
			return self::bundled_layouts();
		}
		$cached = get_transient( 'receiptedit_layouts' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$result = self::request( 'GET', '/api/v1/layouts', array( 'timeout' => 15 ) );
		$json   = is_wp_error( $result ) ? null : json_decode( $result['body'], true );
		if ( ! is_array( $json ) || empty( $json['invoice'] ) || ! is_array( $json['invoice'] ) ) {
			return self::bundled_layouts();
		}
		$layouts = array( 'invoice' => array() );
		foreach ( $json['invoice'] as $layout ) {
			if ( is_array( $layout ) && isset( $layout['id'], $layout['name'] ) ) {
				$layouts['invoice'][] = array(
					'id'   => sanitize_key( $layout['id'] ),
					'name' => sanitize_text_field( $layout['name'] ),
				);
			}
		}
		if ( ! $layouts['invoice'] ) {
			return self::bundled_layouts();
		}
		set_transient( 'receiptedit_layouts', $layouts, DAY_IN_SECONDS );
		return $layouts;
	}

	/**
	 * Works out the totals of a document without making it (free, not counted).
	 *
	 * @param string $kind invoice or receipt.
	 * @param array  $body Document request.
	 * @return array|WP_Error { totals, lines }
	 */
	public static function totals( $kind, array $body ) {
		unset( $body['einvoice'] );
		if ( ! isset( $body['seller'] ) ) {
			$body['seller'] = array( 'name' => 'Seller' );
		}
		foreach ( $body['items'] as $index => $item ) {
			unset( $body['items'][ $index ]['tax_category'] );
		}
		unset( $body['use_saved_logo'], $body['save_to_history'] );
		$result = self::request(
			'POST',
			'/api/v1/' . ( 'receipt' === $kind ? 'receipts' : 'invoices' ) . '/totals',
			array(
				'body'    => $body,
				'timeout' => 20,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$json = json_decode( $result['body'], true );
		return is_array( $json ) ? $json : new WP_Error( 'receiptedit_bad_answer', __( 'ReceiptEdit sent an answer this plugin could not read.', 'receiptedit-invoices-for-woocommerce' ) );
	}

	/**
	 * Makes a document. Returns the PDF (or, for e-invoices, the files) and the document facts.
	 *
	 * @param string $kind            invoice or receipt.
	 * @param array  $body            Document request.
	 * @param string $idempotency_key Same key and body return the same document without counting it again.
	 * @return array|WP_Error { files: [ [bytes, ext, role] ], document_id, number, total, currency, remaining, einvoice }
	 */
	public static function create( $kind, array $body, $idempotency_key ) {
		$link   = ! empty( $body['einvoice'] );
		$path   = '/api/v1/' . ( 'receipt' === $kind ? 'receipts' : 'invoices' );
		$result = self::request(
			'POST',
			$path,
			array(
				'auth'            => true,
				'body'            => $link ? array_merge( $body, array( 'output' => 'link' ) ) : $body,
				'idempotency_key' => $idempotency_key,
				'timeout'         => 60,
				'accept'          => $link ? 'application/json' : 'application/pdf, application/json',
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$headers   = $result['headers'];
		$remaining = isset( $headers['x-ratelimit-remaining-month'] ) ? (int) $headers['x-ratelimit-remaining-month'] : null;
		if ( ! $link ) {
			if ( 0 !== strpos( (string) $result['body'], '%PDF' ) ) {
				return new WP_Error( 'receiptedit_bad_answer', __( 'ReceiptEdit did not send a PDF.', 'receiptedit-invoices-for-woocommerce' ), array( 'retry' => true ) );
			}
			$total = isset( $headers['x-receiptedit-total'] ) ? explode( ' ', (string) $headers['x-receiptedit-total'] ) : array();
			return array(
				'files'       => array(
					array(
						'bytes' => $result['body'],
						'ext'   => 'pdf',
						'role'  => 'pdf',
					),
				),
				'document_id' => isset( $headers['x-receiptedit-document-id'] ) ? sanitize_text_field( $headers['x-receiptedit-document-id'] ) : '',
				'number'      => isset( $headers['x-receiptedit-number'] ) ? sanitize_text_field( rawurldecode( $headers['x-receiptedit-number'] ) ) : '',
				'total'       => isset( $total[0] ) ? (float) $total[0] : null,
				'currency'    => isset( $total[1] ) ? sanitize_text_field( $total[1] ) : '',
				'remaining'   => $remaining,
				'einvoice'    => null,
			);
		}
		$json = json_decode( $result['body'], true );
		if ( ! is_array( $json ) || empty( $json['download_url'] ) ) {
			return new WP_Error( 'receiptedit_bad_answer', __( 'ReceiptEdit sent an answer this plugin could not read.', 'receiptedit-invoices-for-woocommerce' ), array( 'retry' => true ) );
		}
		$files = array();
		$main  = self::download( $json['download_url'] );
		if ( is_wp_error( $main ) ) {
			return $main;
		}
		$is_xml  = isset( $json['format'] ) && 'xml' === $json['format'];
		$files[] = array(
			'bytes' => $main,
			'ext'   => $is_xml ? 'xml' : 'pdf',
			'role'  => $is_xml ? 'xml' : 'pdf',
		);
		if ( $is_xml && ! empty( $json['pdf_download_url'] ) ) {
			$pdf = self::download( $json['pdf_download_url'] );
			if ( is_wp_error( $pdf ) ) {
				return $pdf;
			}
			$files[] = array(
				'bytes' => $pdf,
				'ext'   => 'pdf',
				'role'  => 'pdf',
			);
		}
		return array(
			'files'       => $files,
			'document_id' => isset( $json['document_id'] ) ? sanitize_text_field( $json['document_id'] ) : '',
			'number'      => isset( $json['number'] ) ? sanitize_text_field( (string) $json['number'] ) : '',
			'total'       => isset( $json['totals']['total'] ) ? (float) $json['totals']['total'] : null,
			'currency'    => isset( $json['totals']['currency'] ) ? sanitize_text_field( $json['totals']['currency'] ) : '',
			'remaining'   => array_key_exists( 'remaining', $json ) && null !== $json['remaining'] ? (int) $json['remaining'] : $remaining,
			'einvoice'    => isset( $json['einvoice'] ) && is_array( $json['einvoice'] ) ? $json['einvoice'] : null,
		);
	}

	/**
	 * Downloads a 24-hour file link made by the API (only links on receiptedit.com are followed).
	 *
	 * @param string $url Link.
	 * @return string|WP_Error File bytes.
	 */
	private static function download( $url ) {
		$prefix = ReceiptEdit_Connection::base_url() . '/api/v1/files/';
		if ( 0 !== strpos( (string) $url, $prefix ) ) {
			return new WP_Error( 'receiptedit_bad_answer', __( 'ReceiptEdit sent a file link this plugin does not trust.', 'receiptedit-invoices-for-woocommerce' ) );
		}
		$result = self::request( 'GET', substr( $url, strlen( ReceiptEdit_Connection::base_url() ) ), array( 'accept' => '*/*' ) );
		return is_wp_error( $result ) ? $result : $result['body'];
	}

	/**
	 * The file of a document in the account history again (not counted against any limit).
	 *
	 * @param string $document_id Document ID.
	 * @return string|WP_Error PDF bytes.
	 */
	public static function document_file( $document_id ) {
		if ( ! preg_match( '/^[a-f0-9-]{36}$/', (string) $document_id ) ) {
			return new WP_Error( 'receiptedit_no_document', __( 'This document has no ReceiptEdit ID.', 'receiptedit-invoices-for-woocommerce' ) );
		}
		$result = self::request(
			'GET',
			'/api/v1/documents/' . rawurlencode( $document_id ) . '/file',
			array(
				'auth'   => true,
				'accept' => '*/*',
			)
		);
		return is_wp_error( $result ) ? $result : $result['body'];
	}

	/**
	 * Checks an e-invoice file with the free validator (nothing is stored by ReceiptEdit).
	 *
	 * @param string $bytes File contents.
	 * @return array|WP_Error Validation report.
	 */
	public static function validate_einvoice( $bytes ) {
		$type   = 0 === strpos( $bytes, '%PDF' ) ? 'application/pdf' : 'application/xml';
		$result = self::request(
			'POST',
			'/api/v1/einvoices/validate',
			array(
				'raw'          => $bytes,
				'content_type' => $type,
				'timeout'      => 60,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$json = json_decode( $result['body'], true );
		return is_array( $json ) ? $json : new WP_Error( 'receiptedit_bad_answer', __( 'ReceiptEdit sent an answer this plugin could not read.', 'receiptedit-invoices-for-woocommerce' ) );
	}
}
