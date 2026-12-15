<?php
defined( 'ABSPATH' ) || exit;

class WPOB_Notifier {

	public static function job_finished( WPOB_Job $job ) {
		$settings = WPOB_Settings::all();
		$policy   = $settings['notify_on'];
		$to       = trim( (string) $settings['notify_email'] );
		if ( 'never' === $policy || '' === $to ) {
			return;
		}
		$failed = 'failed' === $job->s['status'] || ! empty( $job->s['warnings'] );
		if ( 'failure' === $policy && ! $failed ) {
			return;
		}
		if ( ! in_array( $job->s['status'], array( 'done', 'failed' ), true ) ) {
			return;
		}

		$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$label   = 'restore' === $job->s['type'] ? __( 'Restore', 'wp-open-backup' ) : __( 'Backup', 'wp-open-backup' );
		$state   = 'failed' === $job->s['status'] ? __( 'FAILED', 'wp-open-backup' ) : ( $failed ? __( 'completed with warnings', 'wp-open-backup' ) : __( 'completed', 'wp-open-backup' ) );
		$subject = sprintf( '[%s] %s %s', $site, $label, $state );
		$body    = $job->s['message'] . "\n\n";
		if ( $job->s['warnings'] ) {
			$body .= __( 'Warnings:', 'wp-open-backup' ) . "\n- " . implode( "\n- ", array_slice( $job->s['warnings'], 0, 20 ) ) . "\n\n";
		}
		$body .= admin_url( 'admin.php?page=wp-open-backup&tab=logs' ) . "\n";
		wp_mail( $to, $subject, $body );
	}
}
