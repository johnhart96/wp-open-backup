<?php
defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are logged or returned as JSON text; they are never printed as HTML.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table and column identifiers are backtick-quoted; LIMIT values are integers. Identifiers cannot be bound as placeholders.

/**
 * Resumable SQL dump. Output is one statement per line (newlines inside values
 * are escaped), which makes the import side a trivial, memory-safe line reader.
 */
class WPOB_DB_Dumper {

	const BATCH_ROWS  = 500;
	const MAX_STMT    = 1048576;

	/** Base tables to dump, honouring prefix + exclusion settings. */
	public static function tables() {
		global $wpdb;
		$settings = WPOB_Settings::all();
		$exclude  = array_map( 'strtolower', WPOB_Settings::lines( $settings['exclude_tables'] ) );
		$rows     = $wpdb->get_results( 'SHOW FULL TABLES WHERE Table_type = \'BASE TABLE\'', ARRAY_N );
		$tables   = array();
		foreach ( (array) $rows as $row ) {
			$t = $row[0];
			if ( ! $settings['db_all_tables'] && 0 !== strpos( $t, $wpdb->base_prefix ) ) {
				continue;
			}
			$short = strtolower( 0 === strpos( $t, $wpdb->base_prefix ) ? substr( $t, strlen( $wpdb->base_prefix ) ) : $t );
			if ( in_array( strtolower( $t ), $exclude, true ) || in_array( $short, $exclude, true ) ) {
				continue;
			}
			$tables[] = $t;
		}
		return $tables;
	}

	public static function init_state() {
		global $wpdb;
		$tables = self::tables();
		$rows   = 0;
		foreach ( $tables as $t ) {
			$rows += (int) $wpdb->get_var( 'SHOW TABLE STATUS LIKE \'' . esc_sql( $wpdb->esc_like( $t ) ) . '\'', 4 );
		}
		return array(
			'tables'  => $tables,
			'i'       => 0,
			'offset'  => 0,
			'started' => false,
			'cols'    => array(),
			'pk'      => array(),
			'bytes'   => 0,
			'rows'    => 0,
			'est'     => max( 1, $rows ),
			'done'    => false,
		);
	}

	/**
	 * Perform one unit of work. Returns when $st['done'] is true.
	 */
	public static function step( $file, array &$st ) {
		$fh = fopen( $file, 'c+b' );
		if ( ! $fh ) {
			throw new RuntimeException( 'Cannot write ' . $file );
		}
		try {
			$next = $st;
			if ( ! ftruncate( $fh, $st['bytes'] ) || 0 !== fseek( $fh, $st['bytes'] ) ) {
				throw new RuntimeException( 'Cannot resume SQL dump.' );
			}
			self::write_batch( $fh, $next );
			if ( ! fflush( $fh ) ) {
				throw new RuntimeException( 'Cannot flush SQL dump.' );
			}
			$next['bytes'] = ftell( $fh );
			if ( false === $next['bytes'] ) {
				throw new RuntimeException( 'Cannot read SQL dump position.' );
			}
		} finally {
			fclose( $fh );
		}
		// Only checkpoint a fully written batch.
		$st = $next;
	}

	private static function write( $fh, $data ) {
		if ( strlen( $data ) !== fwrite( $fh, $data ) ) {
			throw new RuntimeException( 'Incomplete write to SQL dump.' );
		}
	}

	private static function write_batch( $fh, array &$st ) {
		global $wpdb;

		if ( 0 === $st['bytes'] && 0 === $st['i'] && ! $st['started'] ) {
			$charset = $wpdb->charset ? $wpdb->charset : 'utf8mb4';
			self::write(
				$fh,
				"-- WP Open Backup SQL dump\n-- Created: " . gmdate( 'c' ) . "\n"
				. 'SET NAMES ' . $charset . ";\nSET FOREIGN_KEY_CHECKS=0;\nSET UNIQUE_CHECKS=0;\nSET sql_mode='NO_AUTO_VALUE_ON_ZERO';\n"
			);
		}

		if ( $st['i'] >= count( $st['tables'] ) ) {
			self::write( $fh, "SET FOREIGN_KEY_CHECKS=1;\nSET UNIQUE_CHECKS=1;\n-- End of dump\n" );
			$st['done']  = true;
			return;
		}

		$table = $st['tables'][ $st['i'] ];
		$qt    = '`' . str_replace( '`', '``', $table ) . '`';

		if ( ! $st['started'] ) {
			$create = $wpdb->get_row( 'SHOW CREATE TABLE ' . $qt, ARRAY_N );
			if ( ! $create || empty( $create[1] ) ) {
				throw new RuntimeException( 'Cannot read structure of table ' . $table . ': ' . $wpdb->last_error );
			}
			self::write( $fh, 'DROP TABLE IF EXISTS ' . $qt . ";\n" . preg_replace( '/\s*[\r\n]+\s*/', ' ', $create[1] ) . ";\n" );

			$st['cols'] = array();
			foreach ( (array) $wpdb->get_results( 'SHOW COLUMNS FROM ' . $qt, ARRAY_A ) as $c ) {
				$st['cols'][] = array( $c['Field'], (bool) preg_match( '/blob|binary|bit/i', $c['Type'] ) );
			}
			$st['pk'] = array();
			foreach ( (array) $wpdb->get_results( 'SHOW KEYS FROM ' . $qt . ' WHERE Key_name = \'PRIMARY\'', ARRAY_A ) as $k ) {
				$st['pk'][ (int) $k['Seq_in_index'] ] = $k['Column_name'];
			}
			ksort( $st['pk'] );
			$st['pk']      = array_values( $st['pk'] );
			$st['started'] = true;
			$st['offset']  = 0;
		}

		$order = '';
		if ( $st['pk'] ) {
			$order = ' ORDER BY ' . implode( ',', array_map( static function ( $c ) {
				return '`' . str_replace( '`', '``', $c ) . '`';
			}, $st['pk'] ) );
		}
		$rows = $wpdb->get_results( 'SELECT * FROM ' . $qt . $order . ' LIMIT ' . (int) $st['offset'] . ',' . self::BATCH_ROWS, ARRAY_N );
		if ( null === $rows || '' !== $wpdb->last_error ) {
			throw new RuntimeException( 'Query failed on ' . $table . ': ' . $wpdb->last_error );
		}

		if ( ! $rows ) {
			// Table finished.
			$st['i']++;
			$st['started'] = false;
			$st['offset']  = 0;
			return;
		}

		$cols_sql = '(' . implode( ',', array_map( static function ( $c ) {
			return '`' . str_replace( '`', '``', $c[0] ) . '`';
		}, $st['cols'] ) ) . ')';
		$prefix   = 'INSERT INTO ' . $qt . ' ' . $cols_sql . ' VALUES ';
		$stmt     = '';
		foreach ( $rows as $row ) {
			$vals = array();
			foreach ( $row as $idx => $v ) {
				if ( null === $v ) {
					$vals[] = 'NULL';
				} elseif ( ! empty( $st['cols'][ $idx ][1] ) ) {
					$vals[] = '' === $v ? "''" : '0x' . bin2hex( $v );
				} else {
					$vals[] = "'" . self::esc( $v ) . "'";
				}
			}
			$tuple = '(' . implode( ',', $vals ) . ')';
			if ( '' !== $stmt && strlen( $stmt ) + strlen( $tuple ) > self::MAX_STMT ) {
				self::write( $fh, $stmt . ";\n" );
				$stmt = '';
			}
			$stmt .= ( '' === $stmt ? $prefix : ',' ) . $tuple;
		}
		if ( '' !== $stmt ) {
			self::write( $fh, $stmt . ";\n" );
		}
		$st['offset'] += count( $rows );
		$st['rows']   += count( $rows );
	}

	public static function esc( $s ) {
		return strtr(
			(string) $s,
			array(
				'\\'   => '\\\\',
				"\0"   => '\\0',
				"\n"   => '\\n',
				"\r"   => '\\r',
				"'"    => "\\'",
				"\x1a" => '\\Z',
			)
		);
	}
}
