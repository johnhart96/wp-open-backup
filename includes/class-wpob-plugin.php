<?php
defined( 'ABSPATH' ) || exit;

/**
 * Bootstrap: wires every component into WordPress.
 */
class WPOB_Plugin {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		load_plugin_textdomain( 'wp-open-backup', false, dirname( plugin_basename( WPOB_FILE ) ) . '/languages' );

		WPOB_Scheduler::init();
		WPOB_Ajax::init();

		if ( is_admin() ) {
			WPOB_Admin::init();
		}
	}

	public static function activate() {
		WPOB_Paths::base(); // Creates + protects the backup directory.
		if ( false === get_option( WPOB_Settings::OPTION, false ) ) {
			add_option( WPOB_Settings::OPTION, WPOB_Settings::defaults(), '', 'no' );
		}
		WPOB_Scheduler::reschedule();
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( WPOB_Scheduler::HOOK_RUN );
		wp_clear_scheduled_hook( WPOB_Scheduler::HOOK_CONTINUE );
	}
}
