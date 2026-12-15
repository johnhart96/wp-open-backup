<?php
defined( 'ABSPATH' ) || exit;

/**
 * Microsoft Graph drive access, shared by OneDrive and SharePoint.
 */
abstract class WPOB_Storage_Graph extends WPOB_Storage_OAuth {

	const GRAPH_CHUNK = 10485760; // 10 MiB = 32 x 320 KiB, as Graph requires.

	/** @return string|WP_Error e.g. https://graph.microsoft.com/v1.0/me/drive */
	abstract protected function drive_base();

	protected function tenant() {
		return $this->get( 'tenant', 'common' );
	}

	protected function auth_endpoint() {
		return 'https://login.microsoftonline.com/' . rawurlencode( $this->tenant() ) . '/oauth2/v2.0/authorize';
	}

	protected function token_endpoint() {
		return 'https://login.microsoftonline.com/' . rawurlencode( $this->tenant() ) . '/oauth2/v2.0/token';
	}

	protected function auth_params() {
		return array( 'response_mode' => 'query', 'prompt' => 'select_account' );
	}

	protected function token_params() {
		return array( 'scope' => $this->scopes() );
	}

	private function item_url( $name = '' ) {
		$base = $this->drive_base();
		if ( is_wp_error( $base ) ) {
			return $base;
		}
		$path = trim( $this->folder() . '/' . $name, '/' );
		return '' === $path ? $base . '/root' : $base . '/root:/' . self::enc_path( $path );
	}

	public function upload( $file, $name, array &$state, $deadline ) {
		$total = filesize( $file );
		if ( empty( $state['url'] ) ) {
			$url = $this->item_url( $name );
			if ( is_wp_error( $url ) ) {
				return $url;
			}
			$d = $this->api_json( 'POST', $url . ':/createUploadSession', array( 'item' => array( '@microsoft.graph.conflictBehavior' => 'replace' ) ) );
			if ( is_wp_error( $d ) ) {
				return $d;
			}
			if ( empty( $d['uploadUrl'] ) ) {
				return new WP_Error( 'wpob_graph', 'Graph did not return an upload URL.' );
			}
			$state = array( 'url' => $d['uploadUrl'], 'offset' => 0, 'total' => $total, 'sent' => 0 );
			return false;
		}

		$offset = (int) $state['offset'];
		$len    = min( self::GRAPH_CHUNK, $total - $offset );
		$data   = $len > 0 ? self::read_chunk( $file, $offset, $len ) : '';
		if ( false === $data || strlen( $data ) !== $len ) {
			return new WP_Error( 'wpob_graph', 'Could not read the local backup file.' );
		}
		if ( 0 === $total ) {
			return new WP_Error( 'wpob_graph', 'Cannot upload an empty file.' );
		}
		// The pre-authenticated upload URL must not receive an Authorization header.
		$r = WPOB_Http::request(
			'PUT',
			$state['url'],
			array(
				'headers' => array( 'Content-Range' => sprintf( 'bytes %d-%d/%d', $offset, $offset + $len - 1, $total ) ),
				'body'    => $data,
				'timeout' => 300,
			)
		);
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		if ( $r['code'] >= 400 ) {
			return WPOB_Http::error( $r );
		}
		$state['offset'] = $offset + $len;
		$state['sent']   = $state['offset'];
		return $state['offset'] >= $total && in_array( $r['code'], array( 200, 201 ), true );
	}

	public function list_files() {
		$base = $this->drive_base();
		if ( is_wp_error( $base ) ) {
			return $base;
		}
		$f   = $this->folder();
		$url = ( '' === $f ? $base . '/root' : $base . '/root:/' . self::enc_path( $f ) . ':' ) . '/children?$top=200&$select=name,size,lastModifiedDateTime,file';
		$out = array();
		while ( $url ) {
			$r = $this->api( 'GET', $url );
			if ( is_wp_error( $r ) ) {
				if ( 404 === ( $r->get_error_data()['status'] ?? 0 ) ) {
					return array();
				}
				return $r;
			}
			$d = json_decode( $r['body'], true );
			foreach ( (array) ( $d['value'] ?? array() ) as $item ) {
				if ( isset( $item['file'] ) ) {
					$out[] = array( 'name' => $item['name'], 'size' => (int) $item['size'], 'time' => strtotime( $item['lastModifiedDateTime'] ) );
				}
			}
			$url = $d['@odata.nextLink'] ?? '';
		}
		return $out;
	}

	public function delete( $name ) {
		$url = $this->item_url( $name );
		if ( is_wp_error( $url ) ) {
			return $url;
		}
		$r = $this->api( 'DELETE', $url );
		return is_wp_error( $r ) ? $r : true;
	}

	public function download( $name, $dest ) {
		$url = $this->item_url( $name );
		if ( is_wp_error( $url ) ) {
			return $url;
		}
		$d = $this->api_json( 'GET', $url . '?select=id,name' );
		if ( is_wp_error( $d ) ) {
			return $d;
		}
		if ( empty( $d['@microsoft.graph.downloadUrl'] ) ) {
			return new WP_Error( 'wpob_graph', 'No download URL returned.' );
		}
		return WPOB_Http::download( $d['@microsoft.graph.downloadUrl'], $dest );
	}
}
