<?php
defined( 'ABSPATH' ) || exit;

/**
 * Nextcloud (and ownCloud) over WebDAV, using chunked uploads for large files.
 */
class WPOB_Storage_Nextcloud extends WPOB_Storage {

	const CHUNK_SIZE   = 10485760; // 10 MiB.
	const CHUNK_ABOVE  = 20971520; // Files larger than this are chunked.

	public function id() {
		return 'nextcloud';
	}

	public function label() {
		return 'Nextcloud';
	}

	public function description() {
		return __( 'Any Nextcloud or ownCloud server via WebDAV.', 'wp-open-backup' );
	}

	public function fields() {
		return array(
			array( 'key' => 'url', 'label' => __( 'Server URL', 'wp-open-backup' ), 'type' => 'url', 'required' => true, 'help' => __( 'e.g. https://cloud.example.com (include a sub-path if Nextcloud lives in one).', 'wp-open-backup' ) ),
			array( 'key' => 'username', 'label' => __( 'Username', 'wp-open-backup' ), 'type' => 'text', 'required' => true ),
			array( 'key' => 'password', 'label' => __( 'App password', 'wp-open-backup' ), 'type' => 'password', 'required' => true, 'help' => __( 'Create one under Settings → Security → Devices & sessions. Do not use your main password.', 'wp-open-backup' ) ),
			array( 'key' => 'folder', 'label' => __( 'Folder', 'wp-open-backup' ), 'type' => 'text', 'default' => 'WP-Open-Backup', 'help' => __( 'Created automatically.', 'wp-open-backup' ) ),
		);
	}

	private function auth() {
		return array( 'Authorization' => 'Basic ' . base64_encode( $this->get( 'username' ) . ':' . $this->get( 'password' ) ) );
	}

	private function dav_root() {
		return rtrim( $this->get( 'url' ), '/' ) . '/remote.php/dav';
	}

	private function files_url( $path = '' ) {
		$p = trim( $this->folder() . '/' . $path, '/' );
		return $this->dav_root() . '/files/' . rawurlencode( $this->get( 'username' ) ) . ( '' === $p ? '' : '/' . self::enc_path( $p ) );
	}

	private function dav( $method, $url, array $headers = array(), $body = null, $timeout = 120 ) {
		$args = array( 'headers' => $this->auth() + $headers, 'timeout' => $timeout );
		if ( null !== $body ) {
			$args['body'] = $body;
		}
		return WPOB_Http::request( $method, $url, $args );
	}

	/** Create every segment of the target folder. */
	private function ensure_folder() {
		$base = $this->dav_root() . '/files/' . rawurlencode( $this->get( 'username' ) );
		$cur  = '';
		foreach ( '' === $this->folder() ? array() : explode( '/', $this->folder() ) as $seg ) {
			$cur .= '/' . rawurlencode( $seg );
			$r    = $this->dav( 'MKCOL', $base . $cur );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			// 201 created, 405 already exists.
			if ( ! in_array( $r['code'], array( 201, 405 ), true ) ) {
				return WPOB_Http::error( $r );
			}
		}
		return true;
	}

	public function upload( $file, $name, array &$state, $deadline ) {
		$total = filesize( $file );
		$state['total'] = $total;

		if ( $total <= self::CHUNK_ABOVE ) {
			$ok = $this->ensure_folder();
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			$r = $this->dav( 'PUT', $this->files_url( $name ), array( 'Content-Type' => 'application/octet-stream' ), (string) file_get_contents( $file ), 300 );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			if ( $r['code'] >= 400 ) {
				return WPOB_Http::error( $r );
			}
			$state['sent'] = $total;
			return true;
		}

		$dest = $this->files_url( $name );
		$up   = $this->dav_root() . '/uploads/' . rawurlencode( $this->get( 'username' ) );

		if ( empty( $state['uid'] ) ) {
			$ok = $this->ensure_folder();
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			$uid = 'wpob-' . bin2hex( random_bytes( 8 ) );
			$r   = $this->dav( 'MKCOL', $up . '/' . $uid, array( 'Destination' => $dest ) );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			if ( $r['code'] >= 400 ) {
				return WPOB_Http::error( $r );
			}
			$state = array( 'uid' => $uid, 'chunk' => 1, 'offset' => 0, 'total' => $total, 'sent' => 0 );
			return false;
		}

		if ( $state['offset'] < $total ) {
			$len  = min( self::CHUNK_SIZE, $total - $state['offset'] );
			$data = self::read_chunk( $file, $state['offset'], $len );
			if ( false === $data || strlen( $data ) !== $len ) {
				return new WP_Error( 'wpob_nc', 'Could not read the local backup file.' );
			}
			$r = $this->dav( 'PUT', $up . '/' . $state['uid'] . '/' . sprintf( '%05d', $state['chunk'] ), array( 'Destination' => $dest, 'OC-Total-Length' => (string) $total ), $data, 300 );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			if ( $r['code'] >= 400 ) {
				return WPOB_Http::error( $r );
			}
			$state['offset'] += $len;
			$state['sent']    = $state['offset'];
			++$state['chunk'];
			return false;
		}

		// All chunks are in; assemble.
		$r = $this->dav( 'MOVE', $up . '/' . $state['uid'] . '/.file', array( 'Destination' => $dest, 'OC-Total-Length' => (string) $total, 'Overwrite' => 'T' ), null, 600 );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		if ( $r['code'] >= 400 ) {
			return WPOB_Http::error( $r );
		}
		return true;
	}

	public function list_files() {
		$body = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:getcontentlength/><d:getlastmodified/><d:resourcetype/></d:prop></d:propfind>';
		$r    = $this->dav( 'PROPFIND', $this->files_url(), array( 'Depth' => '1', 'Content-Type' => 'application/xml' ), $body );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		if ( 404 === $r['code'] ) {
			return array();
		}
		if ( $r['code'] >= 400 ) {
			return WPOB_Http::error( $r );
		}
		$prev = libxml_use_internal_errors( true );
		$xml  = simplexml_load_string( $r['body'], 'SimpleXMLElement', LIBXML_NONET );
		libxml_use_internal_errors( $prev );
		if ( ! $xml ) {
			return new WP_Error( 'wpob_nc', 'Unexpected response from the Nextcloud server.' );
		}
		$out = array();
		foreach ( $xml->children( 'DAV:' ) as $resp ) {
			$href = rawurldecode( (string) $resp->href );
			foreach ( $resp->propstat as $ps ) {
				$prop = $ps->prop;
				if ( isset( $prop->resourcetype->collection ) ) {
					continue;
				}
				$out[] = array(
					'name' => basename( rtrim( $href, '/' ) ),
					'size' => (int) $prop->getcontentlength,
					'time' => (int) strtotime( (string) $prop->getlastmodified ),
				);
				break;
			}
		}
		return $out;
	}

	public function delete( $name ) {
		$r = $this->dav( 'DELETE', $this->files_url( $name ) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		return $r['code'] >= 400 && 404 !== $r['code'] ? WPOB_Http::error( $r ) : true;
	}

	public function download( $name, $dest ) {
		return WPOB_Http::download( $this->files_url( $name ), $dest, $this->auth() );
	}
}
