<?php
/**
 * "Connect your ReceiptEdit account": OAuth 2.1 with PKCE and dynamic client registration.
 *
 * Each site registers itself as its own public client (no secret) with its own admin page as the
 * redirect address. Tokens are stored encrypted in options that are not autoloaded. Access tokens
 * last an hour and are refreshed automatically; refresh tokens rotate on every use.
 *
 * @package ReceiptEdit_Invoices
 */

defined( 'ABSPATH' ) || exit;

/**
 * Account connection.
 */
class ReceiptEdit_Connection {

	const CLIENT_OPTION  = 'receiptedit_client';
	const TOKEN_OPTION   = 'receiptedit_tokens';
	const ACCOUNT_CACHE  = 'receiptedit_account';
	const LOCK_OPTION    = 'receiptedit_refresh_lock';
	const SCOPE          = 'documents';
	const SOFTWARE_ID    = 'receiptedit-woocommerce';
	const PAGE_SLUG      = 'receiptedit-invoices';
	const PENDING_PREFIX = 'receiptedit_oauth_';
	const STATUS_OPTION  = 'receiptedit_connection_status';

	/**
	 * ReceiptEdit's address. A filter exists only for testing against a local copy of the server.
	 *
	 * @return string
	 */
	public static function base_url() {
		return untrailingslashit( (string) apply_filters( 'receiptedit_invoices_base_url', 'https://receiptedit.com' ) );
	}

	/**
	 * The admin page ReceiptEdit sends the browser back to after the consent screen.
	 *
	 * @return string
	 */
	public static function redirect_uri() {
		return admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&receiptedit-oauth=callback' );
	}

	/**
	 * ReceiptEdit accepts https redirect addresses, and http only on this computer (127.0.0.1, localhost).
	 *
	 * @return bool
	 */
	public static function redirect_allowed() {
		$parts = wp_parse_url( self::redirect_uri() );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( 'https' === $parts['scheme'] ) {
			return true;
		}
		return 'http' === $parts['scheme'] && in_array( $parts['host'], array( 'localhost', '127.0.0.1', '[::1]' ), true );
	}

	// ---------- Token storage ----------

	/**
	 * Encryption key made from this site's secret keys.
	 *
	 * @return string 32 bytes.
	 */
	private static function key() {
		return hash( 'sha256', wp_salt( 'auth' ) . '|receiptedit-invoices', true );
	}

	/**
	 * Encrypts a value for storage in the database.
	 *
	 * @param array $data Data.
	 * @return string
	 */
	private static function seal( array $data ) {
		$plain = wp_json_encode( $data );
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			return 's1:' . bin2hex( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) );
		}
		return 'p1:' . bin2hex( $plain );
	}

	/**
	 * Decrypts a stored value.
	 *
	 * @param mixed $stored Stored text.
	 * @return array|null
	 */
	private static function open( $stored ) {
		if ( ! is_string( $stored ) || strlen( $stored ) < 4 ) {
			return null;
		}
		$kind  = substr( $stored, 0, 3 );
		$bytes = ctype_xdigit( substr( $stored, 3 ) ) ? hex2bin( substr( $stored, 3 ) ) : false;
		if ( false === $bytes ) {
			return null;
		}
		$plain = false;
		if ( 's1:' === $kind && function_exists( 'sodium_crypto_secretbox_open' ) && strlen( $bytes ) > SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			try {
				$plain = sodium_crypto_secretbox_open( substr( $bytes, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key() );
			} catch ( Exception $e ) {
				$plain = false;
			}
		} elseif ( 'p1:' === $kind ) {
			$plain = $bytes;
		}
		$data = is_string( $plain ) ? json_decode( $plain, true ) : null;
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Stored tokens, read fresh from the database.
	 *
	 * @return array|null { access, refresh, expires_at, connected_at }
	 */
	public static function tokens() {
		wp_cache_delete( self::TOKEN_OPTION, 'options' );
		$tokens = self::open( get_option( self::TOKEN_OPTION, '' ) );
		return ( is_array( $tokens ) && ! empty( $tokens['refresh'] ) ) ? $tokens : null;
	}

	/**
	 * Saves tokens from a token endpoint answer.
	 *
	 * @param array $answer Token response.
	 * @param array $keep   Values to keep from the previous tokens.
	 */
	private static function save_tokens( array $answer, array $keep = array() ) {
		$tokens = array(
			'access'       => (string) $answer['access_token'],
			'refresh'      => (string) ( isset( $answer['refresh_token'] ) ? $answer['refresh_token'] : ( isset( $keep['refresh'] ) ? $keep['refresh'] : '' ) ),
			'expires_at'   => time() + max( 60, (int) ( isset( $answer['expires_in'] ) ? $answer['expires_in'] : 3600 ) ),
			'connected_at' => isset( $keep['connected_at'] ) ? (int) $keep['connected_at'] : time(),
		);
		update_option( self::TOKEN_OPTION, self::seal( $tokens ), false );
		delete_option( self::STATUS_OPTION );
	}

	/**
	 * True when an account is connected.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return null !== self::tokens();
	}

	/**
	 * Why the connection ended, when it ended on its own (for example removed on receiptedit.com).
	 *
	 * @return string
	 */
	public static function ended_reason() {
		return (string) get_option( self::STATUS_OPTION, '' );
	}

	// ---------- Client registration ----------

	/**
	 * The client registered for this site's current admin address, registering one when needed.
	 * Only called after the site owner clicks "Connect your ReceiptEdit account".
	 *
	 * @return array|WP_Error { client_id, redirect_uri }
	 */
	public static function client() {
		$client   = get_option( self::CLIENT_OPTION, array() );
		$redirect = self::redirect_uri();
		if ( is_array( $client ) && ! empty( $client['client_id'] ) && isset( $client['redirect_uri'] ) && $client['redirect_uri'] === $redirect ) {
			return $client;
		}
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$name = sprintf( 'WooCommerce: %s', $host ? $host : get_bloginfo( 'name' ) );
		$body = array(
			'client_name'                => substr( $name, 0, 80 ),
			'redirect_uris'              => array( $redirect ),
			'token_endpoint_auth_method' => 'none',
			'grant_types'                => array( 'authorization_code', 'refresh_token' ),
			'response_types'             => array( 'code' ),
			'software_id'                => self::SOFTWARE_ID,
			'software_version'           => RECEIPTEDIT_INVOICES_VERSION,
		);
		if ( 0 === strpos( home_url(), 'https://' ) ) {
			$body['client_uri'] = home_url( '/' );
		}
		$response = wp_remote_post(
			self::base_url() . '/api/oauth/register',
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
					'User-Agent'   => ReceiptEdit_Api::user_agent(),
				),
				'body'        => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'receiptedit_network', __( 'Could not reach receiptedit.com. Please try again in a minute.', 'receiptedit-invoices-for-woocommerce' ) );
		}
		$answer = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 201 !== (int) wp_remote_retrieve_response_code( $response ) || empty( $answer['client_id'] ) ) {
			$message = ( is_array( $answer ) && ! empty( $answer['error_description'] ) ) ? sanitize_text_field( $answer['error_description'] ) : __( 'ReceiptEdit did not accept this site.', 'receiptedit-invoices-for-woocommerce' );
			return new WP_Error( 'receiptedit_register', $message );
		}
		$client = array(
			'client_id'     => sanitize_text_field( $answer['client_id'] ),
			'redirect_uri'  => $redirect,
			'registered_at' => time(),
		);
		update_option( self::CLIENT_OPTION, $client, false );
		return $client;
	}

	// ---------- Authorization ----------

	/**
	 * URL-safe base64 without padding (RFC 7636).
	 *
	 * @param string $bytes Raw bytes.
	 * @return string
	 */
	private static function base64url( $bytes ) {
		if ( function_exists( 'sodium_bin2base64' ) && defined( 'SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING' ) ) {
			return sodium_bin2base64( $bytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE code challenge (RFC 7636), not obfuscation.
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}

	/**
	 * Starts the connection: returns the ReceiptEdit consent page address.
	 *
	 * @return string|WP_Error
	 */
	public static function authorize_url() {
		if ( ! self::redirect_allowed() ) {
			return new WP_Error( 'receiptedit_https', __( 'Your site must use https to connect. ReceiptEdit only sends accounts back to secure addresses (or to localhost while testing).', 'receiptedit-invoices-for-woocommerce' ) );
		}
		$client = self::client();
		if ( is_wp_error( $client ) ) {
			return $client;
		}
		$verifier = bin2hex( random_bytes( 32 ) );
		$state    = wp_generate_password( 40, false, false );
		set_transient(
			self::PENDING_PREFIX . $state,
			array(
				'verifier' => $verifier,
				'user'     => get_current_user_id(),
				'client'   => $client['client_id'],
			),
			30 * MINUTE_IN_SECONDS
		);
		$params = array(
			'response_type'         => 'code',
			'client_id'             => $client['client_id'],
			'redirect_uri'          => $client['redirect_uri'],
			'state'                 => $state,
			'code_challenge'        => self::base64url( hash( 'sha256', $verifier, true ) ),
			'code_challenge_method' => 'S256',
			'scope'                 => self::SCOPE,
			'resource'              => self::base_url() . '/api/v1',
		);
		return self::base_url() . '/api/oauth/authorize?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Finishes the connection after the consent page.
	 *
	 * @param string $state State sent back by ReceiptEdit.
	 * @param string $code  Authorization code.
	 * @param string $error Error sent back instead of a code.
	 * @param string $iss   Issuer sent back by ReceiptEdit.
	 * @return true|WP_Error
	 */
	public static function finish( $state, $code, $error, $iss ) {
		$pending = ( '' !== $state && preg_match( '/^[A-Za-z0-9]{40}$/', $state ) ) ? get_transient( self::PENDING_PREFIX . $state ) : false;
		if ( ! is_array( $pending ) || get_current_user_id() !== (int) $pending['user'] ) {
			return new WP_Error( 'receiptedit_state', __( 'This connection request has expired or was started in another session. Please click Connect again.', 'receiptedit-invoices-for-woocommerce' ) );
		}
		delete_transient( self::PENDING_PREFIX . $state );
		if ( '' !== $iss && untrailingslashit( $iss ) !== self::base_url() ) {
			return new WP_Error( 'receiptedit_issuer', __( 'The answer did not come from receiptedit.com.', 'receiptedit-invoices-for-woocommerce' ) );
		}
		if ( '' !== $error ) {
			if ( 'access_denied' === $error ) {
				return new WP_Error( 'receiptedit_denied', __( 'The connection was not allowed on receiptedit.com.', 'receiptedit-invoices-for-woocommerce' ) );
			}
			/* translators: %s: error code from receiptedit.com */
			return new WP_Error( 'receiptedit_oauth', sprintf( __( 'ReceiptEdit could not connect this site (%s). Please try again.', 'receiptedit-invoices-for-woocommerce' ), $error ) );
		}
		if ( '' === $code ) {
			return new WP_Error( 'receiptedit_code', __( 'ReceiptEdit did not send a connection code. Please try again.', 'receiptedit-invoices-for-woocommerce' ) );
		}
		$answer = self::token_request(
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'redirect_uri'  => self::redirect_uri(),
				'code_verifier' => $pending['verifier'],
				'client_id'     => $pending['client'],
			)
		);
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		self::save_tokens( $answer );
		delete_transient( self::ACCOUNT_CACHE );
		self::account( true );
		return true;
	}

	/**
	 * Calls the token endpoint.
	 *
	 * @param array $form Form fields.
	 * @return array|WP_Error Token answer.
	 */
	private static function token_request( array $form ) {
		$response = wp_remote_post(
			self::base_url() . '/api/oauth/token',
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type' => 'application/x-www-form-urlencoded',
					'Accept'       => 'application/json',
					'User-Agent'   => ReceiptEdit_Api::user_agent(),
				),
				'body'        => http_build_query( $form, '', '&' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'receiptedit_network', __( 'Could not reach receiptedit.com.', 'receiptedit-invoices-for-woocommerce' ), array( 'retry' => true ) );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$answer = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 === $status && is_array( $answer ) && ! empty( $answer['access_token'] ) ) {
			return $answer;
		}
		$code    = ( is_array( $answer ) && ! empty( $answer['error'] ) ) ? sanitize_key( $answer['error'] ) : 'http_' . $status;
		$message = ( is_array( $answer ) && ! empty( $answer['error_description'] ) ) ? sanitize_text_field( $answer['error_description'] ) : __( 'ReceiptEdit did not accept the connection.', 'receiptedit-invoices-for-woocommerce' );
		return new WP_Error(
			'receiptedit_' . $code,
			$message,
			array(
				'oauth_error' => $code,
				'status'      => $status,
				'retry'       => $status >= 500 || 429 === $status,
			)
		);
	}

	/**
	 * A working access token, refreshed when it is about to expire.
	 *
	 * @param bool $force Refresh even if the current one looks valid (after a 401).
	 * @return string|WP_Error
	 */
	public static function access_token( $force = false ) {
		$tokens = self::tokens();
		if ( ! $tokens ) {
			return new WP_Error( 'receiptedit_not_connected', __( 'Connect your ReceiptEdit account first (WooCommerce > ReceiptEdit).', 'receiptedit-invoices-for-woocommerce' ) );
		}
		if ( ! $force && ! empty( $tokens['access'] ) && (int) $tokens['expires_at'] - 120 > time() ) {
			return $tokens['access'];
		}
		return self::refresh( $tokens );
	}

	/**
	 * Refreshes the access token. Only one request refreshes at a time; refresh tokens rotate.
	 *
	 * @param array $tokens Current tokens.
	 * @return string|WP_Error
	 */
	private static function refresh( array $tokens ) {
		$locked = add_option( self::LOCK_OPTION, time(), '', false );
		if ( ! $locked ) {
			$since = (int) get_option( self::LOCK_OPTION, 0 );
			if ( time() - $since > 30 ) {
				update_option( self::LOCK_OPTION, time(), false );
				$locked = true;
			} else {
				// Another request is refreshing: wait for its new token.
				for ( $i = 0; $i < 10; $i++ ) {
					usleep( 500000 );
					$fresh = self::tokens();
					if ( $fresh && $fresh['refresh'] !== $tokens['refresh'] && (int) $fresh['expires_at'] - 120 > time() ) {
						return $fresh['access'];
					}
				}
				return new WP_Error( 'receiptedit_busy', __( 'The ReceiptEdit connection is being renewed. Please try again.', 'receiptedit-invoices-for-woocommerce' ), array( 'retry' => true ) );
			}
		}
		try {
			$client = get_option( self::CLIENT_OPTION, array() );
			$answer = self::token_request(
				array(
					'grant_type'    => 'refresh_token',
					'refresh_token' => $tokens['refresh'],
					'client_id'     => is_array( $client ) && isset( $client['client_id'] ) ? $client['client_id'] : '',
				)
			);
			if ( is_wp_error( $answer ) ) {
				$data = $answer->get_error_data();
				if ( is_array( $data ) && isset( $data['oauth_error'] ) && in_array( $data['oauth_error'], array( 'invalid_grant', 'invalid_client' ), true ) ) {
					$fresh = self::tokens();
					if ( $fresh && $fresh['refresh'] !== $tokens['refresh'] ) {
						return $fresh['access'];
					}
					// The connection was removed on receiptedit.com or has expired.
					delete_option( self::TOKEN_OPTION );
					delete_transient( self::ACCOUNT_CACHE );
					update_option( self::STATUS_OPTION, $answer->get_error_message(), false );
					return new WP_Error( 'receiptedit_not_connected', __( 'The connection to your ReceiptEdit account has ended. Connect it again in WooCommerce > ReceiptEdit.', 'receiptedit-invoices-for-woocommerce' ) );
				}
				return $answer;
			}
			self::save_tokens( $answer, $tokens );
			return (string) $answer['access_token'];
		} finally {
			delete_option( self::LOCK_OPTION );
		}
	}

	/**
	 * Disconnects: ends the tokens on receiptedit.com and forgets them here. The revoke request is
	 * only sent when this site holds tokens, so nothing is sent for a site that never connected.
	 */
	public static function disconnect() {
		$tokens = self::tokens();
		$client = get_option( self::CLIENT_OPTION, array() );
		if ( $tokens && is_array( $client ) && ! empty( $client['client_id'] ) ) {
			wp_remote_post(
				self::base_url() . '/api/oauth/revoke',
				array(
					'timeout'     => 15,
					'redirection' => 0,
					'headers'     => array(
						'Content-Type' => 'application/x-www-form-urlencoded',
						'User-Agent'   => ReceiptEdit_Api::user_agent(),
					),
					'body'        => http_build_query(
						array(
							'token'           => $tokens['refresh'],
							'token_type_hint' => 'refresh_token',
							'client_id'       => $client['client_id'],
						),
						'',
						'&'
					),
				)
			);
		}
		delete_option( self::TOKEN_OPTION );
		delete_option( self::STATUS_OPTION );
		delete_transient( self::ACCOUNT_CACHE );
		delete_transient( 'receiptedit_layouts' );
	}

	/**
	 * The connected account: email, business profile and usage (GET /api/v1/me), cached for 10 minutes.
	 *
	 * @param bool $force Skip the cache.
	 * @return array|WP_Error
	 */
	public static function account( $force = false ) {
		if ( ! self::is_connected() ) {
			return new WP_Error( 'receiptedit_not_connected', __( 'Not connected.', 'receiptedit-invoices-for-woocommerce' ) );
		}
		$cached = get_transient( self::ACCOUNT_CACHE );
		if ( ! $force && is_array( $cached ) ) {
			return $cached;
		}
		$me = ReceiptEdit_Api::get_json( '/api/v1/me' );
		if ( is_wp_error( $me ) ) {
			return $me;
		}
		set_transient( self::ACCOUNT_CACHE, $me, 10 * MINUTE_IN_SECONDS );
		return $me;
	}

	/**
	 * Seller details from the business profile (empty array when none or unknown).
	 *
	 * @return array
	 */
	public static function profile_seller() {
		$account = self::account();
		if ( is_wp_error( $account ) || empty( $account['business']['seller'] ) || ! is_array( $account['business']['seller'] ) ) {
			return array();
		}
		return $account['business']['seller'];
	}
}
