<?php
defined( 'ABSPATH' ) || exit;

/**
 * A backup destination.
 *
 * upload() is resumable: it is called repeatedly with the same $state array
 * (persisted by the job between requests) and performs one chunk of work per
 * call. It returns true when finished, false when more calls are needed, or a
 * WP_Error.
 */
abstract class WPOB_Storage {

	const CHUNK = 8388608; // 8 MiB.

	abstract public function id();

	abstract public function label();

	/** Field definitions: key, label, type (text|password|url|number|checkbox|select), default, help, required, options. */
	abstract public function fields();

	abstract public function upload( $file, $name, array &$state, $deadline );

	/** @return array|WP_Error list of array( name, size, time ). */
	abstract public function list_files();

	abstract public function delete( $name );

	abstract public function download( $name, $dest );

	public function description() {
		return '';
	}

	/** HTML shown inside the settings card (trusted, static). */
	public function help() {
		return '';
	}

	public function is_oauth() {
		return false;
	}

	public function config() {
		$defaults = array();
		foreach ( $this->fields() as $f ) {
			$defaults[ $f['key'] ] = isset( $f['default'] ) ? $f['default'] : '';
		}
		return wp_parse_args( WPOB_Settings::storage( $this->id() ), $defaults );
	}

	public function get( $key, $default = '' ) {
		$c = $this->config();
		return isset( $c[ $key ] ) && '' !== $c[ $key ] ? $c[ $key ] : $default;
	}

	public function secret_keys() {
		$keys = array();
		foreach ( $this->fields() as $f ) {
			if ( 'password' === $f['type'] ) {
				$keys[] = $f['key'];
			}
		}
		return $keys;
	}

	public function is_configured() {
		foreach ( $this->fields() as $f ) {
			if ( ! empty( $f['required'] ) && '' === (string) $this->get( $f['key'] ) ) {
				return false;
			}
		}
		return true;
	}

	/** Configured and (for OAuth providers) authorised. */
	public function is_ready() {
		return $this->is_configured();
	}

	public function folder() {
		$f = trim( str_replace( '\\', '/', (string) $this->get( 'folder', 'WP-Open-Backup' ) ), '/' );
		return $f;
	}

	/** Upload a tiny file, then remove it. */
	public function test() {
		$tmp = wp_tempnam( 'wpob-test' );
		file_put_contents( $tmp, 'WP Open Backup connection test ' . gmdate( 'c' ) );
		$name  = 'wpob-test-' . bin2hex( random_bytes( 3 ) ) . '.txt';
		$state = array();
		$res   = false;
		for ( $i = 0; $i < 5 && false === $res; $i++ ) {
			$res = $this->upload( $tmp, $name, $state, time() + 30 );
		}
		@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( true !== $res ) {
			return is_wp_error( $res ) ? $res : new WP_Error( 'wpob_test', 'Upload did not complete.' );
		}
		$del = $this->delete( $name );
		if ( is_wp_error( $del ) ) {
			return new WP_Error( 'wpob_test', sprintf( 'Upload worked but the test file could not be deleted: %s', $del->get_error_message() ) );
		}
		return true;
	}

	/** Read $len bytes at $offset from a local file. */
	protected static function read_chunk( $file, $offset, $len ) {
		$fh = fopen( $file, 'rb' );
		if ( ! $fh ) {
			return false;
		}
		fseek( $fh, $offset );
		$data = fread( $fh, $len );
		fclose( $fh );
		return $data;
	}

	/** URL-encode each path segment but keep the slashes. */
	protected static function enc_path( $path ) {
		return implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
	}

	/* ------------------------------------------------------------------ *
	 * Registry
	 * ------------------------------------------------------------------ */

	public static function ids() {
		return array( 'onedrive', 'gdrive', 'dropbox', 'sharepoint', 'nextcloud', 'ftp' );
	}

	/** @return WPOB_Storage[] keyed by id. */
	public static function all() {
		$out = array();
		foreach ( self::ids() as $id ) {
			$out[ $id ] = self::get_instance( $id );
		}
		return $out;
	}

	public static function get_instance( $id ) {
		static $cache = array();
		$map = array(
			'onedrive'   => 'WPOB_Storage_OneDrive',
			'gdrive'     => 'WPOB_Storage_GDrive',
			'dropbox'    => 'WPOB_Storage_Dropbox',
			'sharepoint' => 'WPOB_Storage_SharePoint',
			'nextcloud'  => 'WPOB_Storage_Nextcloud',
			'ftp'        => 'WPOB_Storage_FTP',
		);
		if ( ! isset( $map[ $id ] ) ) {
			return null;
		}
		if ( ! isset( $cache[ $id ] ) ) {
			$cache[ $id ] = new $map[ $id ]();
		}
		return $cache[ $id ];
	}

	/** Storages that are ready to receive uploads. */
	public static function ready() {
		return array_filter(
			self::all(),
			static function ( $s ) {
				return $s->is_ready();
			}
		);
	}
}
