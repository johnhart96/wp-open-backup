<?php
defined( 'ABSPATH' ) || exit;

/**
 * Executes a WP Open Backup SQL dump (one statement per line) in resumable slices.
 */
class WPOB_SQL_Importer {

	/** Collation fallbacks for importing a newer-MySQL dump into an older server. */
	private static $collations = array(
		'utf8mb4_0900_ai_ci'       => 'utf8mb4_unicode_520_ci',
		'utf8mb4_unicode_520_ci'   => 'utf8mb4_unicode_ci',
		'utf8mb4_unicode_ci'       => 'utf8mb4_general_ci',
		'utf8mb4'                  => 'utf8',
	);

	/**
	 * @param string $file   SQL file.
	 * @param array  $st     State: pos, statements, size.
	 * @param string $from_prefix Table prefix inside the dump ('' = unchanged).
	 * @param string $to_prefix   Table prefix on this site.
	 * @param float  $deadline    microtime() to stop at.
	 * @return true|WP_Error true on success (check $st['done']).
	 */
	public static function step( $file, array &$st, $from_prefix, $to_prefix, $deadline ) {
		global $wpdb;
		$fh = fopen( $file, 'rb' );
		if ( ! $fh ) {
			return new WP_Error( 'wpob_sql', 'Cannot read SQL file.' );
		}
		fseek( $fh, $st['pos'] );
		$wpdb->suppress_errors( true );

		while ( ( $line = fgets( $fh ) ) !== false ) {
			$st['pos'] = (int) ftell( $fh );
			$line      = rtrim( $line, "\r\n" );
			if ( '' === $line || '-' === $line[0] && 0 === strpos( $line, '--' ) ) {
				continue;
			}
			if ( ';' === substr( $line, -1 ) ) {
				$line = substr( $line, 0, -1 );
			}
			$line = self::rewrite( $line, $from_prefix, $to_prefix );

			$ok = $wpdb->query( $line ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( false === $ok ) {
				$err = $wpdb->last_error;
				if ( false !== stripos( $err, 'collation' ) || false !== stripos( $err, 'character set' ) ) {
					$fixed = strtr( $line, self::$collations );
					$ok    = ( $fixed !== $line ) ? $wpdb->query( $fixed ) : false; // phpcs:ignore WordPress.DB.PreparedSQL
				}
				if ( false === $ok ) {
					fclose( $fh );
					$wpdb->suppress_errors( false );
					return new WP_Error( 'wpob_sql', sprintf( 'SQL error: %s (near: %s)', $err, substr( $line, 0, 160 ) ) );
				}
			}
			++$st['statements'];

			// Never pause between a DROP and its CREATE (the table would be missing).
			$is_ddl = 0 === strncmp( $line, 'DROP TABLE', 10 ) || 0 === strncmp( $line, 'CREATE TABLE', 12 );
			if ( ! $is_ddl && microtime( true ) >= $deadline ) {
				break;
			}
		}
		if ( feof( $fh ) ) {
			$st['done'] = true;
		}
		fclose( $fh );
		$wpdb->suppress_errors( false );
		return true;
	}

	/** Prefix rewrite and INSERT -> REPLACE (so a re-run or a pre-seeded row never collides). */
	private static function rewrite( $sql, $from, $to ) {
		if ( 0 === strncmp( $sql, 'INSERT INTO ', 12 ) ) {
			$sql = 'REPLACE INTO ' . substr( $sql, 12 );
		}
		if ( '' !== $from && $from !== $to ) {
			$sql = preg_replace(
				'/^(DROP TABLE IF EXISTS |CREATE TABLE |REPLACE INTO )`' . preg_quote( $from, '/' ) . '/',
				'$1`' . addcslashes( $to, '\\$' ),
				$sql,
				1
			);
		}
		return $sql;
	}
}
