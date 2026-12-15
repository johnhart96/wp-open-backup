<?php
/**
 * Admin page shell. Variables: $tab.
 */
defined( 'ABSPATH' ) || exit;
$msg  = isset( $_GET['wpob_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['wpob_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
$type = isset( $_GET['wpob_type'] ) && 'error' === $_GET['wpob_type'] ? 'error' : 'success'; // phpcs:ignore WordPress.Security.NonceVerification
?>
<div class="wrap wpob">
	<h1 class="wp-heading-inline">WP Open Backup</h1>
	<span class="wpob-version">v<?php echo esc_html( WPOB_VERSION ); ?></span>
	<hr class="wp-header-end">

	<?php if ( '' !== $msg ) : ?>
		<div class="notice notice-<?php echo esc_attr( $type ); ?> is-dismissible"><p><?php echo esc_html( $msg ); ?></p></div>
	<?php endif; ?>

	<nav class="nav-tab-wrapper">
		<?php foreach ( WPOB_Admin::tabs() as $slug => $label ) : ?>
			<a class="nav-tab <?php echo $slug === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( WPOB_Admin::url( $slug ) ); ?>"><?php echo esc_html( $label ); ?></a>
		<?php endforeach; ?>
	</nav>

	<div class="wpob-body">
		<?php include WPOB_DIR . 'admin/views/tab-' . $tab . '.php'; ?>
	</div>

	<p class="wpob-footer">
		<?php esc_html_e( 'Free and open source (GPL-2.0-or-later). No ads, no upsells, no paid version, no tracking.', 'wp-open-backup' ); ?>
		<a href="https://github.com/johnhart96/wp-open-backup" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Source code, issues and contributions on GitHub', 'wp-open-backup' ); ?></a>
	</p>
</div>
