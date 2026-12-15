<?php
/**
 * WP Open Backup – standalone installer.
 *
 * Upload this file together with a WP Open Backup archive (.zip) to an empty
 * directory on the destination server, then open it in your browser. It does
 * not need WordPress: it extracts the archive, writes the database settings
 * into wp-config.php, imports the database and rewrites URLs.
 *
 * SECURITY: the installer asks for the backup's "installer key" (shown next to
 * the backup in WordPress). DELETE this file and the archive when finished.
 *
 * License: GPL-2.0-or-later
 */

@set_time_limit( 0 );
@ignore_user_abort( true );
@ini_set( 'memory_limit', '512M' );
error_reporting( E_ALL & ~E_NOTICE & ~E_DEPRECATED );
mysqli_report( MYSQLI_REPORT_OFF );

define( 'WPOB_INST_DIR', str_replace( '\\', '/', __DIR__ ) );
define( 'WPOB_INST_DONE', WPOB_INST_DIR . '/.wpob-installer-done' );

function h( $s ) {
	return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
}

function inst_archives() {
	$out = array();
	if ( ! class_exists( 'ZipArchive' ) ) {
		return $out;
	}
	foreach ( (array) glob( WPOB_INST_DIR . '/*.zip' ) as $f ) {
		$za = new ZipArchive();
		if ( true !== $za->open( $f ) ) {
			continue;
		}
		$json = $za->getFromName( 'wpob-manifest.json' );
		$cfg  = $za->getFromName( 'wp-config.php' );
		$za->close();
		$m = $json ? json_decode( $json, true ) : null;
		if ( is_array( $m ) && ! empty( $m['format'] ) ) {
			$out[ basename( $f ) ] = array( 'manifest' => $m, 'config' => (string) $cfg, 'size' => filesize( $f ) );
		}
	}
	return $out;
}

function inst_config_value( $config, $name ) {
	if ( preg_match( '/define\(\s*[\'"]' . preg_quote( $name, '/' ) . '[\'"]\s*,\s*([\'"])(.*?)\1\s*\)/s', $config, $m ) ) {
		return stripslashes( $m[2] );
	}
	return '';
}

function inst_page( $title, $body ) {
	header( 'Content-Type: text/html; charset=utf-8' );
	header( 'X-Robots-Tag: noindex, nofollow' );
	echo '<!doctype html><html><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow"><title>' . h( $title ) . '</title>
<style>
body{font:15px/1.5 -apple-system,Segoe UI,Roboto,sans-serif;background:#f0f0f1;color:#1d2327;margin:0}
main{max-width:720px;margin:40px auto;background:#fff;border:1px solid #c3c4c7;border-radius:6px;padding:8px 32px 28px}
h1{font-size:22px} label{display:block;margin:12px 0 4px;font-weight:600} small{color:#646970;font-weight:400}
input[type=text],input[type=password],select{width:100%;padding:7px 9px;border:1px solid #8c8f94;border-radius:4px;box-sizing:border-box;font-size:14px}
button,.btn{background:#2271b1;color:#fff;border:0;border-radius:4px;padding:10px 20px;font-size:15px;cursor:pointer;text-decoration:none;display:inline-block;margin-top:18px}
.btn.red{background:#b32d2e} .err{background:#fcf0f1;border-left:4px solid #d63638;padding:10px 14px;margin:14px 0}
.ok{background:#edfaef;border-left:4px solid #00a32a;padding:10px 14px;margin:14px 0}
.warn{background:#fcf9e8;border-left:4px solid #dba617;padding:10px 14px;margin:14px 0}
pre{background:#1d2327;color:#c3c4c7;padding:12px;border-radius:4px;max-height:340px;overflow:auto;font-size:12px}
code{background:#f0f0f1;padding:1px 5px;border-radius:3px}
</style></head><body><main><h1>WP Open Backup – Installer</h1>' . $body . '</main></body></html>';
}

function inst_log( $msg ) {
	echo h( $msg ) . "\n";
	@ob_flush();
	flush();
}

/* ---------------------------------------------------------------- Search & replace */

function inst_replace_value( $value, array $map ) {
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
		return inst_fix_serialized( $value, $map );
	}
	return strtr( $value, $map );
}

function inst_fix_serialized( $s, array $map ) {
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
				$new  = inst_replace_value( substr( $s, $start, $n ), $map );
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

function inst_search_replace( mysqli $db, $prefix, array $pairs ) {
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
	if ( ! $map ) {
		return 0;
	}
	$changed = 0;
	$res     = $db->query( "SHOW TABLES LIKE '" . $db->real_escape_string( addcslashes( $prefix, '_%' ) ) . "%'" );
	$tables  = array();
	while ( $res && ( $row = $res->fetch_row() ) ) {
		$tables[] = $row[0];
	}
	foreach ( $tables as $t ) {
		$qt = '`' . str_replace( '`', '``', $t ) . '`';
		$pk = array();
		$k  = $db->query( 'SHOW KEYS FROM ' . $qt . " WHERE Key_name = 'PRIMARY'" );
		while ( $k && ( $r = $k->fetch_assoc() ) ) {
			$pk[ (int) $r['Seq_in_index'] ] = $r['Column_name'];
		}
		ksort( $pk );
		$pk = array_values( $pk );
		if ( ! $pk ) {
			continue;
		}
		$order  = ' ORDER BY ' . implode( ',', array_map( function ( $c ) {
			return '`' . str_replace( '`', '``', $c ) . '`';
		}, $pk ) );
		$offset = 0;
		while ( true ) {
			$rs = $db->query( 'SELECT * FROM ' . $qt . $order . ' LIMIT ' . $offset . ',200' );
			if ( ! $rs || 0 === $rs->num_rows ) {
				break;
			}
			while ( $row = $rs->fetch_assoc() ) {
				$set = array();
				foreach ( $row as $col => $val ) {
					if ( in_array( $col, $pk, true ) || 'guid' === $col || null === $val ) {
						continue;
					}
					$new = inst_replace_value( $val, $map );
					if ( $new !== $val ) {
						$set[] = '`' . str_replace( '`', '``', $col ) . "`='" . $db->real_escape_string( $new ) . "'";
					}
				}
				if ( $set ) {
					$where = array();
					foreach ( $pk as $c ) {
						$where[] = '`' . str_replace( '`', '``', $c ) . "`='" . $db->real_escape_string( $row[ $c ] ) . "'";
					}
					$db->query( 'UPDATE ' . $qt . ' SET ' . implode( ',', $set ) . ' WHERE ' . implode( ' AND ', $where ) );
					++$changed;
				}
			}
			$offset += 200;
			$rs->free();
		}
	}
	return $changed;
}

/* ---------------------------------------------------------------- Installation */

function inst_safe_name( $name ) {
	return '' !== $name && false === strpos( $name, "\0" ) && '/' !== $name[0] && false === strpos( $name, '\\' )
		&& ! preg_match( '#(^|/)\.\.(/|$)#', $name ) && ! preg_match( '#^[A-Za-z]:#', $name );
}

function inst_patch_config( $path, array $vals, $prefix ) {
	$cfg = file_exists( $path ) ? file_get_contents( $path ) : '';
	if ( '' === $cfg ) {
		$cfg = "<?php\n";
		foreach ( array( 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST', 'DB_CHARSET', 'DB_COLLATE' ) as $c ) {
			$cfg .= "define( '$c', '' );\n";
		}
		$cfg .= "\$table_prefix = '" . addslashes( $prefix ) . "';\ndefine( 'WP_DEBUG', false );\nif ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }\nrequire_once ABSPATH . 'wp-settings.php';\n";
	}
	$missed = array();
	foreach ( $vals as $name => $value ) {
		// Replace the whole statement so computed values (getenv() etc.) are overwritten too.
		$cfg = preg_replace_callback(
			'/define\(\s*[\'"]' . preg_quote( $name, '/' ) . '[\'"]\s*,.*?\)\s*;/s',
			function ( $m ) use ( $name, $value ) {
				return 'define( ' . var_export( $name, true ) . ', ' . var_export( $value, true ) . ' );';
			},
			$cfg,
			1,
			$count
		);
		if ( ! $count ) {
			$missed[] = $name;
		}
	}
	if ( $missed ) {
		return false;
	}
	// Absolute-URL overrides would fight the new address.
	$cfg = preg_replace( '/^\s*define\(\s*[\'"](WP_HOME|WP_SITEURL)[\'"].*?\);\s*$/mi', '', $cfg );
	return false !== file_put_contents( $path, $cfg );
}

function inst_run( array $in, array $archives ) {
	$name = isset( $in['archive'] ) ? basename( $in['archive'] ) : '';
	if ( ! isset( $archives[ $name ] ) ) {
		return 'Select a valid archive.';
	}
	$m = $archives[ $name ]['manifest'];
	if ( empty( $m['key_hash'] ) || ! hash_equals( $m['key_hash'], hash( 'sha256', trim( (string) $in['key'] ) ) ) ) {
		return 'The installer key does not match this backup.';
	}
	if ( empty( $m['has_database'] ) ) {
		return 'This archive contains no database, so it cannot be used with the installer.';
	}
	$new_url = rtrim( trim( (string) $in['url'] ), '/' );
	if ( ! preg_match( '#^https?://[^\s]+$#i', $new_url ) ) {
		return 'Enter the new site URL, including http:// or https://.';
	}

	$db = @new mysqli( $in['db_host'], $in['db_user'], $in['db_pass'], $in['db_name'] );
	if ( $db->connect_errno ) {
		return 'Database connection failed: ' . $db->connect_error;
	}
	$db->set_charset( 'utf8mb4' );
	$prefix = $m['table_prefix'];

	header( 'Content-Type: text/html; charset=utf-8' );
	echo '<!doctype html><html><head><meta charset="utf-8"><title>Installing…</title></head><body style="font-family:sans-serif;max-width:720px;margin:30px auto"><h2>Installing…</h2><pre style="background:#1d2327;color:#c3c4c7;padding:12px;font-size:12px;white-space:pre-wrap">';
	@ob_flush();
	flush();

	$za = new ZipArchive();
	$za->open( WPOB_INST_DIR . '/' . $name );
	$total = $za->numFiles;
	$self  = basename( __FILE__ );
	inst_log( "Extracting $total entries…" );
	$written = 0;
	for ( $i = 0; $i < $total; $i++ ) {
		$st = $za->statIndex( $i );
		$n  = $st['name'];
		if ( ! inst_safe_name( $n ) ) {
			inst_log( 'Skipped unsafe path.' );
			continue;
		}
		if ( 'wpob-manifest.json' === $n || 'wpob-database.sql' === $n || $n === $self || 0 === strpos( $n, 'wp-content/wpob-backups-' ) ) {
			continue;
		}
		$target = WPOB_INST_DIR . '/' . rtrim( $n, '/' );
		if ( '/' === substr( $n, -1 ) ) {
			@mkdir( $target, 0755, true );
			continue;
		}
		@mkdir( dirname( $target ), 0755, true );
		$src = $za->getStream( $n );
		$dst = $src ? @fopen( $target, 'wb' ) : false;
		if ( ! $src || ! $dst ) {
			inst_log( "WARNING: cannot write $n" );
			continue;
		}
		stream_copy_to_stream( $src, $dst );
		fclose( $src );
		fclose( $dst );
		@touch( $target, (int) $st['mtime'] );
		if ( 0 === ( ++$written % 2000 ) ) {
			inst_log( "  $written files…" );
		}
	}
	inst_log( "Extracted $written files." );

	// Database.
	$sql_file = WPOB_INST_DIR . '/.wpob-installer.sql';
	$src      = $za->getStream( 'wpob-database.sql' );
	if ( ! $src ) {
		return 'The archive has no database dump.';
	}
	$dst = fopen( $sql_file, 'wb' );
	stream_copy_to_stream( $src, $dst );
	fclose( $src );
	fclose( $dst );
	$za->close();

	inst_log( 'Importing database…' );
	$collations = array(
		'utf8mb4_0900_ai_ci'     => 'utf8mb4_unicode_520_ci',
		'utf8mb4_unicode_520_ci' => 'utf8mb4_unicode_ci',
		'utf8mb4_unicode_ci'     => 'utf8mb4_general_ci',
	);
	$fh    = fopen( $sql_file, 'rb' );
	$count = 0;
	while ( ( $line = fgets( $fh ) ) !== false ) {
		$line = rtrim( $line, "\r\n" );
		if ( '' === $line || 0 === strpos( $line, '--' ) ) {
			continue;
		}
		if ( ';' === substr( $line, -1 ) ) {
			$line = substr( $line, 0, -1 );
		}
		if ( 0 === strncmp( $line, 'INSERT INTO ', 12 ) ) {
			$line = 'REPLACE INTO ' . substr( $line, 12 );
		}
		if ( ! $db->query( $line ) ) {
			$err = $db->error;
			$ok  = false;
			if ( false !== stripos( $err, 'collation' ) || false !== stripos( $err, 'character set' ) ) {
				$fixed = strtr( $line, $collations );
				$ok    = $fixed !== $line && $db->query( $fixed );
			}
			if ( ! $ok ) {
				fclose( $fh );
				@unlink( $sql_file );
				echo '</pre>';
				return 'SQL error: ' . $err . ' (near: ' . substr( $line, 0, 120 ) . ')';
			}
		}
		if ( 0 === ( ++$count % 5000 ) ) {
			inst_log( "  $count statements…" );
		}
	}
	fclose( $fh );
	@unlink( $sql_file );
	inst_log( "Imported $count statements." );

	// wp-config.php.
	$charset = isset( $m['charset'] ) && $m['charset'] ? $m['charset'] : 'utf8mb4';
	$ok      = inst_patch_config(
		WPOB_INST_DIR . '/wp-config.php',
		array( 'DB_NAME' => $in['db_name'], 'DB_USER' => $in['db_user'], 'DB_PASSWORD' => $in['db_pass'], 'DB_HOST' => $in['db_host'] ),
		$prefix
	);
	inst_log( $ok ? 'wp-config.php updated.' : 'WARNING: could not write wp-config.php; edit the database settings by hand.' );

	// URLs and paths.
	inst_log( 'Updating URLs…' );
	$pairs = array();
	foreach ( array( 'site_url', 'home_url' ) as $k ) {
		if ( ! empty( $m[ $k ] ) ) {
			$pairs[ rtrim( $m[ $k ], '/' ) ] = $new_url;
		}
	}
	if ( ! empty( $m['abspath'] ) && strlen( $m['abspath'] ) > 4 ) {
		$pairs[ $m['abspath'] ] = WPOB_INST_DIR;
	}
	$changed = inst_search_replace( $db, $prefix, $pairs );
	inst_log( "Updated $changed rows." );

	$db->query( "DELETE FROM `{$prefix}options` WHERE option_name = 'rewrite_rules'" );
	$db->query( "DELETE FROM `{$prefix}options` WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%'" );
	$db->close();

	@file_put_contents( WPOB_INST_DONE, gmdate( 'c' ) );
	inst_log( 'Done.' );
	echo '</pre>';
	return array( 'url' => $new_url );
}

/* ---------------------------------------------------------------- Request handling */

$here_url = ( ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'] ) ? 'https' : 'http' ) . '://' . ( isset( $_SERVER['HTTP_HOST'] ) ? $_SERVER['HTTP_HOST'] : 'localhost' ) . rtrim( str_replace( '\\', '/', dirname( isset( $_SERVER['SCRIPT_NAME'] ) ? $_SERVER['SCRIPT_NAME'] : '/' ) ), '/' );

// Clean-up action.
if ( 'POST' === $_SERVER['REQUEST_METHOD'] && isset( $_POST['cleanup'] ) && file_exists( WPOB_INST_DONE ) ) {
	foreach ( (array) glob( WPOB_INST_DIR . '/*.zip' ) as $f ) {
		$za = new ZipArchive();
		if ( true === $za->open( $f ) && false !== $za->locateName( 'wpob-manifest.json' ) ) {
			$za->close();
			@unlink( $f );
		}
	}
	@unlink( WPOB_INST_DONE );
	@unlink( __FILE__ );
	inst_page( 'Cleaned up', '<div class="ok">The installer and the archive have been deleted.</div><a class="btn" href="' . h( $here_url ) . '/wp-admin/">Go to your site</a>' );
	exit;
}

if ( file_exists( WPOB_INST_DONE ) ) {
	inst_page(
		'Finished',
		'<div class="ok">Installation finished.</div><div class="warn"><strong>Delete the installer now.</strong> Leaving it on the server is a security risk.</div>
		<form method="post"><button name="cleanup" value="1" class="btn red">Delete installer and archive</button> <a class="btn" href="' . h( $here_url ) . '/wp-admin/">Open site (keep installer)</a></form>'
	);
	exit;
}

if ( ! class_exists( 'ZipArchive' ) || ! class_exists( 'mysqli' ) ) {
	inst_page( 'Requirements', '<div class="err">This installer needs the PHP <code>ZipArchive</code> and <code>mysqli</code> extensions.</div>' );
	exit;
}

$archives = inst_archives();
$error    = '';

if ( 'POST' === $_SERVER['REQUEST_METHOD'] && isset( $_POST['install'] ) ) {
	$in = array();
	foreach ( array( 'archive', 'key', 'db_host', 'db_name', 'db_user', 'db_pass', 'url' ) as $k ) {
		$in[ $k ] = isset( $_POST[ $k ] ) ? (string) $_POST[ $k ] : '';
	}
	$result = inst_run( $in, $archives );
	if ( is_array( $result ) ) {
		echo '<p><strong>Installation complete.</strong></p><p><a href="' . h( $result['url'] ) . '/wp-login.php">Log in to your site</a> · <a href="' . h( $_SERVER['SCRIPT_NAME'] ) . '">Clean up</a></p></body></html>';
		exit;
	}
	$error = $result;
	if ( headers_sent() ) {
		echo '<p style="color:#b32d2e"><strong>' . h( $error ) . '</strong></p><p><a href="">Back</a></p></body></html>';
		exit;
	}
}

if ( ! $archives ) {
	inst_page( 'No archive found', '<div class="err">No WP Open Backup archive (.zip) was found next to <code>installer.php</code>. Upload one into <code>' . h( WPOB_INST_DIR ) . '</code> and reload.</div>' );
	exit;
}

$first   = reset( $archives );
$def     = $first['config'];
$options = '';
foreach ( $archives as $n => $a ) {
	$sel      = isset( $_POST['archive'] ) && $_POST['archive'] === $n ? ' selected' : '';
	$options .= '<option value="' . h( $n ) . '"' . $sel . '>' . h( $n ) . ' (' . h( round( $a['size'] / 1048576, 1 ) ) . ' MB, ' . h( $a['manifest']['created'] ) . ')</option>';
}
$v = function ( $k, $d = '' ) {
	return h( isset( $_POST[ $k ] ) ? $_POST[ $k ] : $d );
};

$body  = $error ? '<div class="err">' . h( $error ) . '</div>' : '';
$body .= '<p>Restores a full-site backup into this directory (<code>' . h( WPOB_INST_DIR ) . '</code>). Existing files with the same names are overwritten and the database tables in the backup replace tables with the same names.</p>
<form method="post" autocomplete="off">
<label>Archive</label><select name="archive">' . $options . '</select>
<label>Installer key <small>shown beside the backup in WordPress → Open Backup</small></label><input type="text" name="key" value="' . $v( 'key' ) . '" required>
<label>New site URL</label><input type="text" name="url" value="' . $v( 'url', $here_url ) . '" required>
<label>Database host</label><input type="text" name="db_host" value="' . $v( 'db_host', inst_config_value( $def, 'DB_HOST' ) ?: 'localhost' ) . '" required>
<label>Database name</label><input type="text" name="db_name" value="' . $v( 'db_name', inst_config_value( $def, 'DB_NAME' ) ) . '" required>
<label>Database user</label><input type="text" name="db_user" value="' . $v( 'db_user', inst_config_value( $def, 'DB_USER' ) ) . '" required>
<label>Database password</label><input type="password" name="db_pass" value="">
<div class="warn" style="margin-top:20px">The database must already exist. Large sites can take several minutes; keep this tab open until it reports completion.</div>
<button name="install" value="1">Install</button>
</form>';
inst_page( 'Installer', $body );
