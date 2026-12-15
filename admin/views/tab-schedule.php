<?php
defined( 'ABSPATH' ) || exit;

$s     = WPOB_Settings::all();
$ready = WPOB_Storage::ready();
$next  = WPOB_Scheduler::next_timestamp();
$days  = array( 1 => __( 'Monday', 'wp-open-backup' ), 2 => __( 'Tuesday', 'wp-open-backup' ), 3 => __( 'Wednesday', 'wp-open-backup' ), 4 => __( 'Thursday', 'wp-open-backup' ), 5 => __( 'Friday', 'wp-open-backup' ), 6 => __( 'Saturday', 'wp-open-backup' ), 0 => __( 'Sunday', 'wp-open-backup' ) );
?>
<div class="wpob-card">
	<h2><?php esc_html_e( 'Scheduled backups', 'wp-open-backup' ); ?></h2>
	<?php if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) : ?>
		<div class="notice notice-info inline"><p><?php esc_html_e( 'WP-Cron is disabled on this site (DISABLE_WP_CRON). Make sure a real cron job calls wp-cron.php regularly, otherwise scheduled backups will not run.', 'wp-open-backup' ); ?></p></div>
	<?php endif; ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="wpob_save_settings">
		<input type="hidden" name="tab" value="schedule">
		<?php wp_nonce_field( 'wpob_save_settings' ); ?>
		<table class="form-table" role="presentation">
			<tr><th><?php esc_html_e( 'Enable schedule', 'wp-open-backup' ); ?></th>
				<td><label><input type="checkbox" name="schedule_enabled" value="1" <?php checked( $s['schedule_enabled'] ); ?>> <?php esc_html_e( 'Run backups automatically', 'wp-open-backup' ); ?></label>
				<?php if ( $s['schedule_enabled'] && $next ) : ?>
					<p class="description"><?php echo esc_html( sprintf( /* translators: %s: date and time of the next scheduled backup */ __( 'Next run: %s', 'wp-open-backup' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next ) ) ); ?></p>
				<?php endif; ?></td></tr>
			<tr><th><label for="wpob-freq"><?php esc_html_e( 'Frequency', 'wp-open-backup' ); ?></label></th>
				<td><select name="schedule_frequency" id="wpob-freq">
					<?php
					foreach ( array( 'hourly' => __( 'Hourly', 'wp-open-backup' ), 'twicedaily' => __( 'Twice daily', 'wp-open-backup' ), 'daily' => __( 'Daily', 'wp-open-backup' ), 'weekly' => __( 'Weekly', 'wp-open-backup' ), 'monthly' => __( 'Monthly', 'wp-open-backup' ) ) as $k => $l ) {
						printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $s['schedule_frequency'], $k, false ), esc_html( $l ) );
					}
					?>
				</select></td></tr>
			<tr><th><label for="wpob-time"><?php esc_html_e( 'Time of day', 'wp-open-backup' ); ?></label></th>
				<td><input type="time" name="schedule_time" id="wpob-time" value="<?php echo esc_attr( $s['schedule_time'] ); ?>"> <span class="description"><?php echo esc_html( sprintf( /* translators: %s: site time zone */ __( 'Site time zone: %s', 'wp-open-backup' ), wp_timezone_string() ) ); ?></span></td></tr>
			<tr><th><label for="wpob-wd"><?php esc_html_e( 'Day of week', 'wp-open-backup' ); ?></label></th>
				<td><select name="schedule_weekday" id="wpob-wd">
					<?php foreach ( $days as $k => $l ) {
						printf( '<option value="%d" %s>%s</option>', (int) $k, selected( (int) $s['schedule_weekday'], $k, false ), esc_html( $l ) );
					} ?>
				</select> <span class="description"><?php esc_html_e( 'Weekly only', 'wp-open-backup' ); ?></span></td></tr>
			<tr><th><label for="wpob-md"><?php esc_html_e( 'Day of month', 'wp-open-backup' ); ?></label></th>
				<td><input type="number" min="1" max="28" name="schedule_monthday" id="wpob-md" value="<?php echo esc_attr( $s['schedule_monthday'] ); ?>" class="small-text"> <span class="description"><?php esc_html_e( 'Monthly only (1–28)', 'wp-open-backup' ); ?></span></td></tr>
			<tr><th><?php esc_html_e( 'What to back up', 'wp-open-backup' ); ?></th>
				<td><select name="schedule_scope">
					<?php foreach ( array( 'full' => __( 'Full site', 'wp-open-backup' ), 'db' => __( 'Database only', 'wp-open-backup' ), 'files' => __( 'Files only', 'wp-open-backup' ) ) as $k => $l ) {
						printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $s['schedule_scope'], $k, false ), esc_html( $l ) );
					} ?>
				</select></td></tr>
			<tr><th><?php esc_html_e( 'Upload to', 'wp-open-backup' ); ?></th>
				<td>
				<?php if ( $ready ) : ?>
					<?php foreach ( $ready as $id => $st ) : ?>
						<label class="wpob-block"><input type="checkbox" name="schedule_storages[]" value="<?php echo esc_attr( $id ); ?>" <?php checked( in_array( $id, (array) $s['schedule_storages'], true ) ); ?>> <?php echo esc_html( $st->label() ); ?></label>
					<?php endforeach; ?>
				<?php else : ?>
					<em><?php esc_html_e( 'No storage is configured; backups stay on this server.', 'wp-open-backup' ); ?></em>
				<?php endif; ?>
				</td></tr>
		</table>
		<?php submit_button(); ?>
	</form>
</div>
