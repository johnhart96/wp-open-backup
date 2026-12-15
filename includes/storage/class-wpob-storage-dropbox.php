<?php
defined( 'ABSPATH' ) || exit;

class WPOB_Storage_Dropbox extends WPOB_Storage_OAuth {

	public function id() {
		return 'dropbox';
	}

	public function label() {
		return 'Dropbox';
	}

	public function description() {
		return __( 'Stores backups in your Dropbox (app folder or full access).', 'wp-open-backup' );
	}

	public function fields() {
		return array_merge(
			$this->oauth_fields(),
			array( array( 'key' => 'folder', 'label' => __( 'Folder', 'wp-open-backup' ), 'type' => 'text', 'default' => 'WP-Open-Backup', 'help' => __( 'Relative to your app folder (or Dropbox root for full-access apps).', 'wp-open-backup' ) ) )
		);
	}

	public function help() {
		return '<ol><li>' . esc_html__( 'Open dropbox.com/developers/apps and create an app: Scoped access, then "App folder" access (recommended).', 'wp-open-backup' ) . '</li>'
			. '<li>' . esc_html__( 'Permissions tab: enable files.metadata.read, files.content.read and files.content.write, then Submit.', 'wp-open-backup' ) . '</li>'
			. '<li>' . esc_html__( 'Settings tab: add the redirect URI shown below. Copy the App key and App secret here.', 'wp-open-backup' ) . '</li></ol>';
	}

	protected function auth_endpoint() {
		return 'https://www.dropbox.com/oauth2/authorize';
	}

	protected function token_endpoint() {
		return 'https://api.dropboxapi.com/oauth2/token';
	}

	protected function scopes() {
		return 'files.metadata.read files.content.read files.content.write';
	}

	protected function auth_params() {
		return array( 'token_access_type' => 'offline' );
	}

	private function path( $name = '' ) {
		return '/' . trim( $this->folder() . '/' . $name, '/' );
	}

	public function upload( $file, $name, array &$state, $deadline ) {
		$total  = filesize( $file );
		$offset = isset( $state['offset'] ) ? (int) $state['offset'] : 0;
		$len    = min( self::CHUNK, $total - $offset );
		$data   = self::read_chunk( $file, $offset, $len );
		if ( false === $data || strlen( $data ) !== $len ) {
			return new WP_Error( 'wpob_dropbox', 'Could not read the local backup file.' );
		}
		$state['total'] = $total;
		$last           = ( $offset + $len ) >= $total;
		$commit         = array( 'path' => $this->path( $name ), 'mode' => 'overwrite', 'autorename' => false, 'mute' => true );
		$hdr            = array( 'Content-Type' => 'application/octet-stream' );
		$opts           = array( 'body' => $data, 'timeout' => 300 );

		if ( 0 === $offset && $last ) {
			$hdr['Dropbox-API-Arg'] = wp_json_encode( $commit );
			$r = $this->api( 'POST', 'https://content.dropboxapi.com/2/files/upload', $opts + array( 'headers' => $hdr ) );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			$state['sent'] = $total;
			return true;
		}
		if ( 0 === $offset ) {
			$hdr['Dropbox-API-Arg'] = wp_json_encode( array( 'close' => false ) );
			$r = $this->api( 'POST', 'https://content.dropboxapi.com/2/files/upload_session/start', $opts + array( 'headers' => $hdr ) );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			$d = json_decode( $r['body'], true );
			if ( empty( $d['session_id'] ) ) {
				return new WP_Error( 'wpob_dropbox', 'Dropbox did not return an upload session.' );
			}
			$state['session'] = $d['session_id'];
			$state['offset']  = $len;
			$state['sent']    = $len;
			return false;
		}
		$cursor = array( 'session_id' => $state['session'], 'offset' => $offset );
		if ( $last ) {
			$hdr['Dropbox-API-Arg'] = wp_json_encode( array( 'cursor' => $cursor, 'commit' => $commit ) );
			$r = $this->api( 'POST', 'https://content.dropboxapi.com/2/files/upload_session/finish', $opts + array( 'headers' => $hdr ) );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			$state['sent'] = $total;
			return true;
		}
		$hdr['Dropbox-API-Arg'] = wp_json_encode( array( 'cursor' => $cursor, 'close' => false ) );
		$r = $this->api( 'POST', 'https://content.dropboxapi.com/2/files/upload_session/append_v2', $opts + array( 'headers' => $hdr ) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$state['offset'] = $offset + $len;
		$state['sent']   = $state['offset'];
		return false;
	}

	public function list_files() {
		$path = '/' === $this->path() ? '' : $this->path();
		$d    = $this->api_json( 'POST', 'https://api.dropboxapi.com/2/files/list_folder', array( 'path' => $path, 'limit' => 2000 ) );
		$out  = array();
		while ( true ) {
			if ( is_wp_error( $d ) ) {
				return false !== strpos( $d->get_error_message(), 'not_found' ) ? array() : $d;
			}
			foreach ( (array) ( $d['entries'] ?? array() ) as $e ) {
				if ( 'file' === ( $e['.tag'] ?? '' ) ) {
					$out[] = array( 'name' => $e['name'], 'size' => (int) $e['size'], 'time' => strtotime( $e['server_modified'] ) );
				}
			}
			if ( empty( $d['has_more'] ) ) {
				return $out;
			}
			$d = $this->api_json( 'POST', 'https://api.dropboxapi.com/2/files/list_folder/continue', array( 'cursor' => $d['cursor'] ) );
		}
	}

	public function delete( $name ) {
		$d = $this->api_json( 'POST', 'https://api.dropboxapi.com/2/files/delete_v2', array( 'path' => $this->path( $name ) ) );
		return is_wp_error( $d ) ? $d : true;
	}

	public function download( $name, $dest ) {
		$token = $this->access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		return WPOB_Http::download(
			'https://content.dropboxapi.com/2/files/download',
			$dest,
			array( 'Authorization' => 'Bearer ' . $token, 'Dropbox-API-Arg' => wp_json_encode( array( 'path' => $this->path( $name ) ) ) ),
			'POST'
		);
	}
}
