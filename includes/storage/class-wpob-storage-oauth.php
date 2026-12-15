<?php
defined( 'ABSPATH' ) || exit;

/**
 * Shared OAuth 2.0 (authorization code + refresh token) plumbing.
 *
 * The plugin ships no client credentials: each site owner registers their own
 * app with the provider and enters its ID/secret on the Storage tab.
 */
abstract class WPOB_Storage_OAuth extends WPOB_Storage {

	abstract protected function auth_endpoint();

	abstract protected function token_endpoint();

	abstract protected function scopes();

	protected function auth_params() {
		return array();
	}

	protected function token_params() {
		return array();
	}

	public function is_oauth() {
		return true;
	}

	/** Credential fields shared by every OAuth provider. */
	protected function oauth_fields() {
		return array(
			array( 'key' => 'client_id', 'label' => __( 'Client / App ID', 'wp-open-backup' ), 'type' => 'text', 'required' => true ),
			array( 'key' => 'client_secret', 'label' => __( 'Client / App secret', 'wp-open-backup' ), 'type' => 'password', 'required' => true ),
		);
	}

	public function redirect_uri() {
		return admin_url( 'admin-post.php?action=wpob_oauth_callback' );
	}

	public function is_connected() {
		$t = WPOB_Settings::tokens( $this->id() );
		return ! empty( $t['refresh_token'] );
	}

	public function is_ready() {
		return $this->is_configured() && $this->is_connected();
	}

	public function authorize_url() {
		$state = bin2hex( random_bytes( 12 ) );
		set_transient( 'wpob_oauth_' . $state, array( 'id' => $this->id(), 'user' => get_current_user_id() ), 15 * MINUTE_IN_SECONDS );
		$params = array_merge(
			array(
				'client_id'     => $this->get( 'client_id' ),
				'response_type' => 'code',
				'redirect_uri'  => $this->redirect_uri(),
				'scope'         => $this->scopes(),
				'state'         => $state,
			),
			$this->auth_params()
		);
		return $this->auth_endpoint() . '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	public function handle_callback( $code ) {
		$res = $this->token_request(
			array_merge(
				array(
					'grant_type'   => 'authorization_code',
					'code'         => $code,
					'redirect_uri' => $this->redirect_uri(),
				),
				$this->token_params()
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( empty( $res['refresh_token'] ) ) {
			return new WP_Error( 'wpob_oauth', __( 'The provider did not return a refresh token. Remove the app from your account\'s connected apps and try again.', 'wp-open-backup' ) );
		}
		return true;
	}

	public function disconnect() {
		WPOB_Settings::delete_tokens( $this->id() );
	}

	private function token_request( array $body ) {
		$body['client_id']     = $this->get( 'client_id' );
		$body['client_secret'] = $this->get( 'client_secret' );
		$data = WPOB_Http::json( 'POST', $this->token_endpoint(), array( 'body' => $body, 'timeout' => 30 ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( empty( $data['access_token'] ) ) {
			return new WP_Error( 'wpob_oauth', __( 'Token endpoint returned no access token.', 'wp-open-backup' ) );
		}
		$old    = WPOB_Settings::tokens( $this->id() );
		$tokens = array(
			'access_token'  => $data['access_token'],
			'refresh_token' => ! empty( $data['refresh_token'] ) ? $data['refresh_token'] : ( isset( $old['refresh_token'] ) ? $old['refresh_token'] : '' ),
			'expires_at'    => time() + (int) ( isset( $data['expires_in'] ) ? $data['expires_in'] : 3600 ),
		);
		WPOB_Settings::save_tokens( $this->id(), $tokens );
		return $tokens;
	}

	protected function access_token( $force_refresh = false ) {
		$t = WPOB_Settings::tokens( $this->id() );
		if ( empty( $t['refresh_token'] ) ) {
			/* translators: placeholders are values filled in at runtime (names, counts, sizes). */
			return new WP_Error( 'wpob_oauth', sprintf( __( '%s is not connected. Authorise it on the Storage tab.', 'wp-open-backup' ), $this->label() ) );
		}
		if ( ! $force_refresh && ! empty( $t['access_token'] ) && $t['expires_at'] - 60 > time() ) {
			return $t['access_token'];
		}
		$new = $this->token_request(
			array_merge(
				array(
					'grant_type'    => 'refresh_token',
					'refresh_token' => $t['refresh_token'],
				),
				$this->token_params()
			)
		);
		return is_wp_error( $new ) ? $new : $new['access_token'];
	}

	/**
	 * Authenticated request. Refreshes the token once on a 401.
	 *
	 * @return array|WP_Error array( code, body, headers ) for status < 400.
	 */
	protected function api( $method, $url, array $args = array() ) {
		for ( $try = 0; $try < 2; $try++ ) {
			$token = $this->access_token( $try > 0 );
			if ( is_wp_error( $token ) ) {
				return $token;
			}
			$args['headers']                  = isset( $args['headers'] ) ? $args['headers'] : array();
			$args['headers']['Authorization'] = 'Bearer ' . $token;
			$r = WPOB_Http::request( $method, $url, $args );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			if ( 401 === $r['code'] && 0 === $try ) {
				continue;
			}
			return $r['code'] >= 400 ? WPOB_Http::error( $r ) : $r;
		}
		return new WP_Error( 'wpob_oauth', 'Authorisation failed.' );
	}

	/** JSON helper over api(). */
	protected function api_json( $method, $url, $payload = null, array $headers = array() ) {
		$args = array( 'headers' => $headers );
		if ( null !== $payload ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $payload );
		}
		$r = $this->api( $method, $url, $args );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$d = json_decode( $r['body'], true );
		return is_array( $d ) ? $d : array();
	}
}
