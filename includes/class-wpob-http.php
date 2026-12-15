<?php
defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper over wp_remote_request with retry and uniform error handling.
 */
class WPOB_Http {

	/**
	 * @return array|WP_Error array( code, body, headers )
	 */
	public static function request( $method, $url, array $args = array(), $retries = 2 ) {
		$args           += array(
			'timeout'     => 120,
			'redirection' => 5,
		);
		$args['method'] = $method;

		$attempt = 0;
		do {
			$res = wp_remote_request( $url, $args );
			$err = is_wp_error( $res );
			$code = $err ? 0 : (int) wp_remote_retrieve_response_code( $res );
			// Retry on transport errors, throttling and server errors.
			$retry = $err || 429 === $code || $code >= 500;
			if ( ! $retry || $attempt >= $retries ) {
				break;
			}
			++$attempt;
			sleep( $attempt * 2 );
		} while ( true );

		if ( $err ) {
			return $res;
		}
		return array(
			'code'    => $code,
			'body'    => wp_remote_retrieve_body( $res ),
			'headers' => wp_remote_retrieve_headers( $res ),
		);
	}

	/** Request that treats HTTP >= 400 as an error. */
	public static function checked( $method, $url, array $args = array(), $retries = 2 ) {
		$r = self::request( $method, $url, $args, $retries );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		if ( $r['code'] >= 400 ) {
			return self::error( $r );
		}
		return $r;
	}

	/** JSON request returning the decoded body. */
	public static function json( $method, $url, array $args = array() ) {
		$r = self::checked( $method, $url, $args );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$data = json_decode( $r['body'], true );
		return is_array( $data ) ? $data : array();
	}

	public static function error( array $r ) {
		$msg  = '';
		$data = json_decode( $r['body'], true );
		if ( is_array( $data ) ) {
			if ( isset( $data['error']['message'] ) ) {
				$msg = $data['error']['message'];
			} elseif ( isset( $data['error_summary'] ) ) {
				$msg = $data['error_summary'];
			} elseif ( isset( $data['error_description'] ) ) {
				$msg = $data['error_description'];
			} elseif ( isset( $data['error'] ) && is_string( $data['error'] ) ) {
				$msg = $data['error'];
			}
		}
		if ( '' === $msg ) {
			$msg = trim( wp_strip_all_tags( substr( $r['body'], 0, 300 ) ) );
		}
		return new WP_Error( 'wpob_http_' . $r['code'], sprintf( 'HTTP %d: %s', $r['code'], $msg ), array( 'status' => $r['code'] ) );
	}

	/** Stream a URL straight to disk. */
	public static function download( $url, $dest, array $headers = array(), $method = 'GET' ) {
		$res = wp_remote_request(
			$url,
			array(
				'method'   => $method,
				'timeout'  => 900,
				'stream'   => true,
				'filename' => $dest,
				'headers'  => $headers,
			)
		);
		if ( is_wp_error( $res ) ) {
			@unlink( $dest ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( $code >= 400 ) {
			@unlink( $dest ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return new WP_Error( 'wpob_http_' . $code, sprintf( 'HTTP %d while downloading.', $code ) );
		}
		return true;
	}
}
