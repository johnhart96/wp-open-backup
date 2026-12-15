<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

$settings   = get_option( 'wpob_settings', array() );
$delete_all = is_array( $settings ) && ! empty( $settings['delete_data_uninstall'] );

if ( $delete_all ) {
	$name = get_option( 'wpob_dir_name' );
	if ( $name && preg_match( '/^wpob-backups-[a-f0-9]{12}$/', $name ) ) {
		$dir = WP_CONTENT_DIR . '/' . $name;
		if ( is_dir( $dir ) ) {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $it as $f ) {
				$f->isDir() && ! $f->isLink() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
	}
}

// Options (credentials, tokens, settings). The backup directory name is kept
// when backups are kept, so a reinstall finds them again.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'wpob\\_%' AND option_name <> 'wpob_dir_name'" ); // phpcs:ignore WordPress.DB
if ( $delete_all ) {
	delete_option( 'wpob_dir_name' );
}
wp_clear_scheduled_hook( 'wpob_scheduled_backup' );
wp_clear_scheduled_hook( 'wpob_continue_job' );
