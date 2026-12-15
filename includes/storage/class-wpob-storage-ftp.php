<?php
defined( 'ABSPATH' ) || exit;

/**
 * FTP / FTPS (explicit TLS). Large files are sent in appended chunks so the
 * upload can span many requests.
 */
class WPOB_Storage_FTP extends WPOB_Storage {

	const CHUNK_SIZE = 16777216; // 16 MiB.

	private $conn = null;

	public function id() {
		return 'ftp';
	}

	public function label() {
		return 'FTP / FTPS';
	}

	public function description() {
		return __( 'Plain FTP or FTP over explicit TLS (FTPS).', 'wp-open-backup' );
	}

	public function fields() {
		return array(
			array( 'key' => 'host', 'label' => __( 'Host', 'wp-open-backup' ), 'type' => 'text', 'required' => true ),
			array( 'key' => 'port', 'label' => __( 'Port', 'wp-open-backup' ), 'type' => 'number', 'default' => 21 ),
			array( 'key' => 'username', 'label' => __( 'Username', 'wp-open-backup' ), 'type' => 'text', 'required' => true ),
			array( 'key' => 'password', 'label' => __( 'Password', 'wp-open-backup' ), 'type' => 'password', 'required' => true ),
			array( 'key' => 'folder', 'label' => __( 'Remote folder', 'wp-open-backup' ), 'type' => 'text', 'default' => 'wp-open-backup', 'help' => __( 'Start with / for an absolute path; otherwise relative to the login directory. Created automatically.', 'wp-open-backup' ) ),
			array( 'key' => 'ssl', 'label' => __( 'Use FTPS (explicit TLS)', 'wp-open-backup' ), 'type' => 'checkbox', 'default' => 1, 'help' => __( 'Strongly recommended: plain FTP sends your password and backups unencrypted.', 'wp-open-backup' ) ),
			array( 'key' => 'passive', 'label' => __( 'Passive mode', 'wp-open-backup' ), 'type' => 'checkbox', 'default' => 1 ),
		);
	}

	public function help() {
		return '<p>' . esc_html__( 'Requires the PHP FTP extension. The server must support the APPE (append) command for files larger than one chunk, which almost all do.', 'wp-open-backup' ) . '</p>';
	}

	public function is_configured() {
		return function_exists( 'ftp_connect' ) && parent::is_configured();
	}

	public function folder() {
		return trim( str_replace( '\\', '/', (string) $this->get( 'folder', 'wp-open-backup' ) ) );
	}

	/** Connect, log in and (optionally creating it) enter the target folder. */
	private function connect( $create = false ) {
		if ( $this->conn ) {
			return $this->conn;
		}
		if ( ! function_exists( 'ftp_connect' ) ) {
			return new WP_Error( 'wpob_ftp', __( 'The PHP FTP extension is not installed.', 'wp-open-backup' ) );
		}
		$host = $this->get( 'host' );
		$port = (int) $this->get( 'port', 21 );
		$conn = $this->get( 'ssl' ) ? @ftp_ssl_connect( $host, $port, 30 ) : @ftp_connect( $host, $port, 30 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $conn ) {
			/* translators: placeholders are values filled in at runtime (names, counts, sizes). */
			return new WP_Error( 'wpob_ftp', sprintf( __( 'Could not connect to %1$s:%2$d.', 'wp-open-backup' ), $host, $port ) );
		}
		if ( ! @ftp_login( $conn, $this->get( 'username' ), $this->get( 'password' ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			@ftp_close( $conn ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return new WP_Error( 'wpob_ftp', __( 'FTP login failed.', 'wp-open-backup' ) );
		}
		@ftp_pasv( $conn, (bool) $this->get( 'passive', 1 ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

		$folder = $this->folder();
		if ( '' !== $folder ) {
			if ( 0 === strpos( $folder, '/' ) ) {
				@ftp_chdir( $conn, '/' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
			foreach ( explode( '/', trim( $folder, '/' ) ) as $seg ) {
				if ( '' === $seg ) {
					continue;
				}
				if ( ! @ftp_chdir( $conn, $seg ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
					if ( ! $create || ! @ftp_mkdir( $conn, $seg ) || ! @ftp_chdir( $conn, $seg ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
						@ftp_close( $conn ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
						/* translators: placeholders are values filled in at runtime (names, counts, sizes). */
						return new WP_Error( 'wpob_ftp', sprintf( __( 'Remote folder "%s" is not accessible.', 'wp-open-backup' ), $folder ) );
					}
				}
			}
		}
		$this->conn = $conn;
		return $conn;
	}

	public function __destruct() {
		if ( $this->conn ) {
			@ftp_close( $this->conn ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
	}

	public function upload( $file, $name, array &$state, $deadline ) {
		$total = filesize( $file );
		$conn  = $this->connect( true );
		if ( is_wp_error( $conn ) ) {
			return $conn;
		}
		$offset = isset( $state['offset'] ) ? (int) $state['offset'] : 0;
		$state['total'] = $total;

		// Resume safety: the remote size must match what we believe was sent.
		if ( $offset > 0 ) {
			$remote = @ftp_size( $conn, $name ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( $remote !== $offset ) {
				$offset = 0;
			}
		}
		if ( 0 === $offset ) {
			@ftp_delete( $conn, $name ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}

		$len  = min( self::CHUNK_SIZE, $total - $offset );
		$data = $len > 0 ? self::read_chunk( $file, $offset, $len ) : '';
		if ( false === $data || strlen( $data ) !== $len ) {
			return new WP_Error( 'wpob_ftp', 'Could not read the local backup file.' );
		}
		$tmp = wp_tempnam( 'wpob-ftp' );
		file_put_contents( $tmp, $data );
		unset( $data );
		$ok = 0 === $offset ? @ftp_put( $conn, $name, $tmp, FTP_BINARY ) : @ftp_append( $conn, $name, $tmp, FTP_BINARY ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $ok ) {
			$state['offset'] = $offset;
			return new WP_Error( 'wpob_ftp', __( 'FTP transfer failed (the server may have dropped the connection or refused the command).', 'wp-open-backup' ) );
		}
		$state['offset'] = $offset + $len;
		$state['sent']   = $state['offset'];
		if ( $state['offset'] >= $total ) {
			$size = @ftp_size( $conn, $name ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( $size >= 0 && $size !== $total ) {
				$state = array();
				/* translators: placeholders are values filled in at runtime (names, counts, sizes). */
				return new WP_Error( 'wpob_ftp', sprintf( __( 'Size mismatch after upload (%1$d vs %2$d bytes).', 'wp-open-backup' ), $size, $total ) );
			}
			return true;
		}
		return false;
	}

	public function list_files() {
		$conn = $this->connect( false );
		if ( is_wp_error( $conn ) ) {
			// A missing folder just means no backups yet.
			return false !== strpos( $conn->get_error_message(), 'not accessible' ) ? array() : $conn;
		}
		$out   = array();
		$names = @ftp_nlist( $conn, '.' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		foreach ( (array) $names as $n ) {
			$n    = basename( $n );
			$size = @ftp_size( $conn, $n ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( $size < 0 ) {
				continue; // Directory or unreadable.
			}
			$out[] = array( 'name' => $n, 'size' => $size, 'time' => max( 0, (int) @ftp_mdtm( $conn, $n ) ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		return $out;
	}

	public function delete( $name ) {
		$conn = $this->connect( false );
		if ( is_wp_error( $conn ) ) {
			return $conn;
		}
		return @ftp_delete( $conn, basename( $name ) ) ? true : new WP_Error( 'wpob_ftp', 'Could not delete the remote file.' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	public function download( $name, $dest ) {
		$conn = $this->connect( false );
		if ( is_wp_error( $conn ) ) {
			return $conn;
		}
		if ( ! @ftp_get( $conn, $dest, basename( $name ), FTP_BINARY ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			@unlink( $dest ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return new WP_Error( 'wpob_ftp', 'FTP download failed.' );
		}
		return true;
	}
}
