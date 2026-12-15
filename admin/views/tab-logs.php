<?php
defined( 'ABSPATH' ) || exit;
?>
<div class="wpob-card">
	<h2><?php esc_html_e( 'Activity log', 'wp-open-backup' ); ?></h2>
	<textarea readonly class="large-text code wpob-log" rows="22"><?php echo esc_textarea( WPOB_Logger::tail( 400 ) ); ?></textarea>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wpob-inline-form">
		<input type="hidden" name="action" value="wpob_clear_log">
		<?php wp_nonce_field( 'wpob_clear_log' ); ?>
		<a class="button" href="<?php echo esc_url( WPOB_Admin::url( 'logs' ) ); ?>"><?php esc_html_e( 'Refresh', 'wp-open-backup' ); ?></a>
		<button class="button"><?php esc_html_e( 'Clear log', 'wp-open-backup' ); ?></button>
	</form>
</div>
