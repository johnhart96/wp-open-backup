<?php
defined( 'ABSPATH' ) || exit;

/**
 * Admin screens and admin-post handlers.
 */
class WPOB_Admin {

	const SLUG = 'wp-open-backup';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WPOB_FILE ), array( __CLASS__, 'action_links' ) );

		foreach ( array( 'save_settings', 'save_storage', 'download', 'download_installer', 'oauth_start', 'oauth_callback', 'upload', 'clear_log' ) as $a ) {
			add_action( 'admin_post_wpob_' . $a, array( __CLASS__, $a ) );
		}
	}

	public static function menu() {
		add_menu_page( 'WP Open Backup', 'Open Backup', 'manage_options', self::SLUG, array( __CLASS__, 'render' ), 'dashicons-backup', 80 );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Backups', 'wp-open-backup' ) . '</a>' );
		return $links;
	}

	public static function url( $tab = 'backups', array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG, 'tab' => $tab ), $args ), admin_url( 'admin.php' ) );
	}

	public static function assets( $hook ) {
		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'wpob-admin', WPOB_URL . 'assets/admin.css', array(), WPOB_VERSION );
		wp_enqueue_script( 'wpob-admin', WPOB_URL . 'assets/admin.js', array(), WPOB_VERSION, true );
		wp_localize_script(
			'wpob-admin',
			'wpobData',
			array(
				'ajax'     => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'wpob' ),
				'loginUrl' => wp_login_url( self::url() ),
				'i18n'     => array(
					'confirmDelete'  => __( 'Delete this backup from this server? Copies on cloud storage are not affected.', 'wp-open-backup' ),
					'confirmDelRemote' => __( 'Delete this file from the remote storage?', 'wp-open-backup' ),
					'confirmCancel'  => __( 'Cancel the running job?', 'wp-open-backup' ),
					'disconnected'   => __( 'Disconnected.', 'wp-open-backup' ),
					'working'        => __( 'Working…', 'wp-open-backup' ),
					'networkError'   => __( 'Lost contact with the server; retrying…', 'wp-open-backup' ),
					'giveUp'         => __( 'Could not reach the server. The job may still be running: reload the page to check.', 'wp-open-backup' ),
					'noRemote'       => __( 'No backups found in this location.', 'wp-open-backup' ),
					'download'       => __( 'Download to server', 'wp-open-backup' ),
					'downloaded'     => __( 'On this server', 'wp-open-backup' ),
					'delete'         => __( 'Delete', 'wp-open-backup' ),
					'pickStorage'    => __( 'Choose at least one storage.', 'wp-open-backup' ),
					'confirmRestore' => __( 'Tick the confirmation box to continue.', 'wp-open-backup' ),
					'reloading'      => __( 'Done. Reloading…', 'wp-open-backup' ),
					'relogin'        => __( 'Restore complete. Redirecting to the login page…', 'wp-open-backup' ),
				),
			)
		);
	}

	/* ------------------------------------------------------------------ *
	 * Rendering
	 * ------------------------------------------------------------------ */

	public static function tabs() {
		return array(
			'backups'  => __( 'Backups', 'wp-open-backup' ),
			'schedule' => __( 'Schedule', 'wp-open-backup' ),
			'storage'  => __( 'Storage', 'wp-open-backup' ),
			'settings' => __( 'Settings', 'wp-open-backup' ),
			'logs'     => __( 'Logs', 'wp-open-backup' ),
		);
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wp-open-backup' ) );
		}
		$tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'backups'; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! isset( self::tabs()[ $tab ] ) ) {
			$tab = 'backups';
		}
		include WPOB_DIR . 'admin/views/page.php';
	}

	/** Environment checks shown at the top of the Backups tab. */
	public static function system_checks() {
		$out = array();
		if ( ! class_exists( 'ZipArchive' ) ) {
			$out[] = array( 'warning', __( 'The PHP ZipArchive extension is missing. Backups can be created, but restoring (and the migration installer) needs it.', 'wp-open-backup' ) );
		}
		if ( ! function_exists( 'deflate_init' ) ) {
			$out[] = array( 'warning', __( 'PHP zlib streaming is unavailable, so archives will be uncompressed.', 'wp-open-backup' ) );
		}
		$free = @disk_free_space( WPOB_Paths::base() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false !== $free && $free < 500 * MB_IN_BYTES ) {
			/* translators: placeholders are values filled in at runtime (names, counts, sizes). */
			$out[] = array( 'warning', sprintf( __( 'Only %s of free disk space remains for backups.', 'wp-open-backup' ), size_format( $free ) ) );
		}
		if ( ! wp_is_writable( WPOB_Paths::base() ) ) {
			$out[] = array( 'error', __( 'The backup directory is not writable.', 'wp-open-backup' ) );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ *
	 * admin-post helpers
	 * ------------------------------------------------------------------ */

	private static function authorize( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wp-open-backup' ), 403 );
		}
		check_admin_referer( $action );
	}

	private static function back( $tab, $msg = '', $type = 'success', array $extra = array() ) {
		if ( '' !== $msg ) {
			$extra['wpob_msg']  = rawurlencode( $msg );
			$extra['wpob_type'] = $type;
		}
		wp_safe_redirect( self::url( $tab, $extra ) );
		exit;
	}

	private static function in( $key, $default = '' ) {
		return isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : $default; // phpcs:ignore WordPress.Security
	}

	/* ------------------------------------------------------------------ *
	 * Settings
	 * ------------------------------------------------------------------ */

	public static function save_settings() {
		self::authorize( 'wpob_save_settings' );
		$tab = 'schedule' === self::in( 'tab' ) ? 'schedule' : 'settings';
		$new = array();

		if ( 'settings' === $tab ) {
			$new = array(
				'retention_local'       => max( 0, (int) self::in( 'retention_local', 5 ) ),
				'retention_remote'      => max( 0, (int) self::in( 'retention_remote', 10 ) ),
				'delete_local_after_up' => (int) ! empty( self::in( 'delete_local_after_up' ) ),
				'exclude_paths'         => sanitize_textarea_field( self::in( 'exclude_paths' ) ),
				'exclude_ext'           => sanitize_text_field( self::in( 'exclude_ext' ) ),
				'exclude_tables'        => sanitize_textarea_field( self::in( 'exclude_tables' ) ),
				'max_file_mb'           => max( 0, (int) self::in( 'max_file_mb' ) ),
				'db_all_tables'         => (int) ! empty( self::in( 'db_all_tables' ) ),
				'compress_level'        => max( 0, min( 9, (int) self::in( 'compress_level', 6 ) ) ),
				'step_seconds'          => max( 5, min( 25, (int) self::in( 'step_seconds', 15 ) ) ),
				'notify_email'          => sanitize_text_field( self::in( 'notify_email' ) ),
				'notify_on'             => in_array( self::in( 'notify_on' ), array( 'never', 'failure', 'always' ), true ) ? self::in( 'notify_on' ) : 'failure',
				'delete_data_uninstall' => (int) ! empty( self::in( 'delete_data_uninstall' ) ),
			);
		} else {
			$freq  = self::in( 'schedule_frequency', 'daily' );
			$time  = preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', self::in( 'schedule_time' ) ) ? self::in( 'schedule_time' ) : '02:00';
			$scope = in_array( self::in( 'schedule_scope' ), array( 'full', 'db', 'files' ), true ) ? self::in( 'schedule_scope' ) : 'full';
			$new   = array(
				'schedule_enabled'   => (int) ! empty( self::in( 'schedule_enabled' ) ),
				'schedule_frequency' => in_array( $freq, array( 'hourly', 'twicedaily', 'daily', 'weekly', 'monthly' ), true ) ? $freq : 'daily',
				'schedule_time'      => $time,
				'schedule_weekday'   => max( 0, min( 6, (int) self::in( 'schedule_weekday', 1 ) ) ),
				'schedule_monthday'  => max( 1, min( 28, (int) self::in( 'schedule_monthday', 1 ) ) ),
				'schedule_scope'     => $scope,
				'schedule_storages'  => array_values( array_intersect( array_map( 'sanitize_key', (array) self::in( 'schedule_storages', array() ) ), WPOB_Storage::ids() ) ),
			);
		}
		WPOB_Settings::update( $new );
		if ( 'schedule' === $tab ) {
			WPOB_Scheduler::reschedule();
		}
		self::back( $tab, __( 'Settings saved.', 'wp-open-backup' ) );
	}

	public static function save_storage() {
		self::authorize( 'wpob_save_storage' );
		$storage = WPOB_Storage::get_instance( sanitize_key( self::in( 'storage' ) ) );
		if ( ! $storage ) {
			self::back( 'storage', __( 'Unknown storage.', 'wp-open-backup' ), 'error' );
		}
		$old  = $storage->config();
		$data = array();
		$in   = (array) self::in( 'wpob', array() );
		foreach ( $storage->fields() as $f ) {
			$k   = $f['key'];
			$val = isset( $in[ $k ] ) ? $in[ $k ] : '';
			switch ( $f['type'] ) {
				case 'checkbox':
					$data[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
					break;
				case 'number':
					$data[ $k ] = (int) $val;
					break;
				case 'url':
					$data[ $k ] = esc_url_raw( trim( $val ) );
					break;
				case 'password':
					$data[ $k ] = '' !== trim( $val ) ? trim( $val ) : ( isset( $old[ $k ] ) ? $old[ $k ] : '' );
					break;
				default:
					$data[ $k ] = sanitize_text_field( $val );
			}
		}
		WPOB_Settings::save_storage( $storage->id(), $data, $storage->secret_keys() );
		delete_option( 'wpob_cache_' . $storage->id() );
		// Different app credentials invalidate the old tokens.
		if ( $storage->is_oauth() && ( ( $old['client_id'] ?? '' ) !== $data['client_id'] || ( $old['client_secret'] ?? '' ) !== $data['client_secret'] ) ) {
			WPOB_Settings::delete_tokens( $storage->id() );
		}
		/* translators: placeholders are values filled in at runtime (names, counts, sizes). */
		self::back( 'storage', sprintf( __( '%s settings saved.', 'wp-open-backup' ), $storage->label() ), 'success', array( 'open' => $storage->id() ) );
	}

	public static function clear_log() {
		self::authorize( 'wpob_clear_log' );
		WPOB_Logger::clear();
		self::back( 'logs', __( 'Log cleared.', 'wp-open-backup' ) );
	}

	/* ------------------------------------------------------------------ *
	 * Downloads
	 * ------------------------------------------------------------------ */

	public static function download() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '', 403 );
		}
		check_admin_referer( 'wpob_download' );
		$name = isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : '';
		$path = WPOB_Paths::backup_file( $name );
		if ( ! $path || ! is_file( $path ) ) {
			wp_die( esc_html__( 'File not found.', 'wp-open-backup' ), 404 );
		}
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		$fh = fopen( $path, 'rb' );
		while ( $fh && ! feof( $fh ) ) {
			echo fread( $fh, 1048576 ); // phpcs:ignore WordPress.Security.EscapeOutput
			flush();
		}
		exit;
	}

	public static function download_installer() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '', 403 );
		}
		check_admin_referer( 'wpob_download_installer' );
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/x-httpd-php' );
		header( 'Content-Disposition: attachment; filename="installer.php"' );
		readfile( WPOB_DIR . 'installer/installer.php.txt' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/* ------------------------------------------------------------------ *
	 * Upload an archive made elsewhere
	 * ------------------------------------------------------------------ */

	public static function upload() {
		self::authorize( 'wpob_upload' );
		$f = isset( $_FILES['backup_file'] ) ? $_FILES['backup_file'] : null; // phpcs:ignore WordPress.Security
		if ( ! $f || UPLOAD_ERR_OK !== (int) $f['error'] ) {
			self::back( 'backups', __( 'Upload failed. The file may exceed the server upload limit; copy it into the backup folder by FTP instead.', 'wp-open-backup' ), 'error' );
		}
		if ( ! is_uploaded_file( $f['tmp_name'] ) ) {
			self::back( 'backups', __( 'Invalid upload.', 'wp-open-backup' ), 'error' );
		}
		$m = WPOB_Restore_Job::read_manifest( $f['tmp_name'] );
		if ( is_wp_error( $m ) ) {
			self::back( 'backups', $m->get_error_message(), 'error' );
		}
		$host = trim( preg_replace( '/[^A-Za-z0-9-]+/', '-', (string) wp_parse_url( $m['home_url'], PHP_URL_HOST ) ), '-' );
		$ts   = strtotime( $m['created'] ) ?: time();
		$name = sprintf( '%s_%s_%s_%s.zip', $host ? substr( $host, 0, 40 ) : 'site', gmdate( 'Y-m-d_His', $ts ), in_array( $m['scope'], array( 'full', 'db', 'files' ), true ) ? $m['scope'] : 'full', bin2hex( random_bytes( 4 ) ) );
		$dest = WPOB_Paths::base() . '/' . $name;
		if ( ! move_uploaded_file( $f['tmp_name'], $dest ) ) {
			self::back( 'backups', __( 'Could not store the uploaded file.', 'wp-open-backup' ), 'error' );
		}
		WPOB_Backup_Job::write_meta(
			array(
				'name'     => $name,
				'size'     => filesize( $dest ),
				'created'  => $ts,
				'scope'    => $m['scope'],
				'key'      => '',
				'site_url' => $m['site_url'],
				'trigger'  => 'upload',
				'uploads'  => array(),
			)
		);
		WPOB_Logger::log( 'Backup uploaded: ' . $name );
		self::back( 'backups', __( 'Backup uploaded. You can restore it from the list below.', 'wp-open-backup' ) );
	}

	/* ------------------------------------------------------------------ *
	 * OAuth
	 * ------------------------------------------------------------------ */

	public static function oauth_start() {
		self::authorize( 'wpob_oauth_start' );
		$s = WPOB_Storage::get_instance( isset( $_GET['storage'] ) ? sanitize_key( $_GET['storage'] ) : '' ); // phpcs:ignore WordPress.Security
		if ( ! $s instanceof WPOB_Storage_OAuth || ! $s->is_configured() ) {
			self::back( 'storage', __( 'Save the client ID and secret first.', 'wp-open-backup' ), 'error' );
		}
		wp_redirect( $s->authorize_url() ); // phpcs:ignore WordPress.Security.SafeRedirect -- external provider.
		exit;
	}

	public static function oauth_callback() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '', 403 );
		}
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$ctx   = $state ? get_transient( 'wpob_oauth_' . $state ) : false;
		if ( ! is_array( $ctx ) || (int) $ctx['user'] !== get_current_user_id() ) {
			self::back( 'storage', __( 'The authorisation request expired or was invalid. Please try again.', 'wp-open-backup' ), 'error' );
		}
		delete_transient( 'wpob_oauth_' . $state );
		$s = WPOB_Storage::get_instance( $ctx['id'] );
		if ( ! empty( $_GET['error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$desc = isset( $_GET['error_description'] ) ? sanitize_text_field( wp_unslash( $_GET['error_description'] ) ) : sanitize_text_field( wp_unslash( $_GET['error'] ) ); // phpcs:ignore WordPress.Security
			/* translators: placeholders are values filled in at runtime (names, counts, sizes). */
			self::back( 'storage', sprintf( __( 'Authorisation was refused: %s', 'wp-open-backup' ), $desc ), 'error', array( 'open' => $ctx['id'] ) );
		}
		$code = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$r    = $s instanceof WPOB_Storage_OAuth ? $s->handle_callback( $code ) : new WP_Error( 'x', 'Unknown storage' );
		if ( is_wp_error( $r ) ) {
			self::back( 'storage', $r->get_error_message(), 'error', array( 'open' => $ctx['id'] ) );
		}
		/* translators: placeholders are values filled in at runtime (names, counts, sizes). */
		self::back( 'storage', sprintf( __( '%s connected.', 'wp-open-backup' ), $s->label() ), 'success', array( 'open' => $ctx['id'] ) );
	}

	/* ------------------------------------------------------------------ *
	 * View helpers
	 * ------------------------------------------------------------------ */

	public static function field( WPOB_Storage $storage, array $f ) {
		$cfg   = $storage->config();
		$key   = $f['key'];
		$val   = isset( $cfg[ $key ] ) ? $cfg[ $key ] : ( $f['default'] ?? '' );
		$name  = 'wpob[' . $key . ']';
		$id    = 'wpob-' . $storage->id() . '-' . $key;
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $f['label'] ) . ( ! empty( $f['required'] ) ? ' <span class="wpob-req">*</span>' : '' ) . '</label></th><td>';
		switch ( $f['type'] ) {
			case 'checkbox':
				printf( '<label><input type="checkbox" id="%s" name="%s" value="1" %s> %s</label>', esc_attr( $id ), esc_attr( $name ), checked( ! empty( $val ), true, false ), esc_html__( 'Enabled', 'wp-open-backup' ) );
				break;
			case 'password':
				printf( '<input type="password" class="regular-text" id="%s" name="%s" value="" autocomplete="new-password" placeholder="%s">', esc_attr( $id ), esc_attr( $name ), '' !== (string) $val ? esc_attr__( '•••••••• (saved; leave blank to keep)', 'wp-open-backup' ) : '' );
				break;
			default:
				printf( '<input type="%s" class="regular-text" id="%s" name="%s" value="%s">', esc_attr( 'number' === $f['type'] ? 'number' : ( 'url' === $f['type'] ? 'url' : 'text' ) ), esc_attr( $id ), esc_attr( $name ), esc_attr( $val ) );
		}
		if ( ! empty( $f['help'] ) ) {
			echo '<p class="description">' . esc_html( $f['help'] ) . '</p>';
		}
		echo '</td></tr>';
	}
}
