<?php
defined( 'ABSPATH' ) || exit;

$open = isset( $_GET['open'] ) ? sanitize_key( $_GET['open'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
?>
<p class="description wpob-lead"><?php esc_html_e( 'Choose where backups are sent. Credentials are encrypted in the database. For OAuth services you register your own app, so no third party ever sees your tokens.', 'wp-open-backup' ); ?></p>

<?php foreach ( WPOB_Storage::all() as $id => $s ) : ?>
	<?php
	$ready     = $s->is_ready();
	$connected = $s->is_oauth() ? $s->is_connected() : $s->is_configured();
	?>
	<details class="wpob-card wpob-storage" data-id="<?php echo esc_attr( $id ); ?>" <?php echo $open === $id ? 'open' : ''; ?>>
		<summary>
			<strong><?php echo esc_html( $s->label() ); ?></strong>
			<?php if ( $ready ) : ?>
				<span class="wpob-badge wpob-ok"><?php echo $s->is_oauth() ? esc_html__( 'Connected', 'wp-open-backup' ) : esc_html__( 'Configured', 'wp-open-backup' ); ?></span>
			<?php elseif ( $s->is_oauth() && $s->is_configured() ) : ?>
				<span class="wpob-badge wpob-warn-badge"><?php esc_html_e( 'Needs authorisation', 'wp-open-backup' ); ?></span>
			<?php else : ?>
				<span class="wpob-badge"><?php esc_html_e( 'Not set up', 'wp-open-backup' ); ?></span>
			<?php endif; ?>
			<span class="description"><?php echo esc_html( $s->description() ); ?></span>
		</summary>

		<?php if ( $s->help() ) : ?>
			<div class="wpob-help"><?php echo wp_kses_post( $s->help() ); ?></div>
		<?php endif; ?>

		<?php if ( $s->is_oauth() ) : ?>
			<p><strong><?php esc_html_e( 'Redirect URI to register with the provider:', 'wp-open-backup' ); ?></strong><br>
				<input type="text" readonly class="large-text code" value="<?php echo esc_attr( $s->redirect_uri() ); ?>" onclick="this.select()"></p>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="wpob_save_storage">
			<input type="hidden" name="storage" value="<?php echo esc_attr( $id ); ?>">
			<?php wp_nonce_field( 'wpob_save_storage' ); ?>
			<table class="form-table" role="presentation">
				<?php
				foreach ( $s->fields() as $f ) {
					WPOB_Admin::field( $s, $f );
				}
				?>
			</table>
			<p class="wpob-buttons">
				<button class="button button-primary"><?php esc_html_e( 'Save', 'wp-open-backup' ); ?></button>
				<?php if ( $s->is_oauth() && $s->is_configured() ) : ?>
					<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wpob_oauth_start&storage=' . $id ), 'wpob_oauth_start' ) ); ?>">
						<?php echo $s->is_connected() ? esc_html__( 'Re-authorise', 'wp-open-backup' ) : esc_html__( 'Authorise / connect', 'wp-open-backup' ); ?>
					</a>
					<?php if ( $s->is_connected() ) : ?>
						<button type="button" class="button wpob-disconnect"><?php esc_html_e( 'Disconnect', 'wp-open-backup' ); ?></button>
					<?php endif; ?>
				<?php endif; ?>
				<?php if ( $ready ) : ?>
					<button type="button" class="button wpob-test"><?php esc_html_e( 'Test connection', 'wp-open-backup' ); ?></button>
					<button type="button" class="button wpob-browse"><?php esc_html_e( 'Browse backups', 'wp-open-backup' ); ?></button>
				<?php endif; ?>
				<span class="wpob-status" aria-live="polite"></span>
			</p>
		</form>
		<div class="wpob-remote" hidden></div>
	</details>
<?php endforeach; ?>
