<?php
defined( 'ABSPATH' ) || exit;
$s = WPOB_Settings::all();
?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
	<input type="hidden" name="action" value="wpob_save_settings">
	<input type="hidden" name="tab" value="settings">
	<?php wp_nonce_field( 'wpob_save_settings' ); ?>

	<div class="wpob-card">
		<h2><?php esc_html_e( 'Retention', 'wp-open-backup' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr><th><label for="rl"><?php esc_html_e( 'Keep on this server', 'wp-open-backup' ); ?></label></th>
				<td><input type="number" min="0" id="rl" name="retention_local" value="<?php echo esc_attr( $s['retention_local'] ); ?>" class="small-text"> <span class="description"><?php esc_html_e( 'newest backups (0 = keep all)', 'wp-open-backup' ); ?></span></td></tr>
			<tr><th><label for="rr"><?php esc_html_e( 'Keep per cloud storage', 'wp-open-backup' ); ?></label></th>
				<td><input type="number" min="0" id="rr" name="retention_remote" value="<?php echo esc_attr( $s['retention_remote'] ); ?>" class="small-text"> <span class="description"><?php esc_html_e( 'newest backups (0 = keep all). Only files created by this plugin are ever deleted.', 'wp-open-backup' ); ?></span></td></tr>
			<tr><th><?php esc_html_e( 'After upload', 'wp-open-backup' ); ?></th>
				<td><label><input type="checkbox" name="delete_local_after_up" value="1" <?php checked( $s['delete_local_after_up'] ); ?>> <?php esc_html_e( 'Delete the local copy once every selected storage has it', 'wp-open-backup' ); ?></label></td></tr>
		</table>
	</div>

	<div class="wpob-card">
		<h2><?php esc_html_e( 'Filters', 'wp-open-backup' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr><th><label for="ep"><?php esc_html_e( 'Exclude paths', 'wp-open-backup' ); ?></label></th>
				<td><textarea id="ep" name="exclude_paths" rows="6" class="large-text code"><?php echo esc_textarea( $s['exclude_paths'] ); ?></textarea>
				<p class="description"><?php esc_html_e( 'One per line, relative to the WordPress root. Wildcards (*) allowed; a name without a slash matches at any depth. The backup folder itself, .git and .svn are always skipped.', 'wp-open-backup' ); ?></p></td></tr>
			<tr><th><label for="ee"><?php esc_html_e( 'Exclude extensions', 'wp-open-backup' ); ?></label></th>
				<td><input type="text" id="ee" name="exclude_ext" value="<?php echo esc_attr( $s['exclude_ext'] ); ?>" class="regular-text" placeholder="mp4, mov, log"></td></tr>
			<tr><th><label for="mf"><?php esc_html_e( 'Skip files larger than', 'wp-open-backup' ); ?></label></th>
				<td><input type="number" min="0" id="mf" name="max_file_mb" value="<?php echo esc_attr( $s['max_file_mb'] ); ?>" class="small-text"> MB <span class="description"><?php esc_html_e( '0 = no limit', 'wp-open-backup' ); ?></span></td></tr>
			<tr><th><label for="et"><?php esc_html_e( 'Exclude tables', 'wp-open-backup' ); ?></label></th>
				<td><textarea id="et" name="exclude_tables" rows="3" class="large-text code"><?php echo esc_textarea( $s['exclude_tables'] ); ?></textarea>
				<p class="description"><?php esc_html_e( 'Table names with or without the prefix, separated by commas or new lines.', 'wp-open-backup' ); ?></p></td></tr>
			<tr><th><?php esc_html_e( 'Other tables', 'wp-open-backup' ); ?></th>
				<td><label><input type="checkbox" name="db_all_tables" value="1" <?php checked( $s['db_all_tables'] ); ?>> <?php esc_html_e( 'Also back up tables that do not use this site\'s prefix', 'wp-open-backup' ); ?></label></td></tr>
		</table>
	</div>

	<div class="wpob-card">
		<h2><?php esc_html_e( 'Performance', 'wp-open-backup' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr><th><label for="cl"><?php esc_html_e( 'Compression level', 'wp-open-backup' ); ?></label></th>
				<td><input type="number" min="0" max="9" id="cl" name="compress_level" value="<?php echo esc_attr( $s['compress_level'] ); ?>" class="small-text"> <span class="description"><?php esc_html_e( '0 = store only (fastest), 9 = smallest', 'wp-open-backup' ); ?></span></td></tr>
			<tr><th><label for="ss"><?php esc_html_e( 'Seconds per request', 'wp-open-backup' ); ?></label></th>
				<td><input type="number" min="5" max="25" id="ss" name="step_seconds" value="<?php echo esc_attr( $s['step_seconds'] ); ?>" class="small-text"> <span class="description"><?php esc_html_e( 'Lower this on hosts with short time limits or aggressive proxies.', 'wp-open-backup' ); ?></span></td></tr>
		</table>
	</div>

	<div class="wpob-card">
		<h2><?php esc_html_e( 'Notifications', 'wp-open-backup' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr><th><label for="ne"><?php esc_html_e( 'Email', 'wp-open-backup' ); ?></label></th>
				<td><input type="text" id="ne" name="notify_email" value="<?php echo esc_attr( $s['notify_email'] ); ?>" class="regular-text"></td></tr>
			<tr><th><label for="no"><?php esc_html_e( 'Send when', 'wp-open-backup' ); ?></label></th>
				<td><select id="no" name="notify_on">
					<?php foreach ( array( 'failure' => __( 'a job fails or has warnings', 'wp-open-backup' ), 'always' => __( 'every job finishes', 'wp-open-backup' ), 'never' => __( 'never', 'wp-open-backup' ) ) as $k => $l ) {
						printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $s['notify_on'], $k, false ), esc_html( $l ) );
					} ?>
				</select></td></tr>
		</table>
	</div>

	<div class="wpob-card">
		<h2><?php esc_html_e( 'Uninstall', 'wp-open-backup' ); ?></h2>
		<label><input type="checkbox" name="delete_data_uninstall" value="1" <?php checked( $s['delete_data_uninstall'] ); ?>> <?php esc_html_e( 'When the plugin is deleted, also delete all backups stored on this server', 'wp-open-backup' ); ?></label>
	</div>

	<?php submit_button(); ?>
</form>
