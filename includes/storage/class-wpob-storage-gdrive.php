<?php
defined( 'ABSPATH' ) || exit;

class WPOB_Storage_GDrive extends WPOB_Storage_OAuth {

	const CHUNK_SIZE = 8388608; // Must be a multiple of 256 KiB.

	public function id() {
		return 'gdrive';
	}

	public function label() {
		return 'Google Drive';
	}

	public function description() {
		return __( 'Stores backups in a folder of your Google Drive.', 'wp-open-backup' );
	}

	public function fields() {
		return array_merge(
			$this->oauth_fields(),
			array( array( 'key' => 'folder', 'label' => __( 'Folder', 'wp-open-backup' ), 'type' => 'text', 'default' => 'WP-Open-Backup', 'help' => __( 'Created automatically in My Drive.', 'wp-open-backup' ) ) )
		);
	}

	public function help() {
		return '<ol><li>' . esc_html__( 'In Google Cloud Console create a project and enable the Google Drive API.', 'wp-open-backup' ) . '</li>'
			. '<li>' . esc_html__( 'Configure the OAuth consent screen (External is fine; add yourself as a test user, or publish the app).', 'wp-open-backup' ) . '</li>'
			. '<li>' . esc_html__( 'Credentials → Create OAuth client ID → Web application, with the authorised redirect URI shown below.', 'wp-open-backup' ) . '</li>'
			. '<li>' . esc_html__( 'Paste the client ID and secret here. Only the drive.file scope is requested: the plugin can see only files it created.', 'wp-open-backup' ) . '</li></ol>';
	}

	protected function auth_endpoint() {
		return 'https://accounts.google.com/o/oauth2/v2/auth';
	}

	protected function token_endpoint() {
		return 'https://oauth2.googleapis.com/token';
	}

	protected function scopes() {
		return 'https://www.googleapis.com/auth/drive.file';
	}

	protected function auth_params() {
		return array( 'access_type' => 'offline', 'prompt' => 'consent' );
	}

	private static function q( $s ) {
		return str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $s );
	}

	/** Find or create the (possibly nested) target folder; returns its id. */
	private function folder_id() {
		$path   = $this->folder();
		$cached = WPOB_Settings::cache( $this->id(), 'folder' );
		if ( is_array( $cached ) && $cached['path'] === $path ) {
			return $cached['id'];
		}
		$parent = 'root';
		foreach ( '' === $path ? array() : explode( '/', $path ) as $seg ) {
			$q = sprintf( "name = '%s' and mimeType = 'application/vnd.google-apps.folder' and '%s' in parents and trashed = false", self::q( $seg ), $parent );
			$d = $this->api_json( 'GET', 'https://www.googleapis.com/drive/v3/files?' . http_build_query( array( 'q' => $q, 'fields' => 'files(id)', 'pageSize' => 1 ) ) );
			if ( is_wp_error( $d ) ) {
				return $d;
			}
			if ( ! empty( $d['files'][0]['id'] ) ) {
				$parent = $d['files'][0]['id'];
				continue;
			}
			$d = $this->api_json( 'POST', 'https://www.googleapis.com/drive/v3/files?fields=id', array( 'name' => $seg, 'mimeType' => 'application/vnd.google-apps.folder', 'parents' => array( $parent ) ) );
			if ( is_wp_error( $d ) ) {
				return $d;
			}
			$parent = $d['id'];
		}
		WPOB_Settings::cache( $this->id(), 'folder', array( 'path' => $path, 'id' => $parent ) );
		return $parent;
	}

	public function upload( $file, $name, array &$state, $deadline ) {
		$total = filesize( $file );
		if ( empty( $state['url'] ) ) {
			$folder = $this->folder_id();
			if ( is_wp_error( $folder ) ) {
				return $folder;
			}
			$r = $this->api(
				'POST',
				'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&fields=id',
				array(
					'headers' => array(
						'Content-Type'            => 'application/json; charset=UTF-8',
						'X-Upload-Content-Type'   => 'application/octet-stream',
						'X-Upload-Content-Length' => (string) $total,
					),
					'body'    => wp_json_encode( array( 'name' => $name, 'parents' => array( $folder ) ) ),
				)
			);
			if ( is_wp_error( $r ) ) {
				if ( 404 === ( $r->get_error_data()['status'] ?? 0 ) ) {
					WPOB_Settings::cache( $this->id(), 'folder', false ); // Folder was deleted; re-resolve next time.
				}
				return $r;
			}
			$loc = isset( $r['headers']['location'] ) ? $r['headers']['location'] : '';
			if ( ! $loc ) {
				return new WP_Error( 'wpob_gdrive', 'Google Drive did not return an upload session.' );
			}
			$state = array( 'url' => $loc, 'offset' => 0, 'total' => $total, 'sent' => 0 );
			return false;
		}

		$offset = (int) $state['offset'];
		$len    = min( self::CHUNK_SIZE, $total - $offset );
		$data   = self::read_chunk( $file, $offset, $len );
		if ( false === $data || strlen( $data ) !== $len ) {
			return new WP_Error( 'wpob_gdrive', 'Could not read the local backup file.' );
		}
		$r = WPOB_Http::request(
			'PUT',
			$state['url'],
			array(
				'headers'     => array( 'Content-Range' => $len > 0 ? sprintf( 'bytes %d-%d/%d', $offset, $offset + $len - 1, $total ) : 'bytes */0' ),
				'body'        => $data,
				'timeout'     => 300,
				'redirection' => 0,
			)
		);
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		if ( 200 === $r['code'] || 201 === $r['code'] ) {
			$state['sent'] = $total;
			return true;
		}
		if ( 308 === $r['code'] ) {
			$next = $offset + $len;
			if ( ! empty( $r['headers']['range'] ) && preg_match( '/bytes=0-(\d+)/', $r['headers']['range'], $m ) ) {
				$next = (int) $m[1] + 1;
			}
			$state['offset'] = $next;
			$state['sent']   = $next;
			return false;
		}
		return WPOB_Http::error( $r );
	}

	private function find( $name ) {
		$folder = $this->folder_id();
		if ( is_wp_error( $folder ) ) {
			return $folder;
		}
		$q = sprintf( "name = '%s' and '%s' in parents and trashed = false", self::q( $name ), $folder );
		$d = $this->api_json( 'GET', 'https://www.googleapis.com/drive/v3/files?' . http_build_query( array( 'q' => $q, 'fields' => 'files(id)', 'pageSize' => 1 ) ) );
		if ( is_wp_error( $d ) ) {
			return $d;
		}
		return ! empty( $d['files'][0]['id'] ) ? $d['files'][0]['id'] : new WP_Error( 'wpob_gdrive', 'File not found on Google Drive.' );
	}

	public function list_files() {
		$folder = $this->folder_id();
		if ( is_wp_error( $folder ) ) {
			return $folder;
		}
		$out   = array();
		$token = '';
		do {
			$args = array( 'q' => sprintf( "'%s' in parents and trashed = false", $folder ), 'fields' => 'nextPageToken,files(id,name,size,createdTime)', 'pageSize' => 1000 );
			if ( $token ) {
				$args['pageToken'] = $token;
			}
			$d = $this->api_json( 'GET', 'https://www.googleapis.com/drive/v3/files?' . http_build_query( $args ) );
			if ( is_wp_error( $d ) ) {
				return $d;
			}
			foreach ( (array) ( $d['files'] ?? array() ) as $f ) {
				$out[] = array( 'name' => $f['name'], 'size' => (int) ( $f['size'] ?? 0 ), 'time' => strtotime( $f['createdTime'] ) );
			}
			$token = $d['nextPageToken'] ?? '';
		} while ( $token );
		return $out;
	}

	public function delete( $name ) {
		$id = $this->find( $name );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$r = $this->api( 'DELETE', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode( $id ) );
		return is_wp_error( $r ) ? $r : true;
	}

	public function download( $name, $dest ) {
		$id = $this->find( $name );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$token = $this->access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		return WPOB_Http::download( 'https://www.googleapis.com/drive/v3/files/' . rawurlencode( $id ) . '?alt=media', $dest, array( 'Authorization' => 'Bearer ' . $token ) );
	}
}
