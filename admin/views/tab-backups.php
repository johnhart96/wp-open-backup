<?php
defined( 'ABSPATH' ) || exit;

$backups = WPOB_Backup_Job::list_backups();
$ready   = WPOB_Storage::ready();
$job     = WPOB_Job::load();
$running = $job && $job->is_running();
$labels  = array(
	'full'  => __( 'Full site', 'wp-open-backup' ),
	'db'    => __( 'Database', 'wp-open-backup' ),
	'files' => __( 'Files', 'wp-open-backup' ),
);
?>
<?php foreach ( WPOB_Admin::system_checks() as $check ) : ?>
	<div class="notice notice-<?php echo esc_attr( $check[0] ); ?> inline"><p><?php echo esc_html( $check[1] ); ?></p></div>
<?php endforeach; ?>

<div class="wpob-card" id="wpob-create">
	<h2><?php esc_html_e( 'Create a backup', 'wp-open-backup' ); ?></h2>
	<div id="wpob-create-form" <?php echo $running ? 'hidden' : ''; ?>>
		<fieldset>
			<legend class="screen-reader-text"><?php esc_html_e( 'What to back up', 'wp-open-backup' ); ?></legend>
			<label><input type="radio" name="wpob_scope" value="full" checked> <strong><?php esc_html_e( 'Full site', 'wp-open-backup' ); ?></strong> <span class="description"><?php esc_html_e( 'database + all files: restorable anywhere with the installer', 'wp-open-backup' ); ?></span></label><br>
			<label><input type="radio" name="wpob_scope" value="db"> <strong><?php esc_html_e( 'Database only', 'wp-open-backup' ); ?></strong></label><br>
			<label><input type="radio" name="wpob_scope" value="files"> <strong><?php esc_html_e( 'Files only', 'wp-open-backup' ); ?></strong></label>
		</fieldset>
		<p>
			<strong><?php esc_html_e( 'Also upload to:', 'wp-open-backup' ); ?></strong>
			<?php if ( $ready ) : ?>
				<?php foreach ( $ready as $id => $s ) : ?>
					<label class="wpob-inline"><input type="checkbox" class="wpob-dest" value="<?php echo esc_attr( $id ); ?>"> <?php echo esc_html( $s->label() ); ?></label>
				<?php endforeach; ?>
			<?php else : ?>
				<em><?php esc_html_e( 'No cloud storage configured yet.', 'wp-open-backup' ); ?></em>
				<a href="<?php echo esc_url( WPOB_Admin::url( 'storage' ) ); ?>"><?php esc_html_e( 'Set one up', 'wp-open-backup' ); ?></a>
			<?php endif; ?>
		</p>
		<p><button type="button" class="button button-primary button-hero" id="wpob-start"><?php esc_html_e( 'Create backup now', 'wp-open-backup' ); ?></button></p>
	</div>

	<div id="wpob-progress" <?php echo $running ? '' : 'hidden'; ?>>
		<p class="wpob-progress-title"><strong id="wpob-job-title"></strong> <span id="wpob-job-msg"><?php esc_html_e( 'Working…', 'wp-open-backup' ); ?></span></p>
		<div class="wpob-bar"><div class="wpob-bar-fill" id="wpob-bar-fill" style="width:0"></div><span id="wpob-bar-text">0%</span></div>
		<p><button type="button" class="button" id="wpob-cancel"><?php esc_html_e( 'Cancel', 'wp-open-backup' ); ?></button></p>
		<p class="description"><?php esc_html_e( 'Keep this page open. If you close it, scheduled-task processing will continue the job when your site receives visits.', 'wp-open-backup' ); ?></p>
	</div>
	<div id="wpob-result" hidden></div>
</div>

<div class="wpob-card">
	<h2><?php esc_html_e( 'Backups on this server', 'wp-open-backup' ); ?></h2>
	<table class="widefat striped wpob-table" id="wpob-backups">
		<thead><tr>
			<th><?php esc_html_e( 'Date', 'wp-open-backup' ); ?></th>
			<th><?php esc_html_e( 'Type', 'wp-open-backup' ); ?></th>
			<th><?php esc_html_e( 'Size', 'wp-open-backup' ); ?></th>
			<th><?php esc_html_e( 'Uploaded to', 'wp-open-backup' ); ?></th>
			<th><?php esc_html_e( 'Actions', 'wp-open-backup' ); ?></th>
		</tr></thead>
		<tbody>
		<?php if ( ! $backups ) : ?>
			<tr><td colspan="5"><?php esc_html_e( 'No backups yet.', 'wp-open-backup' ); ?></td></tr>
		<?php endif; ?>
		<?php foreach ( $backups as $b ) : ?>
			<?php
			$dl  = wp_nonce_url( admin_url( 'admin-post.php?action=wpob_download&file=' . rawurlencode( $b['name'] ) ), 'wpob_download' );
			$ins = wp_nonce_url( admin_url( 'admin-post.php?action=wpob_download_installer' ), 'wpob_download_installer' );
			?>
			<tr data-file="<?php echo esc_attr( $b['name'] ); ?>">
				<td>
					<?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $b['created'] ) ); ?>
					<div class="wpob-sub"><code><?php echo esc_html( $b['name'] ); ?></code></div>
					<?php if ( ! empty( $b['key'] ) ) : ?>
						<details class="wpob-sub"><summary><?php esc_html_e( 'Installer key', 'wp-open-backup' ); ?></summary><code><?php echo esc_html( $b['key'] ); ?></code></details>
					<?php endif; ?>
				</td>
				<td><?php echo esc_html( isset( $labels[ $b['scope'] ] ) ? $labels[ $b['scope'] ] : $b['scope'] ); ?><?php echo 'schedule' === $b['trigger'] ? ' <span class="wpob-badge">' . esc_html__( 'scheduled', 'wp-open-backup' ) . '</span>' : ''; ?></td>
				<td><?php echo esc_html( size_format( $b['size'], 1 ) ); ?></td>
				<td>
					<?php
					$any = false;
					foreach ( (array) $b['uploads'] as $sid => $when ) {
						$st = WPOB_Storage::get_instance( $sid );
						if ( $st ) {
							$any = true;
							echo '<span class="wpob-badge wpob-ok">' . esc_html( $st->label() ) . '</span> ';
						}
					}
					echo $any ? '' : '&mdash;';
					?>
				</td>
				<td class="wpob-actions">
					<a class="button button-small" href="<?php echo esc_url( $dl ); ?>"><?php esc_html_e( 'Download', 'wp-open-backup' ); ?></a>
					<?php if ( 'db' !== $b['scope'] ) : ?>
						<a class="button button-small" href="<?php echo esc_url( $ins ); ?>" title="<?php esc_attr_e( 'Download installer.php to migrate this backup to a new server', 'wp-open-backup' ); ?>"><?php esc_html_e( 'Installer', 'wp-open-backup' ); ?></a>
					<?php endif; ?>
					<button type="button" class="button button-small wpob-restore" data-scope="<?php echo esc_attr( $b['scope'] ); ?>"><?php esc_html_e( 'Restore', 'wp-open-backup' ); ?></button>
					<?php if ( $ready ) : ?>
						<button type="button" class="button button-small wpob-push"><?php esc_html_e( 'Upload…', 'wp-open-backup' ); ?></button>
					<?php endif; ?>
					<button type="button" class="button button-small button-link-delete wpob-delete"><?php esc_html_e( 'Delete', 'wp-open-backup' ); ?></button>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>

	<h3><?php esc_html_e( 'Import a backup', 'wp-open-backup' ); ?></h3>
	<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="wpob_upload">
		<?php wp_nonce_field( 'wpob_upload' ); ?>
		<input type="file" name="backup_file" accept=".zip" required>
		<button class="button"><?php esc_html_e( 'Upload', 'wp-open-backup' ); ?></button>
		<p class="description">
			<?php
			/* translators: %s: max upload size */
			printf( esc_html__( 'Upload a WP Open Backup .zip (max %s on this server). For larger archives, copy the file into the backup folder over FTP, or use Storage → Browse to fetch it from the cloud.', 'wp-open-backup' ), esc_html( size_format( wp_max_upload_size() ) ) );
			?>
		</p>
	</form>
</div>

<!-- Restore modal -->
<div class="wpob-modal" id="wpob-restore-modal" hidden>
	<div class="wpob-modal-box">
		<h2><?php esc_html_e( 'Restore backup', 'wp-open-backup' ); ?></h2>
		<p><code id="wpob-restore-file"></code></p>
		<p>
			<label><input type="checkbox" id="wpob-restore-files" checked> <?php esc_html_e( 'Restore files', 'wp-open-backup' ); ?></label><br>
			<label><input type="checkbox" id="wpob-restore-db" checked> <?php esc_html_e( 'Restore database', 'wp-open-backup' ); ?></label>
		</p>
		<p class="wpob-warn"><?php esc_html_e( 'This overwrites your current site files and replaces all database tables with the backup. wp-config.php and this plugin are kept. You will probably be logged out afterwards. Make a fresh backup first if you may need to come back.', 'wp-open-backup' ); ?></p>
		<p><label><input type="checkbox" id="wpob-restore-confirm"> <strong><?php esc_html_e( 'I understand, overwrite this site', 'wp-open-backup' ); ?></strong></label></p>
		<p><button type="button" class="button button-primary" id="wpob-restore-go"><?php esc_html_e( 'Restore now', 'wp-open-backup' ); ?></button> <button type="button" class="button wpob-modal-close"><?php esc_html_e( 'Cancel', 'wp-open-backup' ); ?></button></p>
	</div>
</div>

<!-- Upload-to-storage modal -->
<div class="wpob-modal" id="wpob-push-modal" hidden>
	<div class="wpob-modal-box">
		<h2><?php esc_html_e( 'Upload backup to…', 'wp-open-backup' ); ?></h2>
		<p><code id="wpob-push-file"></code></p>
		<p>
			<?php foreach ( $ready as $id => $s ) : ?>
				<label class="wpob-block"><input type="checkbox" class="wpob-push-dest" value="<?php echo esc_attr( $id ); ?>"> <?php echo esc_html( $s->label() ); ?></label>
			<?php endforeach; ?>
		</p>
		<p><button type="button" class="button button-primary" id="wpob-push-go"><?php esc_html_e( 'Upload', 'wp-open-backup' ); ?></button> <button type="button" class="button wpob-modal-close"><?php esc_html_e( 'Cancel', 'wp-open-backup' ); ?></button></p>
	</div>
</div>
