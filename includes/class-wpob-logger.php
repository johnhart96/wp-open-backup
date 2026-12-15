<?php
defined( 'ABSPATH' ) || exit;

class WPOB_Logger {

	const MAX_BYTES = 2097152;

	private static function file() {
		return WPOB_Paths::logs() . '/wpob.log';
	}

	public static function log( $message, $level = 'INFO' ) {
		$file = self::file();
		if ( file_exists( $file ) && filesize( $file ) > self::MAX_BYTES ) {
			@rename( $file, $file . '.1' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$line = sprintf( "[%s] %-5s %s\n", gmdate( 'Y-m-d H:i:s' ), $level, preg_replace( '/[\r\n]+/', ' ', (string) $message ) );
		@file_put_contents( $file, $line, FILE_APPEND | LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	public static function warn( $message ) {
		self::log( $message, 'WARN' );
	}

	public static function error( $message ) {
		self::log( $message, 'ERROR' );
	}

	public static function tail( $lines = 300 ) {
		$file = self::file();
		if ( ! is_readable( $file ) ) {
			return '';
		}
		$size = filesize( $file );
		$fh   = fopen( $file, 'rb' );
		if ( ! $fh ) {
			return '';
		}
		$read = min( $size, 262144 );
		fseek( $fh, -$read, SEEK_END );
		$data = (string) fread( $fh, $read );
		fclose( $fh );
		$all = explode( "\n", rtrim( $data ) );
		return implode( "\n", array_slice( $all, -$lines ) );
	}

	public static function clear() {
		@unlink( self::file() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		@unlink( self::file() . '.1' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}
}
