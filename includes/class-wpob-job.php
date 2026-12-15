<?php
defined( 'ABSPATH' ) || exit;

/**
 * Long-running work is split into small steps. State lives in a JSON file (not
 * the database, so restoring a database cannot clobber it); a file lock stops
 * overlapping requests; each request runs steps until its time budget is spent.
 */
abstract class WPOB_Job {

	const STALE_AFTER = 900; // Seconds without progress before a job counts as dead.

	public $s = array();

	protected function __construct( array $state ) {
		$this->s = $state;
	}

	abstract protected function step();

	/** Stage => weight, used for the overall progress bar. */
	abstract protected function weights();

	/* ------------------------------------------------------------------ *
	 * Persistence
	 * ------------------------------------------------------------------ */

	protected static function state_file() {
		return WPOB_Paths::tmp() . '/job.json';
	}

	public static function load() {
		$file = self::state_file();
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$s = json_decode( (string) file_get_contents( $file ), true );
		if ( ! is_array( $s ) || empty( $s['type'] ) ) {
			return null;
		}
		return self::make( $s );
	}

	private static function make( array $s ) {
		switch ( $s['type'] ) {
			case 'backup':
				return new WPOB_Backup_Job( $s );
			case 'restore':
				return new WPOB_Restore_Job( $s );
		}
		return null;
	}

	public function save() {
		$file = self::state_file();
		$tmp  = $file . '.' . getmypid();
		file_put_contents( $tmp, wp_json_encode( $this->s ) );
		rename( $tmp, $file );
	}

	/**
	 * Create and persist a new job.
	 *
	 * @return WPOB_Job|WP_Error
	 */
	public static function start( $type, array $params ) {
		$current = self::load();
		if ( $current && 'running' === $current->s['status'] ) {
			if ( time() - (int) $current->s['updated'] < self::STALE_AFTER ) {
				return new WP_Error( 'wpob_busy', __( 'Another backup or restore is already running.', 'wp-open-backup' ) );
			}
			$current->fail( __( 'Job stopped responding and was discarded.', 'wp-open-backup' ) );
		}
		$s = array(
			'type'     => $type,
			'id'       => gmdate( 'YmdHis' ) . '-' . bin2hex( random_bytes( 3 ) ),
			'token'    => bin2hex( random_bytes( 16 ) ),
			'status'   => 'running',
			'stage'    => 'init',
			'message'  => __( 'Starting…', 'wp-open-backup' ),
			'percent'  => 0,
			'started'  => time(),
			'updated'  => time(),
			'finished' => 0,
			'error'    => '',
			'warnings' => array(),
			'params'   => $params,
			'd'        => array(),
		);
		$job = self::make( $s );
		$job->save();
		return $job;
	}

	/* ------------------------------------------------------------------ *
	 * Execution
	 * ------------------------------------------------------------------ */

	/**
	 * Run steps for up to $budget seconds. Returns the public status array.
	 */
	public function run( $budget = 15 ) {
		@ignore_user_abort( true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		@set_time_limit( (int) $budget + 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}

		$lock = fopen( WPOB_Paths::tmp() . '/job.lock', 'c' );
		if ( ! $lock || ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			$st         = $this->status();
			$st['busy'] = true;
			return $st;
		}

		// Another request may have advanced the job before we got the lock.
		$fresh = self::load();
		if ( $fresh && $fresh->s['id'] === $this->s['id'] ) {
			$this->s = $fresh->s;
		}

		$deadline = microtime( true ) + max( 3, (int) $budget );
		while ( 'running' === $this->s['status'] ) {
			try {
				$this->step();
			} catch ( Throwable $e ) {
				$this->fail( $e->getMessage() );
				break;
			}
			$this->s['updated'] = time();
			$this->save();
			if ( microtime( true ) >= $deadline ) {
				break;
			}
		}

		flock( $lock, LOCK_UN );
		fclose( $lock );
		return $this->status();
	}

	public function status( $with_token = false ) {
		$st = array(
			'id'       => $this->s['id'],
			'type'     => $this->s['type'],
			'status'   => $this->s['status'],
			'stage'    => $this->s['stage'],
			'message'  => $this->s['message'],
			'percent'  => (int) $this->s['percent'],
			'error'    => $this->s['error'],
			'warnings' => $this->s['warnings'],
			'started'  => $this->s['started'],
			'finished' => $this->s['finished'],
			'relogin'  => ! empty( $this->s['relogin'] ),
			'busy'     => false,
		);
		if ( $with_token ) {
			$st['token'] = $this->s['token'];
		}
		return $st;
	}

	public function is_running() {
		return 'running' === $this->s['status'];
	}

	public function valid_token( $token ) {
		return is_string( $token ) && hash_equals( $this->s['token'], $token );
	}

	/* ------------------------------------------------------------------ *
	 * Helpers for subclasses
	 * ------------------------------------------------------------------ */

	protected function stage( $stage, $message = '' ) {
		$this->s['stage'] = $stage;
		if ( '' !== $message ) {
			$this->s['message'] = $message;
		}
		$this->progress( 0 );
	}

	/** Set overall percent from a 0..1 fraction of the current stage. */
	protected function progress( $fraction ) {
		$weights = $this->weights();
		$total   = array_sum( $weights );
		$done    = 0;
		foreach ( $weights as $stage => $w ) {
			if ( $stage === $this->s['stage'] ) {
				$done += $w * max( 0, min( 1, $fraction ) );
				break;
			}
			$done += $w;
		}
		$this->s['percent'] = $total > 0 ? (int) min( 99, floor( 100 * $done / $total ) ) : 0;
	}

	public function warn( $message ) {
		$this->s['warnings'][] = $message;
		WPOB_Logger::warn( $message );
	}

	public function fail( $message ) {
		$this->s['status']   = 'failed';
		$this->s['error']    = $message;
		$this->s['message']  = $message;
		$this->s['finished'] = time();
		$this->s['updated']  = time();
		WPOB_Logger::error( sprintf( '%s failed: %s', ucfirst( $this->s['type'] ), $message ) );
		$this->cleanup_temp();
		$this->save();
		$this->on_finished();
	}

	protected function finish( $message ) {
		$this->s['status']   = 'done';
		$this->s['percent']  = 100;
		$this->s['message']  = $message;
		$this->s['finished'] = time();
		$this->s['updated']  = time();
		WPOB_Logger::log( $message );
		$this->cleanup_temp();
		$this->save();
		$this->on_finished();
	}

	public function cancel() {
		if ( $this->is_running() ) {
			$this->s['status']   = 'cancelled';
			$this->s['message']  = __( 'Cancelled.', 'wp-open-backup' );
			$this->s['finished'] = time();
			WPOB_Logger::log( ucfirst( $this->s['type'] ) . ' cancelled by user.' );
			$this->cleanup_temp();
			$this->save();
		}
	}

	protected function cleanup_temp() {
		foreach ( (array) glob( WPOB_Paths::tmp() . '/*' ) as $f ) {
			$base = basename( $f );
			if ( 'job.json' !== $base && 'job.lock' !== $base && is_file( $f ) ) {
				@unlink( $f ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
		}
	}

	protected function on_finished() {
		WPOB_Notifier::job_finished( $this );
	}

	protected function tmp( $file ) {
		return WPOB_Paths::tmp() . '/' . $file;
	}

	public static function format_bytes( $bytes ) {
		return size_format( (float) $bytes, 1 );
	}
}
