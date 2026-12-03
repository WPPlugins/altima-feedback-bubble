<?php
/**
 * Private storage for screenshots and recordings.
 *
 * Files live outside the media library in uploads/altima-feedback-bubble-private/ with
 * random names, a deny-all .htaccess and an index.php. They are only served
 * through this class: to users with the Altima Feedback Bubble capability, or through a
 * short-lived signed link (used for the AI hand-off).
 *
 * @package AltimaFeedbackBubble
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Media storage.
 */
class Feedback_Bubble_Media {

	const DIR = 'altima-feedback-bubble-private';

	/**
	 * Allowed mime types per kind.
	 *
	 * @return array
	 */
	public static function allowed() {
		return array(
			'screenshot' => array(
				'png'  => 'image/png',
				'jpg'  => 'image/jpeg',
				'webp' => 'image/webp',
			),
			'video'      => array(
				'webm' => 'video/webm',
				'mp4'  => 'video/mp4',
			),
		);
	}

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_serve' ), 1 );
	}

	/**
	 * Absolute base directory.
	 *
	 * @return string
	 */
	public static function base_dir() {
		$up = wp_upload_dir( null, false );
		return trailingslashit( $up['basedir'] ) . self::DIR;
	}

	/**
	 * Create the folder and its protection files.
	 *
	 * @param string $sub Optional sub folder (e.g. "2026/12") that also gets index files.
	 */
	public static function prepare_storage( $sub = '' ) {
		$dir = self::base_dir();
		if ( ! wp_mkdir_p( $dir ) ) {
			return;
		}
		// 1.1.1 (security): nginx ignores .htaccess, so every folder (also the year and month folders) gets an
		// empty index file; a server with directory listing on then shows nothing.
		if ( '' !== $sub ) {
			$parts = array_filter( explode( '/', $sub ) );
			$path  = $dir;
			foreach ( $parts as $part ) {
				$path .= '/' . $part;
				if ( wp_mkdir_p( $path ) ) {
					foreach ( array( 'index.php' => "<?php\n// Silence is golden.\n", 'index.html' => '' ) as $name => $content ) {
						if ( ! file_exists( $path . '/' . $name ) ) {
							// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
							file_put_contents( $path . '/' . $name, $content );
						}
					}
				}
			}
		}
		$files = array(
			'.htaccess'  => "# Altima Feedback Bubble private files\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
			'index.html' => '',
		);
		foreach ( $files as $name => $content ) {
			$path = trailingslashit( $dir ) . $name;
			if ( ! file_exists( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				file_put_contents( $path, $content );
			}
		}
	}

	/**
	 * Store an uploaded file.
	 *
	 * @param array  $file $_FILES-style array.
	 * @param string $kind screenshot|video.
	 * @return string|WP_Error Relative path on success.
	 */
	public static function store_upload( $file, $kind ) {
		$allowed = self::allowed();
		if ( ! isset( $allowed[ $kind ] ) ) {
			return new WP_Error( 'feedback_bubble_kind', __( 'Unknown attachment type.', 'altima-feedback-bubble' ) );
		}
		if ( empty( $file['tmp_name'] ) || ! empty( $file['error'] ) ) {
			return new WP_Error( 'feedback_bubble_upload', __( 'The attachment did not upload. It may be larger than the server allows.', 'altima-feedback-bubble' ) );
		}
		$max = (int) Feedback_Bubble_Settings::get( 'max_upload_mb' ) * MB_IN_BYTES;
		if ( (int) $file['size'] > $max ) {
			/* translators: %d: size in MB. */
			return new WP_Error( 'feedback_bubble_size', sprintf( __( 'The attachment is larger than %d MB.', 'altima-feedback-bubble' ), (int) Feedback_Bubble_Settings::get( 'max_upload_mb' ) ) );
		}

		$mime = self::detect_mime( $file['tmp_name'] );
		$ext  = array_search( $mime, $allowed[ $kind ], true );
		if ( false === $ext ) {
			return new WP_Error( 'feedback_bubble_mime', __( 'That file type is not allowed.', 'altima-feedback-bubble' ) );
		}

		$sub = gmdate( 'Y/m' );
		self::prepare_storage( $sub );
		$dir = trailingslashit( self::base_dir() ) . $sub;
		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'feedback_bubble_dir', __( 'Could not create the storage folder.', 'altima-feedback-bubble' ) );
		}
		$name         = $kind . '-' . wp_generate_password( 24, false ) . '.' . $ext;
		$file['name'] = $name;

		// Save with WordPress's own upload handler, pointed at the private folder.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$to_private = static function ( $dirs ) use ( $dir, $sub ) {
			$dirs['path']   = $dir;
			$dirs['subdir'] = '/' . $sub;
			$dirs['url']    = ''; // Never publicly linked; served by maybe_serve().
			$dirs['error']  = false;
			return $dirs;
		};
		$overrides = array(
			'test_form'                => false,
			'test_type'                => false, // The real content type was verified above from the file bytes.
			'unique_filename_callback' => static function () use ( $name ) {
				return $name;
			},
		);
		add_filter( 'upload_dir', $to_private, 999 );
		$result = is_uploaded_file( $file['tmp_name'] )
			? wp_handle_upload( $file, $overrides )
			: wp_handle_sideload( $file, $overrides ); // Programmatic uploads (tests, WP-CLI).
		remove_filter( 'upload_dir', $to_private, 999 );

		if ( ! is_array( $result ) || ! empty( $result['error'] ) || empty( $result['file'] ) ) {
			return new WP_Error( 'feedback_bubble_move', ! empty( $result['error'] ) ? $result['error'] : __( 'Could not save the attachment.', 'altima-feedback-bubble' ) );
		}
		return $sub . '/' . $name;
	}

	/**
	 * Sniff the real mime type of a file.
	 *
	 * @param string $path File path.
	 * @return string
	 */
	public static function detect_mime( $path ) {
		$mime = '';
		if ( function_exists( 'finfo_open' ) ) {
			$fi = finfo_open( FILEINFO_MIME_TYPE );
			if ( $fi ) {
				$mime = (string) finfo_file( $fi, $path );
				finfo_close( $fi );
			}
		}
		if ( '' === $mime || 'application/octet-stream' === $mime ) {
			// Fallback: magic bytes.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$fh = fopen( $path, 'rb' );
			if ( $fh ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				$head = (string) fread( $fh, 16 );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fh );
				if ( 0 === strpos( $head, "\x89PNG" ) ) {
					$mime = 'image/png';
				} elseif ( 0 === strpos( $head, "\xFF\xD8\xFF" ) ) {
					$mime = 'image/jpeg';
				} elseif ( 0 === strpos( $head, 'RIFF' ) && 'WEBP' === substr( $head, 8, 4 ) ) {
					$mime = 'image/webp';
				} elseif ( 0 === strpos( $head, "\x1A\x45\xDF\xA3" ) ) {
					$mime = 'video/webm';
				} elseif ( 'ftyp' === substr( $head, 4, 4 ) ) {
					$mime = 'video/mp4';
				}
			}
		}
		// Some finfo builds call MediaRecorder output "video/x-matroska" or audio-less webm "audio/webm".
		if ( in_array( $mime, array( 'video/x-matroska', 'audio/webm' ), true ) ) {
			$mime = 'video/webm';
		}
		return $mime;
	}

	/**
	 * Absolute path of a stored file, guarded against traversal.
	 *
	 * @param string $rel Relative path.
	 * @return string Empty when invalid or missing.
	 */
	public static function path( $rel ) {
		$rel = (string) $rel;
		if ( '' === $rel || ! preg_match( '#^\d{4}/\d{2}/(screenshot|video)-[A-Za-z0-9]{24}\.[a-z0-9]{3,4}$#', $rel ) ) {
			return '';
		}
		$path = trailingslashit( self::base_dir() ) . $rel;
		return file_exists( $path ) ? $path : '';
	}

	/**
	 * Delete a stored file.
	 *
	 * @param string $rel Relative path.
	 */
	public static function delete_file( $rel ) {
		$path = self::path( $rel );
		if ( $path ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * URL for an administrator (capability checked when served).
	 *
	 * @param int    $report_id Report ID.
	 * @param string $kind      screenshot|video.
	 * @return string
	 */
	public static function admin_url( $report_id, $kind ) {
		return add_query_arg(
			array(
				'feedback_bubble_file' => (int) $report_id,
				'kind'            => $kind,
			),
			home_url( '/' )
		);
	}

	/**
	 * Time-limited signed URL (no login needed) — for AI agents and webhooks.
	 *
	 * @param int    $report_id Report ID.
	 * @param string $kind      screenshot|video.
	 * @param int    $ttl       Seconds.
	 * @return string
	 */
	public static function signed_url( $report_id, $kind, $ttl = DAY_IN_SECONDS ) {
		$exp = time() + (int) $ttl;
		return add_query_arg(
			array(
				'feedback_bubble_file' => (int) $report_id,
				'kind'            => $kind,
				'exp'             => $exp,
				'sig'             => self::sign( $report_id, $kind, $exp ),
			),
			home_url( '/' )
		);
	}

	/**
	 * Signature.
	 *
	 * @param int    $report_id Report ID.
	 * @param string $kind      Kind.
	 * @param int    $exp       Expiry.
	 * @return string
	 */
	private static function sign( $report_id, $kind, $exp ) {
		return hash_hmac( 'sha256', (int) $report_id . '|' . $kind . '|' . (int) $exp, wp_salt( 'auth' ) . 'altima-feedback-bubble' );
	}

	/**
	 * Serve a file when requested.
	 */
	public static function maybe_serve() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only file download, authorised by capability or HMAC signature.
		if ( ! isset( $_GET['feedback_bubble_file'] ) ) {
			return;
		}
		$id   = absint( $_GET['feedback_bubble_file'] );
		$kind = isset( $_GET['kind'] ) ? sanitize_key( $_GET['kind'] ) : '';
		$exp  = isset( $_GET['exp'] ) ? absint( $_GET['exp'] ) : 0;
		$sig  = isset( $_GET['sig'] ) ? sanitize_text_field( wp_unslash( $_GET['sig'] ) ) : '';
		// phpcs:enable

		if ( ! in_array( $kind, array( 'screenshot', 'video' ), true ) ) {
			status_header( 404 );
			exit;
		}

		$authorised = current_user_can( FEEDBACK_BUBBLE_CAP );
		if ( ! $authorised && $sig && $exp >= time() ) {
			$authorised = hash_equals( self::sign( $id, $kind, $exp ), $sig );
		}
		if ( ! $authorised ) {
			status_header( 403 );
			nocache_headers();
			exit;
		}

		$report = Feedback_Bubble_DB::get_report( $id );
		$path   = $report ? self::path( $report->{$kind} ) : '';
		if ( ! $path ) {
			status_header( 404 );
			exit;
		}
		self::stream( $path );
	}

	/**
	 * Stream a file with HTTP range support (needed for video seeking).
	 *
	 * @param string $path File path.
	 */
	private static function stream( $path ) {
		$size  = filesize( $path );
		$mime  = self::detect_mime( $path );
		$start = 0;
		$end   = $size - 1;

		while ( ob_get_level() ) {
			ob_end_clean();
		}
		header( 'Content-Type: ' . $mime );
		header( 'Accept-Ranges: bytes' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: private, max-age=3600' );
		header( 'Content-Disposition: inline; filename="' . basename( $path ) . '"' );

		if ( isset( $_SERVER['HTTP_RANGE'] ) && preg_match( '/bytes=(\d*)-(\d*)/', sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ), $m ) ) {
			if ( '' !== $m[1] ) {
				$start = (int) $m[1];
				$end   = '' !== $m[2] ? min( (int) $m[2], $size - 1 ) : $size - 1;
			} elseif ( '' !== $m[2] ) {
				$start = max( 0, $size - (int) $m[2] );
			}
			if ( $start > $end || $start >= $size ) {
				status_header( 416 );
				header( 'Content-Range: bytes */' . $size );
				exit;
			}
			status_header( 206 );
			header( 'Content-Range: bytes ' . $start . '-' . $end . '/' . $size );
		} else {
			status_header( 200 );
		}
		header( 'Content-Length: ' . ( $end - $start + 1 ) );

		// phpcs:disable WordPress.WP.AlternativeFunctions
		$fh = fopen( $path, 'rb' );
		fseek( $fh, $start );
		$left = $end - $start + 1;
		while ( $left > 0 && ! feof( $fh ) ) {
			$chunk = fread( $fh, (int) min( 8192, $left ) );
			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary file.
			$left -= strlen( $chunk );
			flush();
		}
		fclose( $fh );
		// phpcs:enable
		exit;
	}

	/**
	 * Remove the whole storage folder (uninstall).
	 */
	public static function delete_all() {
		$dir = self::base_dir();
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $it as $f ) {
			if ( $f->isDir() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				rmdir( $f->getPathname() );
			} else {
				wp_delete_file( $f->getPathname() );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		rmdir( $dir );
	}
}
