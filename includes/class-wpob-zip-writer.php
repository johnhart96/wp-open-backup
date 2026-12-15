<?php
defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are logged or returned as JSON text; they are never printed as HTML.

/**
 * Append-only, resumable ZIP writer (ZIP64 aware).
 *
 * Unlike ZipArchive, files are streamed straight to the archive and never
 * rewritten, so building a multi-gigabyte archive in many short requests costs
 * O(total size). Central-directory records are kept in a side file so the
 * writer can be re-opened at a saved position in a later request.
 */
class WPOB_Zip_Writer {

	public $pos   = 0;   // Current end of archive data.
	public $count = 0;   // Entries written.
	public $entries_bytes = 0; // Size of the side file.

	private $fh;
	private $eh;

	/** File extensions that are already compressed; stored rather than deflated. */
	private static $stored = array( 'zip', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'mp3', 'mp4', 'm4a', 'm4v', 'mov', 'avi', 'mkv', 'webm', 'ogg', 'flac', 'woff', 'woff2', 'pdf', 'docx', 'xlsx', 'pptx' );

	public function __construct( $zip_path, $entries_path, $pos = 0, $entries_bytes = 0, $count = 0 ) {
		$this->fh = fopen( $zip_path, 'c+b' );
		$this->eh = fopen( $entries_path, 'c+b' );
		if ( ! $this->fh || ! $this->eh ) {
			throw new RuntimeException( 'Cannot open archive for writing: ' . $zip_path );
		}
		// Drop anything written after the last saved checkpoint.
		ftruncate( $this->fh, $pos );
		fseek( $this->fh, $pos );
		ftruncate( $this->eh, $entries_bytes );
		fseek( $this->eh, $entries_bytes );
		$this->pos           = $pos;
		$this->entries_bytes = $entries_bytes;
		$this->count         = $count;
	}

	public function __destruct() {
		$this->close();
	}

	public function close() {
		if ( $this->fh ) {
			fclose( $this->fh );
			$this->fh = null;
		}
		if ( $this->eh ) {
			fclose( $this->eh );
			$this->eh = null;
		}
	}

	public function add_file( $path, $name, $level = 6 ) {
		$in = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $in ) {
			return false;
		}
		$size  = (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$mtime = (int) @filemtime( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$ok    = $this->add_stream( $in, $size, $name, $mtime ? $mtime : time(), $level );
		fclose( $in );
		return $ok;
	}

	public function add_string( $name, $data, $level = 6 ) {
		$in = fopen( 'php://temp', 'w+b' );
		fwrite( $in, $data );
		rewind( $in );
		$ok = $this->add_stream( $in, strlen( $data ), $name, time(), $level );
		fclose( $in );
		return $ok;
	}

	private function add_stream( $in, $size, $name, $mtime, $level ) {
		$ext    = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		$method = ( $level > 0 && $size > 0 && function_exists( 'deflate_init' ) && ! in_array( $ext, self::$stored, true ) ) ? 8 : 0;
		$zip64  = $size >= 0x7FFFFFFF;
		list( $dos_time, $dos_date ) = self::dos_time( $mtime );

		$offset = $this->pos;
		$flags  = 0x0800; // UTF-8 names.
		$extra  = $zip64 ? pack( 'vv', 0x0001, 16 ) . str_repeat( "\0", 16 ) : '';
		$header = pack(
			'VvvvvvVVVvv',
			0x04034b50,
			$zip64 ? 45 : 20,
			$flags,
			$method,
			$dos_time,
			$dos_date,
			0,
			$zip64 ? 0xFFFFFFFF : 0,
			$zip64 ? 0xFFFFFFFF : 0,
			strlen( $name ),
			strlen( $extra )
		) . $name . $extra;
		fwrite( $this->fh, $header );

		$crc  = hash_init( 'crc32b' );
		$ctx  = 8 === $method ? deflate_init( ZLIB_ENCODING_RAW, array( 'level' => max( 1, min( 9, (int) $level ) ) ) ) : null;
		$left = $size;
		$usize = 0;
		$csize = 0;
		while ( $left > 0 ) {
			$chunk = fread( $in, (int) min( 1048576, $left ) );
			if ( false === $chunk || '' === $chunk ) {
				break; // File shrank while reading.
			}
			$n      = strlen( $chunk );
			$left  -= $n;
			$usize += $n;
			hash_update( $crc, $chunk );
			$out = $ctx ? deflate_add( $ctx, $chunk, ZLIB_NO_FLUSH ) : $chunk;
			if ( '' !== $out ) {
				fwrite( $this->fh, $out );
				$csize += strlen( $out );
			}
		}
		if ( $ctx ) {
			$out = deflate_add( $ctx, '', ZLIB_FINISH );
			if ( '' !== $out ) {
				fwrite( $this->fh, $out );
				$csize += strlen( $out );
			}
		}
		$crc_val = (int) hexdec( hash_final( $crc ) );

		// Patch the real CRC and sizes into the local header.
		$end = $offset + strlen( $header ) + $csize;
		fseek( $this->fh, $offset + 14 );
		fwrite( $this->fh, pack( 'V', $crc_val ) );
		if ( $zip64 ) {
			fseek( $this->fh, $offset + 30 + strlen( $name ) + 4 );
			fwrite( $this->fh, self::p64( $usize ) . self::p64( $csize ) );
		} else {
			fwrite( $this->fh, pack( 'VV', $csize, $usize ) );
		}
		fseek( $this->fh, $end );
		fflush( $this->fh );

		$line = wp_json_encode( array( $name, $crc_val, $csize, $usize, $offset, $method, $dos_time, $dos_date, $zip64 ? 1 : 0 ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
		fwrite( $this->eh, $line );
		fflush( $this->eh );

		$this->pos            = $end;
		$this->entries_bytes += strlen( $line );
		++$this->count;
		return true;
	}

	/** Write central directory + end records. The archive is complete afterwards. */
	public function finish() {
		fseek( $this->fh, $this->pos );
		$cd_start = $this->pos;
		$cd_size  = 0;
		rewind( $this->eh );
		$n = 0;
		while ( ( $line = fgets( $this->eh ) ) !== false ) {
			$e = json_decode( $line, true );
			if ( ! is_array( $e ) ) {
				continue;
			}
			list( $name, $crc, $csize, $usize, $offset, $method, $dt, $dd, $z64 ) = $e;
			$extra = '';
			$f_u   = $usize;
			$f_c   = $csize;
			$f_o   = $offset;
			if ( $usize >= 0xFFFFFFFF ) {
				$extra .= self::p64( $usize );
				$f_u    = 0xFFFFFFFF;
			}
			if ( $csize >= 0xFFFFFFFF ) {
				$extra .= self::p64( $csize );
				$f_c    = 0xFFFFFFFF;
			}
			if ( $offset >= 0xFFFFFFFF ) {
				$extra .= self::p64( $offset );
				$f_o    = 0xFFFFFFFF;
			}
			if ( '' !== $extra ) {
				$extra = pack( 'vv', 0x0001, strlen( $extra ) ) . $extra;
			}
			$need  = ( '' !== $extra ) ? 45 : 20;
			$rec   = pack(
				'VvvvvvvVVVvvvvvVV',
				0x02014b50,
				( 3 << 8 ) | $need,
				$need,
				0x0800,
				$method,
				$dt,
				$dd,
				$crc,
				$f_c,
				$f_u,
				strlen( $name ),
				strlen( $extra ),
				0,
				0,
				0,
				( 0100644 << 16 ) & 0xFFFFFFFF,
				$f_o
			) . $name . $extra;
			fwrite( $this->fh, $rec );
			$cd_size += strlen( $rec );
			++$n;
		}
		$eocd_pos = $cd_start + $cd_size;
		if ( $n >= 0xFFFF || $cd_size >= 0xFFFFFFFF || $cd_start >= 0xFFFFFFFF ) {
			$z64_pos = $eocd_pos;
			fwrite(
				$this->fh,
				pack( 'V', 0x06064b50 ) . self::p64( 44 ) . pack( 'vvVV', 45, 45, 0, 0 )
				. self::p64( $n ) . self::p64( $n ) . self::p64( $cd_size ) . self::p64( $cd_start )
				. pack( 'V', 0x07064b50 ) . pack( 'V', 0 ) . self::p64( $z64_pos ) . pack( 'V', 1 )
			);
			fwrite( $this->fh, pack( 'VvvvvVVv', 0x06054b50, 0, 0, 0xFFFF, 0xFFFF, 0xFFFFFFFF, 0xFFFFFFFF, 0 ) );
		} else {
			fwrite( $this->fh, pack( 'VvvvvVVv', 0x06054b50, 0, 0, $n, $n, $cd_size, $cd_start, 0 ) );
		}
		fflush( $this->fh );
		$this->pos = (int) ftell( $this->fh );
		return $n;
	}

	private static function p64( $n ) {
		return pack( 'VV', $n & 0xFFFFFFFF, ( $n >> 32 ) & 0xFFFFFFFF );
	}

	private static function dos_time( $ts ) {
		$d = getdate( $ts );
		if ( $d['year'] < 1980 ) {
			return array( 0, 0x21 );
		}
		return array(
			( $d['hours'] << 11 ) | ( $d['minutes'] << 5 ) | (int) ( $d['seconds'] / 2 ),
			( ( $d['year'] - 1980 ) << 9 ) | ( $d['mon'] << 5 ) | $d['mday'],
		);
	}
}
