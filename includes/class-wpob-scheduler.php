<?php
defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron driven scheduled backups. Uses chained single events (not a fixed
 * interval) so the run time stays on the wall clock across DST changes.
 */
class WPOB_Scheduler {

	const HOOK_RUN      = 'wpob_scheduled_backup';
	const HOOK_CONTINUE = 'wpob_continue_job';

	public static function init() {
		add_action( self::HOOK_RUN, array( __CLASS__, 'run_scheduled' ) );
		add_action( self::HOOK_CONTINUE, array( __CLASS__, 'continue_job' ) );
		add_action( 'init', array( __CLASS__, 'self_heal' ) );
	}

	/** Re-create a lost schedule, and resume a job whose browser tab went away. */
	public static function self_heal() {
		if ( WPOB_Settings::get( 'schedule_enabled' ) && ! wp_next_scheduled( self::HOOK_RUN ) ) {
			self::reschedule();
		}
		if ( wp_doing_cron() && ! wp_next_scheduled( self::HOOK_CONTINUE ) ) {
			$job = WPOB_Job::load();
			if ( $job && $job->is_running() && time() - (int) $job->s['updated'] > 90 ) {
				wp_schedule_single_event( time() + 5, self::HOOK_CONTINUE );
			}
		}
	}

	public static function reschedule() {
		wp_clear_scheduled_hook( self::HOOK_RUN );
		$s = WPOB_Settings::all();
		if ( $s['schedule_enabled'] ) {
			wp_schedule_single_event( self::next_run( $s, time() ), self::HOOK_RUN );
		}
	}

	public static function next_timestamp() {
		return wp_next_scheduled( self::HOOK_RUN );
	}

	/** First scheduled moment strictly after $from, in the site's timezone. */
	public static function next_run( array $s, $from ) {
		$tz  = wp_timezone();
		$now = ( new DateTimeImmutable( '@' . (int) $from ) )->setTimezone( $tz );
		$t   = explode( ':', (string) $s['schedule_time'] . ':00' );
		$h   = max( 0, min( 23, (int) $t[0] ) );
		$m   = max( 0, min( 59, (int) ( $t[1] ?? 0 ) ) );
		$day = $now->setTime( $h, $m, 0 );

		switch ( $s['schedule_frequency'] ) {
			case 'hourly':
				$c = $now->setTime( (int) $now->format( 'G' ), $m, 0 );
				return ( $c->getTimestamp() > $from ? $c : $c->modify( '+1 hour' ) )->getTimestamp();
			case 'twicedaily':
				foreach ( array( '-12 hours', '+0 hours', '+12 hours', '+24 hours' ) as $mod ) {
					$c = $day->modify( $mod );
					if ( $c->getTimestamp() > $from ) {
						return $c->getTimestamp();
					}
				}
				break;
			case 'weekly':
				$wd = (int) $s['schedule_weekday']; // 0 (Sun) - 6 (Sat).
				for ( $i = 0; $i <= 7; $i++ ) {
					$c = $day->modify( "+$i days" );
					if ( (int) $c->format( 'w' ) === $wd && $c->getTimestamp() > $from ) {
						return $c->getTimestamp();
					}
				}
				break;
			case 'monthly':
				$dom = max( 1, min( 28, (int) $s['schedule_monthday'] ) );
				$c   = $now->setDate( (int) $now->format( 'Y' ), (int) $now->format( 'n' ), $dom )->setTime( $h, $m, 0 );
				if ( $c->getTimestamp() <= $from ) {
					$next = $now->modify( 'first day of next month' );
					$c    = $next->setDate( (int) $next->format( 'Y' ), (int) $next->format( 'n' ), $dom )->setTime( $h, $m, 0 );
				}
				return $c->getTimestamp();
			case 'daily':
			default:
				return ( $day->getTimestamp() > $from ? $day : $day->modify( '+1 day' ) )->getTimestamp();
		}
		return (int) $from + DAY_IN_SECONDS;
	}

	public static function run_scheduled() {
		$s = WPOB_Settings::all();
		if ( ! $s['schedule_enabled'] ) {
			return;
		}
		// Chain the next run first so a failure here never stops the schedule.
		wp_clear_scheduled_hook( self::HOOK_RUN );
		wp_schedule_single_event( self::next_run( $s, time() + 60 ), self::HOOK_RUN );

		$ready    = array_keys( WPOB_Storage::ready() );
		$storages = array_values( array_intersect( (array) $s['schedule_storages'], $ready ) );
		$job      = WPOB_Job::start(
			'backup',
			array(
				'scope'    => $s['schedule_scope'],
				'storages' => $storages,
				'trigger'  => 'schedule',
			)
		);
		if ( is_wp_error( $job ) ) {
			WPOB_Logger::warn( 'Scheduled backup skipped: ' . $job->get_error_message() );
			return;
		}
		self::continue_job();
	}

	public static function continue_job() {
		$job = WPOB_Job::load();
		if ( ! $job || ! $job->is_running() ) {
			return;
		}
		$job->run( 25 );
		if ( $job->is_running() ) {
			wp_schedule_single_event( time() + 5, self::HOOK_CONTINUE );
			spawn_cron();
		}
	}
}
