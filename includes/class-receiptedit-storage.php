<?php
/**
 * Private file storage for invoices: a folder in uploads with a random name, an index.php and an
 * .htaccess that denies web access, and random file names.
 *
 * @package ReceiptEdit_Invoices
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores and reads document files.
 */
class ReceiptEdit_Storage {

	const DIR_OPTION = 'receiptedit_storage_dir';

	/**
	 * WordPress file system (direct access).
	 *
	 * @return WP_Filesystem_Base|null
	 */
	private static function fs() {
		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}
		return $wp_filesystem ? $wp_filesystem : null;
	}

	/**
	 * Absolute path of the private folder, made on first use.
	 *
	 * @return string|WP_Error
	 */
	public static function dir() {
		$name = get_option( self::DIR_OPTION, '' );
		if ( ! is_string( $name ) || ! preg_match( '/^receiptedit-[a-z0-9]{16}$/', $name ) ) {
			$name = 'receiptedit-' . strtolower( wp_generate_password( 16, false, false ) );
			update_option( self::DIR_OPTION, $name, false );
		}
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) ) {
			return new WP_Error( 'receiptedit_storage', $uploads['error'] );
		}
		$dir = trailingslashit( $uploads['basedir'] ) . $name;
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'receiptedit_storage', __( 'Could not make the private invoice folder in wp-content/uploads.', 'receiptedit-invoices-for-woocommerce' ) );
		}
		$fs = self::fs();
		if ( $fs ) {
			if ( ! file_exists( $dir . '/index.php' ) ) {
				$fs->put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n", FS_CHMOD_FILE );
			}
			if ( ! file_exists( $dir . '/.htaccess' ) ) {
				$fs->put_contents( $dir . '/.htaccess', "# Invoices are private. They are downloaded through WordPress only.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n", FS_CHMOD_FILE );
			}
		}
		return $dir;
	}

	/**
	 * Saves a file and returns its name (no path).
	 *
	 * @param string $bytes Contents.
	 * @param string $hint  Readable start of the name, like invoice-INV-1001.
	 * @param string $ext   pdf or xml.
	 * @return string|WP_Error
	 */
	public static function save( $bytes, $hint, $ext ) {
		$dir = self::dir();
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		$fs = self::fs();
		if ( ! $fs ) {
			return new WP_Error( 'receiptedit_storage', __( 'WordPress cannot write files on this server.', 'receiptedit-invoices-for-woocommerce' ) );
		}
		$hint = preg_replace( '/[^A-Za-z0-9_-]+/', '-', $hint );
		$name = trim( substr( $hint, 0, 60 ), '-' ) . '-' . strtolower( wp_generate_password( 20, false, false ) ) . '.' . ( 'xml' === $ext ? 'xml' : 'pdf' );
		if ( ! $fs->put_contents( $dir . '/' . $name, $bytes, FS_CHMOD_FILE ) ) {
			return new WP_Error( 'receiptedit_storage', __( 'Could not save the invoice file.', 'receiptedit-invoices-for-woocommerce' ) );
		}
		return $name;
	}

	/**
	 * Full path of a stored file, or '' when the name is not valid or the file is gone.
	 *
	 * @param string $name File name.
	 * @return string
	 */
	public static function path( $name ) {
		if ( ! is_string( $name ) || ! preg_match( '/^[A-Za-z0-9_-]+\.(pdf|xml)$/', $name ) ) {
			return '';
		}
		$dir = self::dir();
		if ( is_wp_error( $dir ) ) {
			return '';
		}
		$path = $dir . '/' . $name;
		return file_exists( $path ) ? $path : '';
	}

	/**
	 * Reads a stored file.
	 *
	 * @param string $name File name.
	 * @return string|false
	 */
	public static function read( $name ) {
		$path = self::path( $name );
		$fs   = self::fs();
		return ( $path && $fs ) ? $fs->get_contents( $path ) : false;
	}

	/**
	 * Deletes a stored file.
	 *
	 * @param string $name File name.
	 */
	public static function delete( $name ) {
		$path = self::path( $name );
		if ( $path ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Sends a file to the browser as a download and stops.
	 *
	 * @param string $bytes    Contents.
	 * @param string $filename Download name.
	 * @param string $mime     MIME type.
	 */
	public static function send( $bytes, $filename, $mime ) {
		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );
		header( 'Content-Length: ' . strlen( $bytes ) );
		header( 'X-Content-Type-Options: nosniff' );
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary file download.
		exit;
	}
}
