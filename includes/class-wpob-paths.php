<?php
defined( 'ABSPATH' ) || exit;

/**
 * Filesystem locations. Everything lives in one randomly-named, access-protected
 * directory inside wp-content.
 */
class WPOB_Paths {

	/** WordPress root without trailing slash, forward slashes. */
	public static function root() {
		return rtrim( wp_normalize_path( ABSPATH ), '/' );
	}

	/** Backup storage directory (created and protected on first use). */
	private static $dir_name = null;

	public static function base() {
		// Cached per request: a restore rewrites the options table mid-flight.
		$name = self::$dir_name ? self::$dir_name : get_option( 'wpob_dir_name' );
		if ( ! $name || ! preg_match( '/^wpob-backups-[a-f0-9]{12}$/', $name ) ) {
			$name = 'wpob-backups-' . bin2hex( random_bytes( 6 ) );
			update_option( 'wpob_dir_name', $name, false );
		}
		self::$dir_name = $name;
		$dir = wp_normalize_path( WP_CONTENT_DIR . '/' . $name );
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		self::protect( $dir );
		return $dir;
	}

	public static function tmp() {
		$dir = self::base() . '/tmp';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			self::protect( $dir );
		}
		return $dir;
	}

	public static function logs() {
		$dir = self::base() . '/logs';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			self::protect( $dir );
		}
		return $dir;
	}

	/** Path of the backup directory relative to ABSPATH (for exclusions). */
	public static function base_relative() {
		return self::relative( self::base() );
	}

	public static function relative( $path ) {
		$path = wp_normalize_path( $path );
		$root = self::root() . '/';
		return 0 === strpos( $path, $root ) ? substr( $path, strlen( $root ) ) : ltrim( $path, '/' );
	}

	private static function protect( $dir ) {
		$files = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "# Deny direct access to backups.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n",
			'web.config' => '<?xml version="1.0" encoding="UTF-8"?><configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>',
		);
		foreach ( $files as $file => $content ) {
			if ( ! file_exists( $dir . '/' . $file ) ) {
				@file_put_contents( $dir . '/' . $file, $content ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
		}
	}

	/**
	 * Resolve a user-supplied backup file name to a real path inside the backup
	 * directory. Returns null for anything that is not a plain *.zip name.
	 */
	public static function backup_file( $name ) {
		$name = (string) $name;
		if ( $name !== basename( $name ) || ! preg_match( '/^[A-Za-z0-9._-]+\.zip$/', $name ) ) {
			return null;
		}
		return self::base() . '/' . $name;
	}

	public static function meta_file( $zip_name ) {
		return self::base() . '/' . preg_replace( '/\.zip$/', '', $zip_name ) . '.meta.json';
	}

	/** Recursively delete a directory. */
	public static function rrmdir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$items = scandir( $dir );
		foreach ( (array) $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$p = $dir . '/' . $item;
			if ( is_dir( $p ) && ! is_link( $p ) ) {
				self::rrmdir( $p );
			} else {
				@unlink( $p ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}
}
