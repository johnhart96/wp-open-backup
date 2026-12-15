<?php
defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are logged or returned as JSON text; they are never printed as HTML.

/**
 * Restore pipeline: init -> extract -> dbprep -> dbimport -> replace -> finish.
 *
 * params: file (zip name), restore_files (bool), restore_db (bool)
 *
 * While the database is being replaced the logged-in session may disappear, so
 * every step is authorised by the job token rather than by cookies, and the
 * plugin keeps itself active in the restored options table.
 */
class WPOB_Restore_Job extends WPOB_Job {

	protected function weights() {
		$p = $this->s['params'];
		return array(
			'init'     => 2,
			'extract'  => ! empty( $p['restore_files'] ) ? 45 : 0,
			'dbprep'   => ! empty( $p['restore_db'] ) ? 3 : 0,
			'dbimport' => ! empty( $p['restore_db'] ) ? 40 : 0,
			'replace'  => ! empty( $p['restore_db'] ) ? 8 : 0,
			'finish'   => 2,
		);
	}

	protected function step() {
		switch ( $this->s['stage'] ) {
			case 'init':
				$this->do_init();
				break;
			case 'extract':
				$this->do_extract();
				break;
			case 'dbprep':
				$this->do_dbprep();
				break;
			case 'dbimport':
				$this->do_dbimport();
				break;
			case 'replace':
				$this->do_replace();
				break;
			case 'finish':
				$this->do_finish();
				break;
			default:
				$this->fail( 'Unknown stage ' . $this->s['stage'] );
		}
	}

	private function open_zip() {
		if ( ! class_exists( 'ZipArchive' ) ) {
			throw new RuntimeException( 'The PHP ZipArchive extension is required to restore backups.' );
		}
		$path = WPOB_Paths::backup_file( $this->s['params']['file'] );
		$za   = new ZipArchive();
		if ( ! $path || true !== $za->open( $path ) ) {
			throw new RuntimeException( 'Cannot open the backup archive.' );
		}
		return $za;
	}

	/** Return the manifest of a backup archive, or WP_Error. */
	public static function read_manifest( $zip_path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'wpob_zip', __( 'The PHP ZipArchive extension is required.', 'wp-open-backup' ) );
		}
		$za = new ZipArchive();
		if ( true !== $za->open( $zip_path ) ) {
			return new WP_Error( 'wpob_zip', __( 'The file is not a valid ZIP archive.', 'wp-open-backup' ) );
		}
		$json = $za->getFromName( 'wpob-manifest.json' );
		$za->close();
		$m = $json ? json_decode( $json, true ) : null;
		if ( ! is_array( $m ) || empty( $m['format'] ) ) {
			return new WP_Error( 'wpob_manifest', __( 'This is not a WP Open Backup archive (manifest missing).', 'wp-open-backup' ) );
		}
		return $m;
	}

	/* ------------------------------------------------------------------ *
	 * init
	 * ------------------------------------------------------------------ */

	private function do_init() {
		global $wpdb;
		$p = &$this->s['params'];
		$this->cleanup_temp();

		$path = WPOB_Paths::backup_file( isset( $p['file'] ) ? $p['file'] : '' );
		if ( ! $path || ! is_file( $path ) ) {
			throw new RuntimeException( 'Backup file not found.' );
		}
		$m = self::read_manifest( $path );
		if ( is_wp_error( $m ) ) {
			throw new RuntimeException( $m->get_error_message() );
		}
		if ( ! empty( $m['multisite'] ) !== is_multisite() ) {
			throw new RuntimeException( 'Backup and this site differ in multisite mode; restore is not supported across them.' );
		}
		$p['restore_files'] = ! empty( $p['restore_files'] ) && ! empty( $m['has_files'] );
		$p['restore_db']    = ! empty( $p['restore_db'] ) && ! empty( $m['has_database'] );
		if ( ! $p['restore_files'] && ! $p['restore_db'] ) {
			throw new RuntimeException( 'Nothing to restore: the archive does not contain the selected parts.' );
		}

		// Snapshot this site's own plugin options so they survive the DB overwrite.
		$rows = $wpdb->get_results( "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE 'wpob\\_%'", ARRAY_A ); // phpcs:ignore WordPress.DB
		$za   = $this->open_zip();
		$this->s['d'] = array(
			'manifest'  => $m,
			'keep'      => $rows,
			'home'      => home_url(),
			'siteurl'   => site_url(),
			'abspath'   => WPOB_Paths::root(),
			'prefix'    => $wpdb->base_prefix,
			'extract'   => array( 'i' => 0, 'n' => $za->numFiles, 'errors' => 0, 'files' => 0 ),
			'sql'       => array( 'pos' => 0, 'statements' => 0, 'size' => 0, 'done' => false ),
		);
		$za->close();
		WPOB_Logger::log( sprintf( 'Restore started from %s (files: %s, database: %s).', $p['file'], $p['restore_files'] ? 'yes' : 'no', $p['restore_db'] ? 'yes' : 'no' ) );

		if ( $p['restore_files'] ) {
			$this->stage( 'extract', __( 'Restoring files…', 'wp-open-backup' ) );
		} else {
			$this->stage( 'dbprep', __( 'Preparing database import…', 'wp-open-backup' ) );
		}
	}

	/* ------------------------------------------------------------------ *
	 * extract
	 * ------------------------------------------------------------------ */

	/** True if an archive entry must never be written to disk by a restore. */
	private function skip_entry( $name ) {
		if ( '' === $name || 'wpob-manifest.json' === $name || 'wpob-database.sql' === $name || 'wp-config.php' === $name ) {
			return true;
		}
		$own = WPOB_Paths::relative( untrailingslashit( WPOB_DIR ) );
		$bak = WPOB_Paths::base_relative();
		foreach ( array( $own, $bak ) as $prot ) {
			if ( $name === $prot || 0 === strpos( $name, $prot . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	private static function safe_name( $name ) {
		if ( false !== strpos( $name, "\0" ) || '/' === ( $name[0] ?? '' ) || preg_match( '#(^|/)\.\.(/|$)#', $name ) || preg_match( '#^[A-Za-z]:#', $name ) || false !== strpos( $name, '\\' ) ) {
			return false;
		}
		return true;
	}

	private function do_extract() {
		$e    = &$this->s['d']['extract'];
		$za   = $this->open_zip();
		$root = WPOB_Paths::root();
		$t0   = microtime( true );

		while ( $e['i'] < $e['n'] && microtime( true ) - $t0 < 3 ) {
			$stat = $za->statIndex( $e['i'] );
			++$e['i'];
			if ( ! $stat ) {
				continue;
			}
			$name = $stat['name'];
			if ( ! self::safe_name( $name ) ) {
				$this->warn( 'Skipped unsafe path in archive.' );
				continue;
			}
			$name = rtrim( $name, '/' );
			if ( $this->skip_entry( $name ) ) {
				continue;
			}
			$target = $root . '/' . $name;
			if ( '/' === substr( $stat['name'], -1 ) ) {
				wp_mkdir_p( $target );
				continue;
			}
			wp_mkdir_p( dirname( $target ) );
			if ( is_dir( $target ) ) {
				$this->warn( 'Cannot overwrite directory with file: ' . $name );
				continue;
			}
			$in  = $za->getStream( $stat['name'] );
			$out = $in ? @fopen( $target, 'wb' ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( ! $in || ! $out ) {
				if ( $in ) {
					fclose( $in );
				}
				++$e['errors'];
				if ( $e['errors'] <= 25 ) {
					$this->warn( 'Could not write: ' . $name );
				}
				if ( $e['errors'] > 500 ) {
					$za->close();
					throw new RuntimeException( 'Too many files could not be written; check file permissions.' );
				}
				continue;
			}
			stream_copy_to_stream( $in, $out );
			fclose( $in );
			fclose( $out );
			@touch( $target, (int) $stat['mtime'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			++$e['files'];
		}
		$za->close();

		$this->progress( $e['n'] ? $e['i'] / $e['n'] : 1 );
		/* translators: placeholders are values filled in at runtime (names, counts, sizes). */
		$this->s['message'] = sprintf( __( 'Restoring files… %1$s of %2$s', 'wp-open-backup' ), number_format_i18n( $e['i'] ), number_format_i18n( $e['n'] ) );
		if ( $e['i'] >= $e['n'] ) {
			WPOB_Logger::log( sprintf( 'Files restored: %d (%d errors).', $e['files'], $e['errors'] ) );
			if ( $this->s['params']['restore_db'] ) {
				$this->stage( 'dbprep', __( 'Preparing database import…', 'wp-open-backup' ) );
			} else {
				$this->stage( 'finish', __( 'Finishing…', 'wp-open-backup' ) );
			}
		}
	}

	/* ------------------------------------------------------------------ *
	 * database
	 * ------------------------------------------------------------------ */

	private function do_dbprep() {
		$za = $this->open_zip();
		$in = $za->getStream( 'wpob-database.sql' );
		if ( ! $in ) {
			$za->close();
			throw new RuntimeException( 'The archive has no database dump.' );
		}
		$out = fopen( $this->tmp( 'restore.sql' ), 'wb' );
		stream_copy_to_stream( $in, $out );
		fclose( $in );
		fclose( $out );
		$za->close();
		$this->s['d']['sql']['size'] = filesize( $this->tmp( 'restore.sql' ) );
		$this->stage( 'dbimport', __( 'Importing database…', 'wp-open-backup' ) );
	}

	private function do_dbimport() {
		$d   = &$this->s['d'];
		$sql = &$d['sql'];
		$res = WPOB_SQL_Importer::step(
			$this->tmp( 'restore.sql' ),
			$sql,
			$d['manifest']['table_prefix'],
			$d['prefix'],
			microtime( true ) + 2.5
		);
		$this->ensure_plugin_active();
		if ( is_wp_error( $res ) ) {
			throw new RuntimeException( $res->get_error_message() );
		}
		$this->progress( $sql['size'] ? $sql['pos'] / $sql['size'] : 1 );
		/* translators: placeholders are values filled in at runtime (names, counts, sizes). */
		$this->s['message'] = sprintf( __( 'Importing database… %s statements', 'wp-open-backup' ), number_format_i18n( $sql['statements'] ) );
		if ( $sql['done'] ) {
			WPOB_Logger::log( sprintf( 'Database imported (%d statements).', $sql['statements'] ) );
			$this->fix_prefix();
			$this->restore_own_options();
			$map = $this->replacement_map();
			if ( $map ) {
				$d['sr'] = WPOB_Search_Replace::init_state( $d['prefix'] );
				$this->stage( 'replace', __( 'Updating URLs…', 'wp-open-backup' ) );
			} else {
				$this->stage( 'finish', __( 'Finishing…', 'wp-open-backup' ) );
			}
		}
	}

	/** Keep this plugin active even if the restored active_plugins list lacks it. */
	private function ensure_plugin_active() {
		global $wpdb;
		$this->restore_own_options();
		$me  = plugin_basename( WPOB_FILE );
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'active_plugins' ) ); // phpcs:ignore WordPress.DB
		$arr = $raw ? maybe_unserialize( $raw ) : array();
		$arr = is_array( $arr ) ? $arr : array();
		if ( ! in_array( $me, $arr, true ) ) {
			$arr[] = $me;
			$wpdb->query( $wpdb->prepare( "REPLACE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'yes')", 'active_plugins', serialize( $arr ) ) ); // phpcs:ignore WordPress.DB
		}
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'active_plugins', 'options' );
	}

	private function restore_own_options() {
		global $wpdb;
		foreach ( (array) $this->s['d']['keep'] as $row ) {
			$wpdb->query( $wpdb->prepare( "REPLACE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)", $row['option_name'], $row['option_value'], $row['autoload'] ) ); // phpcs:ignore WordPress.DB
		}
		wp_cache_delete( 'alloptions', 'options' );
	}

	/** When the backup used a different table prefix, fix the prefixed keys inside options/usermeta. */
	private function fix_prefix() {
		global $wpdb;
		$from = $this->s['d']['manifest']['table_prefix'];
		$to   = $this->s['d']['prefix'];
		if ( $from === $to ) {
			return;
		}
		$len = strlen( $from );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_name = CONCAT(%s, SUBSTRING(option_name, %d)) WHERE option_name LIKE %s", $to, $len + 1, $wpdb->esc_like( $from ) . '%' ) ); // phpcs:ignore WordPress.DB
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->usermeta} SET meta_key = CONCAT(%s, SUBSTRING(meta_key, %d)) WHERE meta_key LIKE %s", $to, $len + 1, $wpdb->esc_like( $from ) . '%' ) ); // phpcs:ignore WordPress.DB
		WPOB_Logger::log( sprintf( 'Table prefix mapped from %s to %s.', $from, $to ) );
	}

	private function replacement_map() {
		$d = $this->s['d'];
		$m = $d['manifest'];
		$pairs = array();
		foreach ( array( 'site_url' => $d['siteurl'], 'home_url' => $d['home'] ) as $key => $now ) {
			if ( ! empty( $m[ $key ] ) && untrailingslashit( $m[ $key ] ) !== untrailingslashit( $now ) ) {
				$pairs[ untrailingslashit( $m[ $key ] ) ] = untrailingslashit( $now );
			}
		}
		if ( ! empty( $m['abspath'] ) && strlen( $m['abspath'] ) > 4 && $m['abspath'] !== $d['abspath'] ) {
			$pairs[ $m['abspath'] ] = $d['abspath'];
		}
		return WPOB_Search_Replace::build_map( $pairs );
	}

	private function do_replace() {
		$d  = &$this->s['d'];
		$st = &$d['sr'];
		$t0 = microtime( true );
		do {
			WPOB_Search_Replace::step( $st, $this->replacement_map() );
		} while ( ! $st['done'] && microtime( true ) - $t0 < 2.5 );
		$this->ensure_plugin_active();
		$n = max( 1, count( $st['tables'] ) );
		$this->progress( min( 1, $st['i'] / $n ) );
		/* translators: placeholders are values filled in at runtime (names, counts, sizes). */
		$this->s['message'] = sprintf( __( 'Updating URLs… table %1$d of %2$d', 'wp-open-backup' ), min( $st['i'] + 1, $n ), $n );
		if ( $st['done'] ) {
			WPOB_Logger::log( sprintf( 'URL replacement finished (%d rows changed).', $st['changed'] ) );
			$this->stage( 'finish', __( 'Finishing…', 'wp-open-backup' ) );
		}
	}

	private function do_finish() {
		global $wpdb;
		if ( $this->s['params']['restore_db'] ) {
			$this->restore_own_options();
			$this->ensure_plugin_active();
			$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%'" ); // phpcs:ignore WordPress.DB
			delete_option( 'rewrite_rules' );
			$this->s['relogin'] = true;
		}
		if ( function_exists( 'opcache_reset' ) && $this->s['params']['restore_files'] ) {
			@opcache_reset(); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		wp_cache_flush();
		$this->finish( __( 'Restore completed. You may need to log in again.', 'wp-open-backup' ) );
	}
}
