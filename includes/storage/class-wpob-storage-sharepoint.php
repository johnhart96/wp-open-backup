<?php
defined( 'ABSPATH' ) || exit;

class WPOB_Storage_SharePoint extends WPOB_Storage_Graph {

	public function id() {
		return 'sharepoint';
	}

	public function label() {
		return 'SharePoint';
	}

	public function description() {
		return __( 'A document library on a SharePoint Online site (Microsoft Graph).', 'wp-open-backup' );
	}

	public function fields() {
		return array_merge(
			$this->oauth_fields(),
			array(
				array( 'key' => 'tenant', 'label' => __( 'Tenant', 'wp-open-backup' ), 'type' => 'text', 'default' => 'organizations', 'help' => __( 'Your tenant ID or domain (e.g. contoso.onmicrosoft.com), or "organizations".', 'wp-open-backup' ) ),
				array( 'key' => 'site_url', 'label' => __( 'Site URL', 'wp-open-backup' ), 'type' => 'url', 'required' => true, 'help' => __( 'e.g. https://contoso.sharepoint.com/sites/Team', 'wp-open-backup' ) ),
				array( 'key' => 'library', 'label' => __( 'Document library', 'wp-open-backup' ), 'type' => 'text', 'help' => __( 'Optional. Defaults to the site\'s main "Documents" library.', 'wp-open-backup' ) ),
				array( 'key' => 'folder', 'label' => __( 'Folder', 'wp-open-backup' ), 'type' => 'text', 'default' => 'WP-Open-Backup' ),
			)
		);
	}

	public function help() {
		return '<ol><li>' . esc_html__( 'Register an app as described for OneDrive, with a Web redirect URI of the value shown below.', 'wp-open-backup' ) . '</li>'
			. '<li>' . esc_html__( 'Delegated Graph permissions: Sites.ReadWrite.All, Files.ReadWrite.All, offline_access. A tenant admin must grant consent for the Sites/Files .All scopes.', 'wp-open-backup' ) . '</li>'
			. '<li>' . esc_html__( 'The account that authorises needs edit rights on the target library.', 'wp-open-backup' ) . '</li></ol>';
	}

	protected function scopes() {
		return 'offline_access Sites.ReadWrite.All Files.ReadWrite.All';
	}

	/** Resolve site + library once, then cache the drive id. */
	protected function drive_base() {
		$site = rtrim( (string) $this->get( 'site_url' ), '/' );
		$lib  = (string) $this->get( 'library' );
		$key  = md5( $site . '|' . $lib );
		$id   = WPOB_Settings::cache( $this->id(), 'drive_' . $key );
		if ( $id ) {
			return 'https://graph.microsoft.com/v1.0/drives/' . rawurlencode( $id );
		}

		$parts = wp_parse_url( $site );
		if ( empty( $parts['host'] ) ) {
			return new WP_Error( 'wpob_sp', __( 'Invalid SharePoint site URL.', 'wp-open-backup' ) );
		}
		$path = isset( $parts['path'] ) ? rtrim( $parts['path'], '/' ) : '';
		$d    = $this->api_json( 'GET', 'https://graph.microsoft.com/v1.0/sites/' . $parts['host'] . ( '' === $path ? '' : ':' . self::enc_path( $path ) ) . '?$select=id' );
		if ( is_wp_error( $d ) ) {
			return $d;
		}
		if ( empty( $d['id'] ) ) {
			return new WP_Error( 'wpob_sp', __( 'SharePoint site not found.', 'wp-open-backup' ) );
		}
		$drives = $this->api_json( 'GET', 'https://graph.microsoft.com/v1.0/sites/' . rawurlencode( $d['id'] ) . '/drives?$select=id,name' );
		if ( is_wp_error( $drives ) ) {
			return $drives;
		}
		$found = null;
		foreach ( (array) ( $drives['value'] ?? array() ) as $drive ) {
			if ( '' !== $lib ? 0 === strcasecmp( $drive['name'], $lib ) : in_array( $drive['name'], array( 'Documents', 'Shared Documents' ), true ) ) {
				$found = $drive['id'];
				break;
			}
		}
		if ( ! $found && '' === $lib && ! empty( $drives['value'][0]['id'] ) ) {
			$found = $drives['value'][0]['id'];
		}
		if ( ! $found ) {
			return new WP_Error( 'wpob_sp', __( 'Document library not found on that site.', 'wp-open-backup' ) );
		}
		WPOB_Settings::cache( $this->id(), 'drive_' . $key, $found );
		return 'https://graph.microsoft.com/v1.0/drives/' . rawurlencode( $found );
	}
}
