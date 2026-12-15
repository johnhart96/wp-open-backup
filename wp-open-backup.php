<?php
/**
 * Plugin Name:       WP Open Backup
 * Plugin URI:        https://github.com/johnhart96/wp-open-backup
 * Description:       Open-source backup, restore and migration plugin. Full-site or database-only backups, scheduled runs, a standalone migration installer, and cloud storage on OneDrive, Google Drive, Dropbox, SharePoint, Nextcloud and FTP/FTPS.
 * Version:           1.0.0
 * Requires at least: 5.9
 * Requires PHP:      7.4
 * Author:            John Hart
 * Author URI:        https://github.com/johnhart96
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-open-backup
 */

defined( 'ABSPATH' ) || exit;

define( 'WPOB_VERSION', '1.0.0' );
define( 'WPOB_FILE', __FILE__ );
define( 'WPOB_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPOB_URL', plugin_dir_url( __FILE__ ) );

if ( version_compare( PHP_VERSION, '7.4', '<' ) ) {
	add_action(
		'admin_notices',
		static function () {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'WP Open Backup requires PHP 7.4 or newer.', 'wp-open-backup' ) . '</p></div>';
		}
	);
	return;
}

/**
 * Autoloader: WPOB_Foo_Bar => includes/class-wpob-foo-bar.php (or includes/storage/).
 */
spl_autoload_register(
	static function ( $class ) {
		if ( 0 !== strpos( $class, 'WPOB_' ) ) {
			return;
		}
		$file = 'class-' . strtolower( str_replace( '_', '-', $class ) ) . '.php';
		foreach ( array( 'includes/', 'includes/storage/' ) as $dir ) {
			if ( is_readable( WPOB_DIR . $dir . $file ) ) {
				require_once WPOB_DIR . $dir . $file;
				return;
			}
		}
	}
);

register_activation_hook( __FILE__, array( 'WPOB_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WPOB_Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'WPOB_Plugin', 'instance' ) );
