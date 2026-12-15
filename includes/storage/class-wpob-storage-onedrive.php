<?php
defined( 'ABSPATH' ) || exit;

class WPOB_Storage_OneDrive extends WPOB_Storage_Graph {

	public function id() {
		return 'onedrive';
	}

	public function label() {
		return 'OneDrive';
	}

	public function description() {
		return __( 'Personal or work/school OneDrive (Microsoft Graph).', 'wp-open-backup' );
	}

	public function fields() {
		return array_merge(
			$this->oauth_fields(),
			array(
				array( 'key' => 'tenant', 'label' => __( 'Tenant', 'wp-open-backup' ), 'type' => 'text', 'default' => 'common', 'help' => __( '"common" works for multi-tenant apps (personal + work). Use your tenant ID for single-tenant apps.', 'wp-open-backup' ) ),
				array( 'key' => 'folder', 'label' => __( 'Folder', 'wp-open-backup' ), 'type' => 'text', 'default' => 'WP-Open-Backup', 'help' => __( 'Created automatically. Sub-folders like Backups/Site1 are fine.', 'wp-open-backup' ) ),
			)
		);
	}

	public function help() {
		return '<ol><li>' . esc_html__( 'In the Microsoft Entra admin center (portal.azure.com → App registrations) create a new registration.', 'wp-open-backup' ) . '</li>'
			. '<li>' . esc_html__( 'Supported account types: choose one that includes personal accounts if you use a personal OneDrive.', 'wp-open-backup' ) . '</li>'
			. '<li>' . esc_html__( 'Add a Web redirect URI with the value shown below.', 'wp-open-backup' ) . '</li>'
			. '<li>' . esc_html__( 'API permissions → Microsoft Graph → Delegated: Files.ReadWrite and offline_access.', 'wp-open-backup' ) . '</li>'
			. '<li>' . esc_html__( 'Certificates & secrets → new client secret. Paste the Application (client) ID and the secret value here.', 'wp-open-backup' ) . '</li></ol>';
	}

	protected function scopes() {
		return 'offline_access Files.ReadWrite';
	}

	protected function drive_base() {
		return 'https://graph.microsoft.com/v1.0/me/drive';
	}
}
