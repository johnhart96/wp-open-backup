<?php
defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are logged or returned as JSON text; they are never printed as HTML.

/**
 * Backup pipeline: init -> db -> scan -> zip -> finalize -> upload -> cleanup.
 *
 * params: scope (full|db|files), storages (ids), trigger (manual|schedule),
 *         existing (zip name: skip building, only upload that backup).
 */
class WPOB_Backup_Job extends WPOB_Job {

	/* ------------------------------------------------------------------ *
	 * Progress weights
	 * ------------------------------------------------------------------ */

	protected function weights() {
		$p     = $this->s['params'];
		$scope = isset( $p['scope'] ) ? $p['scope'] : 'full';
		if ( ! empty( $p['existing'] ) ) {
			return array( 'init' => 1, 'upload' => 90, 'cleanup' => 9 );
		}
		return array(
			'init'     => 2,
			'db'       => 'files' === $scope ? 0 : 15,
			'scan'     => 'db' === $scope ? 0 : 5,
			'zip'      => 'db' === $scope ? 3 : 50,
			'finalize' => 5,
			'upload'   => empty( $p['storages'] ) ? 0 : 25,
			'cleanup'  => 3,
		);
	}

	protected function step() {
		switch ( $this->s['stage'] ) {
			case 'init':
				$this->do_init();
				break;
			case 'db':
				$this->do_db();
				break;
			case 'scan':
				$this->do_scan();
				break;
			case 'zip':
				$this->do_zip();
				break;
			case 'finalize':
				$this->do_finalize();
				break;
			case 'upload':
				$this->do_upload();
				break;
			case 'cleanup':
				$this->do_cleanup();
				break;
			default:
				$this->fail( 'Unknown stage ' . $this->s['stage'] );
		}
	}

	/* ------------------------------------------------------------------ *
	 * init
	 * ------------------------------------------------------------------ */

	private function do_init() {
		$p = &$this->s['params'];
		$p['scope']    = isset( $p['scope'] ) && in_array( $p['scope'], array( 'full', 'db', 'files' ), true ) ? $p['scope'] : 'full';
		$p['storages'] = array_values( array_filter( (array) ( isset( $p['storages'] ) ? $p['storages'] : array() ) ) );

		// Start from a clean temp dir (job.json / job.lock are preserved).
		$this->cleanup_temp();

		if ( ! empty( $p['existing'] ) ) {
			$file = WPOB_Paths::backup_file( $p['existing'] );
			if ( ! $file || ! is_file( $file ) ) {
				throw new RuntimeException( 'Backup file not found.' );
			}
			$this->s['d']['name'] = basename( $file );
			$this->s['d']['meta'] = self::read_meta( basename( $file ) );
			WPOB_Logger::log( 'Uploading existing backup ' . basename( $file ) );
			$this->stage( $p['storages'] ? 'upload' : 'cleanup', __( 'Uploading…', 'wp-open-backup' ) );
			$this->init_upload();
			return;
		}

		if ( ! class_exists( 'ZipArchive' ) ) {
			WPOB_Logger::warn( 'PHP ZipArchive is not installed; backups can be created, but restoring on this server will need it.' );
		}
		if ( ! function_exists( 'deflate_init' ) ) {
			WPOB_Logger::warn( 'zlib deflate_init() missing; archive will be stored uncompressed.' );
		}

		$host = preg_replace( '/[^A-Za-z0-9-]+/', '-', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$host = trim( substr( $host, 0, 40 ), '-' );
		$name = sprintf( '%s_%s_%s_%s.zip', $host ? $host : 'site', wp_date( 'Y-m-d_His' ), $p['scope'], bin2hex( random_bytes( 4 ) ) );
		$free = @disk_free_space( WPOB_Paths::base() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false !== $free && $free < 50 * MB_IN_BYTES ) {
			throw new RuntimeException( 'Less than 50 MB of free disk space is available for backups.' );
		}

		$this->s['d'] = array(
			'name' => $name,
			'key'  => bin2hex( random_bytes( 8 ) ),
			'zip'  => array( 'pos' => 0, 'ebytes' => 0, 'count' => 0, 'offset' => 0, 'db_added' => false, 'done_bytes' => 0 ),
			'scan' => array( 'stack' => array( '' ), 'bytes' => 0, 'files' => 0, 'size' => 0 ),
		);
		WPOB_Logger::log( sprintf( 'Backup started (%s, scope: %s, storages: %s)', $p['trigger'] ?? 'manual', $p['scope'], $p['storages'] ? implode( ',', $p['storages'] ) : 'local only' ) );

		if ( 'files' === $p['scope'] ) {
			$this->stage( 'scan', __( 'Scanning files…', 'wp-open-backup' ) );
		} else {
			$this->s['d']['db'] = WPOB_DB_Dumper::init_state();
			$this->stage( 'db', __( 'Exporting database…', 'wp-open-backup' ) );
		}
	}

	/* ------------------------------------------------------------------ *
	 * db
	 * ------------------------------------------------------------------ */

	private function do_db() {
		$st = &$this->s['d']['db'];
		WPOB_DB_Dumper::step( $this->tmp( 'db.sql' ), $st );
		$total = count( $st['tables'] );
		$this->s['message'] = sprintf(
			/* translators: 1: table number, 2: total tables */
			__( 'Exporting database (table %1$d of %2$d)…', 'wp-open-backup' ),
			min( $st['i'] + 1, $total ),
			$total
		);
		$this->progress( $total ? ( $st['i'] + ( $st['offset'] ? 0.5 : 0 ) ) / $total : 1 );
		if ( $st['done'] ) {
			WPOB_Logger::log( sprintf( 'Database exported: %d tables, %d rows, %s', $total, $st['rows'], self::format_bytes( $st['bytes'] ) ) );
			if ( 'db' === $this->s['params']['scope'] ) {
				$this->stage( 'zip', __( 'Creating archive…', 'wp-open-backup' ) );
			} else {
				$this->stage( 'scan', __( 'Scanning files…', 'wp-open-backup' ) );
			}
		}
	}

	/* ------------------------------------------------------------------ *
	 * scan
	 * ------------------------------------------------------------------ */

	private function exclusions() {
		$s     = WPOB_Settings::all();
		$paths = array_map(
			static function ( $p ) {
				return trim( str_replace( '\\', '/', $p ), '/' );
			},
			WPOB_Settings::lines( $s['exclude_paths'] )
		);
		$paths = array_merge( $paths, array( '.git', '.svn', '.hg', '.DS_Store' ) );
		$ext   = array_map( static function ( $e ) {
			return strtolower( ltrim( trim( $e ), '.' ) );
		}, WPOB_Settings::lines( $s['exclude_ext'] ) );
		return array(
			'base'  => WPOB_Paths::base_relative(),
			'paths' => array_filter( $paths ),
			'ext'   => array_filter( $ext ),
			'max'   => max( 0, (int) $s['max_file_mb'] ) * MB_IN_BYTES,
		);
	}

	private static function excluded( $rel, array $ex ) {
		if ( $rel === $ex['base'] || 0 === strpos( $rel, $ex['base'] . '/' ) ) {
			return true;
		}
		$name = basename( $rel );
		foreach ( $ex['paths'] as $p ) {
			if ( $rel === $p || 0 === strpos( $rel, $p . '/' ) || fnmatch( $p, $rel ) ) {
				return true;
			}
			if ( false === strpos( $p, '/' ) && fnmatch( $p, $name ) ) {
				return true;
			}
		}
		return false;
	}

	private function do_scan() {
		$sc  = &$this->s['d']['scan'];
		$ex  = $this->exclusions();
		$root = WPOB_Paths::root();

		$fh = fopen( $this->tmp( 'files.lst' ), 'c+b' );
		ftruncate( $fh, $sc['bytes'] );
		fseek( $fh, $sc['bytes'] );

		$t0 = microtime( true );
		while ( $sc['stack'] && microtime( true ) - $t0 < 2 ) {
			$rel = array_pop( $sc['stack'] );
			$abs = '' === $rel ? $root : $root . '/' . $rel;
			$dh  = @opendir( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( ! $dh ) {
				$this->warn( 'Cannot read directory: ' . ( '' === $rel ? '/' : $rel ) );
				continue;
			}
			while ( false !== ( $e = readdir( $dh ) ) ) {
				if ( '.' === $e || '..' === $e ) {
					continue;
				}
				$r = '' === $rel ? $e : $rel . '/' . $e;
				$a = $abs . '/' . $e;
				if ( self::excluded( $r, $ex ) ) {
					continue;
				}
				if ( is_link( $a ) ) {
					if ( ! is_file( $a ) ) {
						continue; // Never follow directory symlinks.
					}
				} elseif ( is_dir( $a ) ) {
					$sc['stack'][] = $r;
					continue;
				}
				if ( ! is_file( $a ) || false !== strpbrk( $e, "\r\n" ) ) {
					continue;
				}
				$size = (int) @filesize( $a ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				if ( $ex['max'] && $size > $ex['max'] ) {
					$this->warn( sprintf( 'Skipped (larger than limit): %s', $r ) );
					continue;
				}
				if ( $ex['ext'] && in_array( strtolower( pathinfo( $e, PATHINFO_EXTENSION ) ), $ex['ext'], true ) ) {
					continue;
				}
				fwrite( $fh, $r . "\n" );
				++$sc['files'];
				$sc['size'] += $size;
			}
			closedir( $dh );
		}
		$sc['bytes'] = (int) ftell( $fh );
		fclose( $fh );

		/* translators: placeholders are values filled in at runtime (names, counts, sizes). */
		$this->s['message'] = sprintf( __( 'Scanning files… %s found', 'wp-open-backup' ), number_format_i18n( $sc['files'] ) );
		if ( ! $sc['stack'] ) {
			WPOB_Logger::log( sprintf( 'File scan finished: %d files, %s', $sc['files'], self::format_bytes( $sc['size'] ) ) );
			$this->stage( 'zip', __( 'Creating archive…', 'wp-open-backup' ) );
		}
	}

	/* ------------------------------------------------------------------ *
	 * zip
	 * ------------------------------------------------------------------ */

	private function writer() {
		$z = $this->s['d']['zip'];
		return new WPOB_Zip_Writer( $this->tmp( 'archive.zip' ), $this->tmp( 'entries.dat' ), $z['pos'], $z['ebytes'], $z['count'] );
	}

	private function do_zip() {
		$z     = &$this->s['d']['zip'];
		$level = max( 0, min( 9, (int) WPOB_Settings::get( 'compress_level', 6 ) ) );
		$w     = $this->writer();
		$root  = WPOB_Paths::root();

		if ( ! $z['db_added'] ) {
			if ( is_file( $this->tmp( 'db.sql' ) ) && ! $w->add_file( $this->tmp( 'db.sql' ), 'wpob-database.sql', $level ) ) {
				throw new RuntimeException( 'Could not add the database dump to the archive.' );
			}
			$z['db_added'] = true;
		}

		$eof = true;
		if ( is_file( $this->tmp( 'files.lst' ) ) ) {
			$lst = fopen( $this->tmp( 'files.lst' ), 'rb' );
			fseek( $lst, $z['offset'] );
			$t0    = microtime( true );
			$bytes = 0;
			$eof   = false;
			while ( microtime( true ) - $t0 < 2.5 && $bytes < 64 * MB_IN_BYTES ) {
				$line = fgets( $lst );
				if ( false === $line ) {
					$eof = true;
					break;
				}
				$rel = rtrim( $line, "\n" );
				$abs = $root . '/' . $rel;
				if ( '' === $rel || ! is_file( $abs ) || ! is_readable( $abs ) ) {
					$z['offset'] = (int) ftell( $lst );
					continue; // Vanished or unreadable since the scan.
				}
				$size = (int) @filesize( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				if ( ! $w->add_file( $abs, $rel, $level ) ) {
					$this->warn( 'Could not read file: ' . $rel );
				}
				$bytes             += $size;
				$z['done_bytes']   += $size;
				$z['offset']        = (int) ftell( $lst );
			}
			fclose( $lst );
		}

		$z['pos']    = $w->pos;
		$z['ebytes'] = $w->entries_bytes;
		$z['count']  = $w->count;
		$w->close();

		$total = max( 1, (int) $this->s['d']['scan']['size'] );
		$this->progress( min( 1, $z['done_bytes'] / $total ) );
		$this->s['message'] = sprintf(
			/* translators: 1: bytes done, 2: bytes total */
			__( 'Archiving files… %1$s of %2$s', 'wp-open-backup' ),
			self::format_bytes( $z['done_bytes'] ),
			self::format_bytes( $total )
		);
		if ( $eof ) {
			$this->stage( 'finalize', __( 'Finalizing archive…', 'wp-open-backup' ) );
		}
	}

	/* ------------------------------------------------------------------ *
	 * finalize
	 * ------------------------------------------------------------------ */

	private function manifest() {
		global $wpdb, $wp_version;
		$d = $this->s['d'];
		return array(
			'format'         => 1,
			'plugin_version' => WPOB_VERSION,
			'created'        => gmdate( 'c' ),
			'scope'          => $this->s['params']['scope'],
			'key_hash'       => hash( 'sha256', $d['key'] ),
			'site_url'       => site_url(),
			'home_url'       => home_url(),
			'abspath'        => WPOB_Paths::root(),
			'wp_version'     => $wp_version,
			'php_version'    => PHP_VERSION,
			'db_version'     => $wpdb->db_version(),
			'table_prefix'   => $wpdb->base_prefix,
			'charset'        => $wpdb->charset,
			'collate'        => $wpdb->collate,
			'multisite'      => is_multisite(),
			'files'          => (int) $d['scan']['files'],
			'tables'         => isset( $d['db'] ) ? count( $d['db']['tables'] ) : 0,
			'has_database'   => 'files' !== $this->s['params']['scope'],
			'has_files'      => 'db' !== $this->s['params']['scope'],
		);
	}

	private function do_finalize() {
		$d = &$this->s['d'];
		$w = $this->writer();
		$w->add_string( 'wpob-manifest.json', wp_json_encode( $this->manifest(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		$n = $w->finish();
		$w->close();

		if ( class_exists( 'ZipArchive' ) ) {
			$za = new ZipArchive();
			$rc = $za->open( $this->tmp( 'archive.zip' ) );
			if ( true !== $rc ) {
				throw new RuntimeException( 'Archive verification failed (cannot reopen, code ' . $rc . ').' );
			}
			if ( $za->numFiles !== $n ) {
				$za->close();
				throw new RuntimeException( sprintf( 'Archive verification failed: expected %d entries, found %d.', $n, $za->numFiles ) );
			}
			$za->close();
		}

		$dest = WPOB_Paths::base() . '/' . $d['name'];
		if ( ! rename( $this->tmp( 'archive.zip' ), $dest ) ) {
			throw new RuntimeException( 'Could not move the finished archive into place.' );
		}
		$d['meta'] = array(
			'name'     => $d['name'],
			'size'     => filesize( $dest ),
			'created'  => time(),
			'scope'    => $this->s['params']['scope'],
			'key'      => $d['key'],
			'site_url' => site_url(),
			'wp'       => get_bloginfo( 'version' ),
			'files'    => (int) $d['scan']['files'],
			'tables'   => isset( $d['db'] ) ? count( $d['db']['tables'] ) : 0,
			'trigger'  => isset( $this->s['params']['trigger'] ) ? $this->s['params']['trigger'] : 'manual',
			'uploads'  => array(),
		);
		self::write_meta( $d['meta'] );
		WPOB_Logger::log( sprintf( 'Archive created: %s (%s, %d entries)', $d['name'], self::format_bytes( $d['meta']['size'] ), $n ) );

		foreach ( array( 'db.sql', 'files.lst', 'entries.dat' ) as $f ) {
			@unlink( $this->tmp( $f ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}

		if ( $this->s['params']['storages'] ) {
			$this->stage( 'upload', __( 'Uploading…', 'wp-open-backup' ) );
			$this->init_upload();
		} else {
			$this->stage( 'cleanup', __( 'Cleaning up…', 'wp-open-backup' ) );
		}
	}

	/* ------------------------------------------------------------------ *
	 * upload
	 * ------------------------------------------------------------------ */

	private function init_upload() {
		$this->s['d']['up'] = array( 'queue' => $this->s['params']['storages'], 'i' => 0, 'state' => array(), 'tries' => 0, 'ok' => array() );
	}

	private function do_upload() {
		$d  = &$this->s['d'];
		$up = &$d['up'];
		if ( $up['i'] >= count( $up['queue'] ) ) {
			$this->stage( 'cleanup', __( 'Cleaning up…', 'wp-open-backup' ) );
			return;
		}
		$id      = $up['queue'][ $up['i'] ];
		$storage = WPOB_Storage::get_instance( $id );
		$file    = WPOB_Paths::base() . '/' . $d['name'];
		if ( ! $storage || ! $storage->is_configured() ) {
			$this->warn( sprintf( 'Storage "%s" is not configured; upload skipped.', $id ) );
			$up['i']++;
			$up['state'] = array();
			return;
		}

		$res = $storage->upload( $file, $d['name'], $up['state'], time() + 60 );
		if ( is_wp_error( $res ) ) {
			++$up['tries'];
			WPOB_Logger::warn( sprintf( 'Upload to %s failed (attempt %d): %s', $storage->label(), $up['tries'], $res->get_error_message() ) );
			if ( $up['tries'] >= 3 ) {
				$this->warn( sprintf( 'Upload to %s failed: %s', $storage->label(), $res->get_error_message() ) );
				$up['i']++;
				$up['state'] = array();
				$up['tries'] = 0;
			} else {
				sleep( 2 * $up['tries'] );
			}
			return;
		}
		$up['tries'] = 0;

		$total = max( 1, isset( $up['state']['total'] ) ? (int) $up['state']['total'] : 1 );
		$sent  = isset( $up['state']['sent'] ) ? (int) $up['state']['sent'] : 0;
		$count = count( $up['queue'] );
		$this->progress( ( $up['i'] + ( true === $res ? 1 : min( 0.99, $sent / $total ) ) ) / $count );
		$this->s['message'] = sprintf(
			/* translators: 1: storage label, 2: sent size, 3: total size */
			__( 'Uploading to %1$s… %2$s of %3$s', 'wp-open-backup' ),
			$storage->label(),
			self::format_bytes( $sent ),
			self::format_bytes( $total )
		);

		if ( true === $res ) {
			WPOB_Logger::log( sprintf( 'Uploaded %s to %s.', $d['name'], $storage->label() ) );
			$up['ok'][] = $id;
			$meta       = isset( $d['meta'] ) && is_array( $d['meta'] ) ? $d['meta'] : array();
			if ( $meta ) {
				$meta['uploads'][ $id ] = time();
				$d['meta']              = $meta;
				self::write_meta( $meta );
			}
			$up['i']++;
			$up['state'] = array();
		}
	}

	/* ------------------------------------------------------------------ *
	 * cleanup / retention
	 * ------------------------------------------------------------------ */

	private function do_cleanup() {
		$d        = $this->s['d'];
		$settings = WPOB_Settings::all();
		$ok       = isset( $d['up']['ok'] ) ? $d['up']['ok'] : array();

		// Remote retention.
		$keep = (int) $settings['retention_remote'];
		if ( $keep > 0 ) {
			foreach ( $ok as $id ) {
				$storage = WPOB_Storage::get_instance( $id );
				$files   = $storage ? $storage->list_files() : array();
				if ( is_wp_error( $files ) ) {
					$this->warn( sprintf( 'Retention check on %s failed: %s', $storage->label(), $files->get_error_message() ) );
					continue;
				}
				$names = array();
				foreach ( $files as $f ) {
					if ( self::is_our_archive_name( $f['name'] ) ) {
						$names[] = $f['name'];
					}
				}
				rsort( $names ); // Names embed a sortable timestamp.
				foreach ( array_slice( $names, $keep ) as $old ) {
					$r = $storage->delete( $old );
					if ( is_wp_error( $r ) ) {
						$this->warn( sprintf( 'Could not delete old backup %s from %s: %s', $old, $storage->label(), $r->get_error_message() ) );
					} else {
						WPOB_Logger::log( sprintf( 'Retention: removed %s from %s.', $old, $storage->label() ) );
					}
				}
			}
		}

		// Local retention / delete-after-upload.
		$wanted = isset( $this->s['params']['storages'] ) ? count( $this->s['params']['storages'] ) : 0;
		if ( $settings['delete_local_after_up'] && $wanted && count( $ok ) === $wanted ) {
			self::delete_backup( $d['name'] );
			WPOB_Logger::log( 'Local copy removed after successful upload.' );
		}
		$keep_local = (int) $settings['retention_local'];
		if ( $keep_local > 0 ) {
			$list = self::list_backups();
			foreach ( array_slice( $list, $keep_local ) as $old ) {
				self::delete_backup( $old['name'] );
				WPOB_Logger::log( 'Retention: removed local backup ' . $old['name'] );
			}
		}

		$msg = ! empty( $this->s['warnings'] )
			/* translators: placeholders are values filled in at runtime (names, counts, sizes). */
			? sprintf( __( 'Backup finished with %d warning(s).', 'wp-open-backup' ), count( $this->s['warnings'] ) )
			: __( 'Backup completed successfully.', 'wp-open-backup' );
		$this->finish( $msg );
	}

	/* ------------------------------------------------------------------ *
	 * Backup catalogue (static helpers used by the UI too)
	 * ------------------------------------------------------------------ */

	public static function is_our_archive_name( $name ) {
		return (bool) preg_match( '/^[A-Za-z0-9-]+_\d{4}-\d{2}-\d{2}_\d{6}_(full|db|files)_[a-f0-9]{8}\.zip$/', $name );
	}

	public static function write_meta( array $meta ) {
		file_put_contents( WPOB_Paths::meta_file( $meta['name'] ), wp_json_encode( $meta ) );
	}

	public static function read_meta( $zip_name ) {
		$f = WPOB_Paths::meta_file( $zip_name );
		if ( is_readable( $f ) ) {
			$m = json_decode( (string) file_get_contents( $f ), true );
			if ( is_array( $m ) ) {
				return $m;
			}
		}
		return array();
	}

	/** All local backups, newest first. */
	public static function list_backups() {
		$out = array();
		foreach ( (array) glob( WPOB_Paths::base() . '/*.zip' ) as $zip ) {
			$name = basename( $zip );
			$meta = self::read_meta( $name );
			$out[] = array_merge(
				array(
					'name'    => $name,
					'size'    => filesize( $zip ),
					'created' => filemtime( $zip ),
					'scope'   => 'full',
					'key'     => '',
					'uploads' => array(),
					'trigger' => '',
				),
				$meta,
				array( 'size' => filesize( $zip ) )
			);
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return $b['created'] <=> $a['created'];
			}
		);
		return $out;
	}

	public static function delete_backup( $zip_name ) {
		$f = WPOB_Paths::backup_file( $zip_name );
		if ( ! $f ) {
			return false;
		}
		@unlink( $f ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		@unlink( WPOB_Paths::meta_file( $zip_name ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return true;
	}
}
