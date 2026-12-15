<?php
defined( 'ABSPATH' ) || exit;

/**
 * Plugin settings, per-storage configuration and encrypted OAuth tokens.
 */
class WPOB_Settings {

	const OPTION = 'wpob_settings';

	public static function defaults() {
		return array(
			'retention_local'         => 5,
			'retention_remote'        => 10,
			'delete_local_after_up'   => 0,
			'exclude_paths'           => "wp-content/cache\nwp-content/upgrade\nwp-content/updraft\nwp-content/ai1wm-backups\nwp-content/backups\nwp-content/backupwordpress-*\nwp-content/debug.log",
			'exclude_ext'             => '',
			'exclude_tables'          => '',
			'max_file_mb'             => 0,
			'db_all_tables'           => 0,
			'compress_level'          => 6,
			'step_seconds'            => 15,
			'notify_email'            => get_option( 'admin_email' ),
			'notify_on'               => 'failure', // never|failure|always.
			'delete_data_uninstall'   => 0,
			'schedule_enabled'        => 0,
			'schedule_frequency'      => 'daily', // hourly|twicedaily|daily|weekly|monthly.
			'schedule_time'           => '02:00',
			'schedule_weekday'        => 1,
			'schedule_monthday'       => 1,
			'schedule_scope'          => 'full',
			'schedule_storages'       => array(),
		);
	}

	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	public static function get( $key, $default = null ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	public static function update( array $values ) {
		$all = array_merge( self::all(), $values );
		update_option( self::OPTION, $all, false );
		return $all;
	}

	/* ------------------------------------------------------------------ *
	 * Storage configuration (secrets encrypted at rest)
	 * ------------------------------------------------------------------ */

	public static function storage( $id ) {
		$data = get_option( 'wpob_storage_' . $id, array() );
		if ( ! is_array( $data ) ) {
			return array();
		}
		foreach ( $data as $k => $v ) {
			if ( is_string( $v ) ) {
				$data[ $k ] = WPOB_Crypto::decrypt( $v );
			}
		}
		return $data;
	}

	public static function save_storage( $id, array $data, array $secret_keys = array() ) {
		foreach ( $secret_keys as $k ) {
			if ( isset( $data[ $k ] ) && '' !== $data[ $k ] ) {
				$data[ $k ] = WPOB_Crypto::encrypt( $data[ $k ] );
			}
		}
		update_option( 'wpob_storage_' . $id, $data, false );
	}

	public static function tokens( $id ) {
		$raw = get_option( 'wpob_tokens_' . $id, '' );
		if ( ! $raw ) {
			return array();
		}
		$json = WPOB_Crypto::decrypt( $raw );
		$arr  = json_decode( $json, true );
		return is_array( $arr ) ? $arr : array();
	}

	public static function save_tokens( $id, array $tokens ) {
		update_option( 'wpob_tokens_' . $id, WPOB_Crypto::encrypt( wp_json_encode( $tokens ) ), false );
	}

	public static function delete_tokens( $id ) {
		delete_option( 'wpob_tokens_' . $id );
		delete_option( 'wpob_cache_' . $id );
	}

	/** Small per-storage cache (folder ids etc.). */
	public static function cache( $id, $key, $value = null ) {
		$all = get_option( 'wpob_cache_' . $id, array() );
		$all = is_array( $all ) ? $all : array();
		if ( null === $value ) {
			return isset( $all[ $key ] ) ? $all[ $key ] : null;
		}
		if ( false === $value ) {
			unset( $all[ $key ] );
		} else {
			$all[ $key ] = $value;
		}
		update_option( 'wpob_cache_' . $id, $all, false );
		return $value;
	}

	/* ------------------------------------------------------------------ *
	 * Parsing helpers for the textarea style options
	 * ------------------------------------------------------------------ */

	public static function lines( $value ) {
		$out = array();
		foreach ( preg_split( '/[\r\n,]+/', (string) $value ) as $line ) {
			$line = trim( $line );
			if ( '' !== $line ) {
				$out[] = $line;
			}
		}
		return $out;
	}
}

/**
 * Symmetric encryption for stored credentials, keyed off wp-config.php salts.
 */
class WPOB_Crypto {

	const PREFIX = 'wpob1:';

	private static function key() {
		$salt = defined( 'AUTH_KEY' ) ? AUTH_KEY : '';
		$salt .= defined( 'SECURE_AUTH_SALT' ) ? SECURE_AUTH_SALT : '';
		return hash( 'sha256', 'wpob|' . $salt . '|' . ABSPATH, true );
	}

	public static function encrypt( $plain ) {
		$plain = (string) $plain;
		if ( '' === $plain || 0 === strpos( $plain, self::PREFIX ) ) {
			return $plain;
		}
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return self::PREFIX . 'p:' . base64_encode( $plain );
		}
		$iv     = random_bytes( 16 );
		$cipher = openssl_encrypt( $plain, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv );
		$mac    = hash_hmac( 'sha256', $iv . $cipher, self::key(), true );
		return self::PREFIX . 'e:' . base64_encode( $iv . $mac . $cipher );
	}

	public static function decrypt( $value ) {
		if ( ! is_string( $value ) || 0 !== strpos( $value, self::PREFIX ) ) {
			return $value;
		}
		$body = substr( $value, strlen( self::PREFIX ) );
		$type = substr( $body, 0, 2 );
		$data = base64_decode( substr( $body, 2 ), true );
		if ( false === $data ) {
			return '';
		}
		if ( 'p:' === $type ) {
			return $data;
		}
		if ( strlen( $data ) < 49 || ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		$iv     = substr( $data, 0, 16 );
		$mac    = substr( $data, 16, 32 );
		$cipher = substr( $data, 48 );
		if ( ! hash_equals( hash_hmac( 'sha256', $iv . $cipher, self::key(), true ), $mac ) ) {
			return '';
		}
		$plain = openssl_decrypt( $cipher, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv );
		return false === $plain ? '' : $plain;
	}
}
