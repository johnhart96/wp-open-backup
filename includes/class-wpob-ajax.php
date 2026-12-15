<?php
defined( 'ABSPATH' ) || exit;

class WPOB_Ajax {

	public static function init() {
		$priv = array( 'start_backup', 'start_restore', 'status', 'cancel', 'delete_backup', 'test_storage', 'disconnect', 'remote_list', 'remote_download', 'remote_delete', 'push_backup' );
		foreach ( $priv as $a ) {
			add_action( 'wp_ajax_wpob_' . $a, array( __CLASS__, $a ) );
		}
		// Job steps are authorised by the job token: a restore can replace the
		// users table, which would otherwise invalidate the session mid-way.
		add_action( 'wp_ajax_wpob_step', array( __CLASS__, 'step' ) );
		add_action( 'wp_ajax_nopriv_wpob_step', array( __CLASS__, 'step' ) );
	}

	private static function guard() {
		if ( ! check_ajax_referer( 'wpob', 'nonce', false ) || ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied or session expired. Reload the page.', 'wp-open-backup' ) ), 403 );
		}
	}

	private static function post( $key, $default = '' ) {
		return isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : $default; // phpcs:ignore WordPress.Security
	}

	private static function error( $err ) {
		wp_send_json_error( array( 'message' => is_wp_error( $err ) ? $err->get_error_message() : (string) $err ) );
	}

	/* ------------------------------------------------------------------ *
	 * Jobs
	 * ------------------------------------------------------------------ */

	public static function start_backup() {
		self::guard();
		$scope    = sanitize_key( self::post( 'scope', 'full' ) );
		$requested = array_map( 'sanitize_key', (array) self::post( 'storages', array() ) );
		$storages = array_values( array_intersect( $requested, array_keys( WPOB_Storage::ready() ) ) );
		$job      = WPOB_Job::start( 'backup', array( 'scope' => $scope, 'storages' => $storages, 'trigger' => 'manual' ) );
		if ( is_wp_error( $job ) ) {
			self::error( $job );
		}
		wp_send_json_success( $job->status( true ) );
	}

	public static function push_backup() {
		self::guard();
		$file      = sanitize_file_name( self::post( 'file' ) );
		$requested = array_map( 'sanitize_key', (array) self::post( 'storages', array() ) );
		$storages  = array_values( array_intersect( $requested, array_keys( WPOB_Storage::ready() ) ) );
		if ( ! $storages ) {
			self::error( __( 'Choose at least one configured storage.', 'wp-open-backup' ) );
		}
		$job = WPOB_Job::start( 'backup', array( 'existing' => $file, 'storages' => $storages, 'trigger' => 'manual' ) );
		if ( is_wp_error( $job ) ) {
			self::error( $job );
		}
		wp_send_json_success( $job->status( true ) );
	}

	public static function start_restore() {
		self::guard();
		$job = WPOB_Job::start(
			'restore',
			array(
				'file'          => sanitize_file_name( self::post( 'file' ) ),
				'restore_files' => ! empty( self::post( 'restore_files' ) ),
				'restore_db'    => ! empty( self::post( 'restore_db' ) ),
			)
		);
		if ( is_wp_error( $job ) ) {
			self::error( $job );
		}
		wp_send_json_success( $job->status( true ) );
	}

	public static function step() {
		$job = WPOB_Job::load();
		if ( ! $job || ! $job->valid_token( (string) self::post( 'token' ) ) ) {
			wp_send_json_error( array( 'message' => __( 'No matching job.', 'wp-open-backup' ) ), 403 );
		}
		$budget = max( 5, min( 25, (int) WPOB_Settings::get( 'step_seconds', 15 ) ) );
		$max    = (int) ini_get( 'max_execution_time' );
		if ( $max > 0 ) {
			$budget = min( $budget, max( 5, $max - 10 ) );
		}
		wp_send_json_success( $job->run( $budget ) );
	}

	public static function status() {
		self::guard();
		$job = WPOB_Job::load();
		wp_send_json_success( $job ? $job->status( $job->is_running() ) : null );
	}

	public static function cancel() {
		self::guard();
		$job = WPOB_Job::load();
		if ( $job ) {
			$job->cancel();
		}
		wp_send_json_success();
	}

	/* ------------------------------------------------------------------ *
	 * Local backups
	 * ------------------------------------------------------------------ */

	public static function delete_backup() {
		self::guard();
		if ( ! WPOB_Backup_Job::delete_backup( self::post( 'file' ) ) ) {
			self::error( __( 'Invalid file name.', 'wp-open-backup' ) );
		}
		wp_send_json_success();
	}

	/* ------------------------------------------------------------------ *
	 * Storage
	 * ------------------------------------------------------------------ */

	private static function storage() {
		$s = WPOB_Storage::get_instance( sanitize_key( self::post( 'id' ) ) );
		if ( ! $s ) {
			self::error( __( 'Unknown storage.', 'wp-open-backup' ) );
		}
		return $s;
	}

	public static function test_storage() {
		self::guard();
		$s = self::storage();
		if ( ! $s->is_ready() ) {
			self::error( __( 'Save the settings (and authorise, for OAuth services) first.', 'wp-open-backup' ) );
		}
		@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$r = $s->test();
		if ( is_wp_error( $r ) ) {
			self::error( $r );
		}
		wp_send_json_success( array( 'message' => __( 'Connection OK: a test file was uploaded and removed.', 'wp-open-backup' ) ) );
	}

	public static function disconnect() {
		self::guard();
		$s = self::storage();
		if ( $s instanceof WPOB_Storage_OAuth ) {
			$s->disconnect();
		}
		wp_send_json_success();
	}

	public static function remote_list() {
		self::guard();
		$s = self::storage();
		@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$files = $s->list_files();
		if ( is_wp_error( $files ) ) {
			self::error( $files );
		}
		$out = array();
		foreach ( $files as $f ) {
			if ( preg_match( '/^[A-Za-z0-9._-]+\.zip$/', $f['name'] ) ) {
				$f['local']   = is_file( WPOB_Paths::base() . '/' . $f['name'] );
				$f['pretty']  = size_format( $f['size'], 1 );
				$f['date']    = $f['time'] ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $f['time'] ) : '';
				$out[]        = $f;
			}
		}
		usort( $out, static function ( $a, $b ) {
			return strcmp( $b['name'], $a['name'] );
		} );
		wp_send_json_success( $out );
	}

	public static function remote_download() {
		self::guard();
		$s    = self::storage();
		$name = (string) self::post( 'name' );
		$dest = WPOB_Paths::backup_file( $name );
		if ( ! $dest ) {
			self::error( __( 'Invalid file name.', 'wp-open-backup' ) );
		}
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$r = $s->download( $name, $dest );
		if ( is_wp_error( $r ) ) {
			self::error( $r );
		}
		$m = WPOB_Restore_Job::read_manifest( $dest );
		if ( is_wp_error( $m ) ) {
			@unlink( $dest ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			self::error( $m );
		}
		if ( ! WPOB_Backup_Job::read_meta( $name ) ) {
			WPOB_Backup_Job::write_meta(
				array(
					'name'     => $name,
					'size'     => filesize( $dest ),
					'created'  => strtotime( $m['created'] ),
					'scope'    => $m['scope'],
					'key'      => '',
					'site_url' => $m['site_url'],
					'trigger'  => 'download',
					'uploads'  => array( $s->id() => time() ),
				)
			);
		}
		wp_send_json_success();
	}

	public static function remote_delete() {
		self::guard();
		$s = self::storage();
		$r = $s->delete( basename( (string) self::post( 'name' ) ) );
		if ( is_wp_error( $r ) ) {
			self::error( $r );
		}
		wp_send_json_success();
	}
}
