<?php
defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table and column identifiers are backtick-quoted; LIMIT values are integers. Identifiers cannot be bound as placeholders.

/**
 * Serialization-safe search & replace across the database, resumable.
 *
 * Values are never unserialized: serialized strings are rewritten token by
 * token and their length prefixes recomputed, so object payloads are safe.
 */
class WPOB_Search_Replace {

	const BATCH = 200;

	/** Build a replacement map covering plain and JSON-escaped URLs. */
	public static function build_map( array $pairs ) {
		$map = array();
		foreach ( $pairs as $from => $to ) {
			if ( '' === $from || $from === $to ) {
				continue;
			}
			$map[ $from ] = $to;
			$ef           = str_replace( '/', '\\/', $from );
			if ( $ef !== $from ) {
				$map[ $ef ] = str_replace( '/', '\\/', $to );
			}
		}
		return $map;
	}

	public static function replace_value( $value, array $map ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return $value;
		}
		$hit = false;
		foreach ( $map as $from => $to ) {
			if ( false !== strpos( $value, $from ) ) {
				$hit = true;
				break;
			}
		}
		if ( ! $hit ) {
			return $value;
		}
		if ( preg_match( '/^(?:[aOCsidb]:\d+[:;{]|N;)/', $value ) ) {
			return self::fix_serialized( $value, $map );
		}
		return strtr( $value, $map );
	}

	private static function fix_serialized( $s, array $map ) {
		$out = '';
		$i   = 0;
		$len = strlen( $s );
		while ( $i < $len ) {
			$p = strpos( $s, 's:', $i );
			if ( false === $p ) {
				$out .= substr( $s, $i );
				break;
			}
			if ( preg_match( '/\Gs:(\d+):"/', $s, $m, 0, $p ) ) {
				$n     = (int) $m[1];
				$start = $p + strlen( $m[0] );
				if ( '";' === substr( $s, $start + $n, 2 ) ) {
					$str  = substr( $s, $start, $n );
					$new  = self::replace_value( $str, $map ); // Handles serialized-inside-serialized.
					$out .= substr( $s, $i, $p - $i ) . 's:' . strlen( $new ) . ':"' . $new . '";';
					$i    = $start + $n + 2;
					continue;
				}
			}
			$out .= substr( $s, $i, $p + 2 - $i );
			$i    = $p + 2;
		}
		return $out;
	}

	public static function init_state( $prefix ) {
		global $wpdb;
		$like   = $wpdb->esc_like( $prefix ) . '%';
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) ); // phpcs:ignore WordPress.DB
		return array(
			'tables'  => array_values( (array) $tables ),
			'i'       => 0,
			'offset'  => 0,
			'changed' => 0,
			'done'    => false,
		);
	}

	/** Process one batch of rows. */
	public static function step( array &$st, array $map ) {
		global $wpdb;
		if ( $st['i'] >= count( $st['tables'] ) ) {
			$st['done'] = true;
			return;
		}
		$table = $st['tables'][ $st['i'] ];
		$qt    = '`' . str_replace( '`', '``', $table ) . '`';

		$pk = array();
		foreach ( (array) $wpdb->get_results( 'SHOW KEYS FROM ' . $qt . ' WHERE Key_name = \'PRIMARY\'', ARRAY_A ) as $k ) {
			$pk[ (int) $k['Seq_in_index'] ] = $k['Column_name'];
		}
		ksort( $pk );
		$pk = array_values( $pk );
		if ( ! $pk ) { // No primary key => cannot address rows safely.
			$st['i']++;
			$st['offset'] = 0;
			return;
		}
		$order = ' ORDER BY ' . implode( ',', array_map( static function ( $c ) {
			return '`' . str_replace( '`', '``', $c ) . '`';
		}, $pk ) );

		$rows = $wpdb->get_results( 'SELECT * FROM ' . $qt . $order . ' LIMIT ' . (int) $st['offset'] . ',' . self::BATCH, ARRAY_A );
		if ( ! $rows ) {
			$st['i']++;
			$st['offset'] = 0;
			return;
		}
		foreach ( $rows as $row ) {
			$set = array();
			foreach ( $row as $col => $val ) {
				if ( in_array( $col, $pk, true ) || 'guid' === $col || null === $val ) {
					continue;
				}
				$new = self::replace_value( $val, $map );
				if ( $new !== $val ) {
					$set[ $col ] = $new;
				}
			}
			if ( $set ) {
				$where = array();
				foreach ( $pk as $c ) {
					$where[ $c ] = $row[ $c ];
				}
				$wpdb->update( $table, $set, $where ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				++$st['changed'];
			}
		}
		$st['offset'] += count( $rows );
	}
}
