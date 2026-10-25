<?php
/**
 * Self-hosted thumbnails for the block editor preview.
 *
 * The front end loads thumbnails straight from the Bunny CDN, which works
 * well. The block editor's live preview is a different place: it renders
 * inside the editor's own frame, and thumbnails there have failed in ways
 * that never showed up as a request we could inspect. The likely causes
 * all have to do with the image travelling over a public URL:
 *
 *   - Pull Zone security (allowed referrers / hotlink protection, Token
 *     Authentication) treating requests from the editor's frame
 *     differently from a normal page view;
 *   - an offload/CDN plugin rewriting /wp-content/uploads/ URLs to a
 *     bucket where a locally saved copy doesn't exist;
 *   - the editor frame itself.
 *
 * So the editor never uses a public image URL at all:
 *
 *   1. The preview's <img>/poster points at an admin-only address on this
 *      site: admin-ajax.php?action=nahnu_video_editor_thumb&guid=...
 *   2. That request (same site, signed-in editors only) makes WordPress
 *      download the thumbnail from Bunny once, server-side, sending this
 *      site as the referrer exactly like a normal page view would, and
 *      signed with the Token Authentication key when one is set.
 *   3. The copy is stored in wp-content/uploads/nahnu-video-thumbs/ (made
 *      smaller first, it's only a preview) and WordPress itself sends the
 *      image bytes back. No CDN, offload plugin or Pull Zone rule sits
 *      between the editor and the image.
 *   4. If Bunny refuses the download, the editor gets a small image that
 *      says what Bunny answered (for example "HTTP 403"), instead of an
 *      empty box, so the real reason is visible.
 *
 * Nothing here changes what visitors see on the published page.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nahnu_Video_Thumbnail_Cache {

	/** Folder inside wp-content/uploads. */
	const DIR = 'nahnu-video-thumbs';

	/** admin-ajax action that serves a cached thumbnail to the editor. */
	const AJAX_ACTION = 'nahnu_video_editor_thumb';

	/** Re-download a cached copy older than this. */
	const MAX_AGE = 7 * DAY_IN_SECONDS;

	/** Don't retry a failed download for this long (stored as a transient). */
	const RETRY_AFTER = 10 * MINUTE_IN_SECONDS;

	/** Cached copies are scaled down to at most this width. */
	const MAX_WIDTH = 640;

	public static function init() {
		// wp_ajax_ only: signed-in users. There is deliberately no
		// wp_ajax_nopriv_ version, visitors never use this.
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( __CLASS__, 'ajax_serve' ) );
	}

	/**
	 * The image URL the editor preview should use for a video's thumbnail:
	 * this site's own admin-only thumbnail address (see the class notes).
	 * Nothing is downloaded here; that happens when the editor asks for
	 * the image, so a preview with many videos still renders instantly.
	 *
	 * @param string $guid               Bunny video GUID.
	 * @param string $thumbnail_filename Bunny's filename for the cover photo.
	 * @param string $cdn_url            The CDN URL, returned unchanged if self-hosting is turned off.
	 * @return string
	 */
	public static function editor_src( $guid, $thumbnail_filename, $cdn_url ) {
		/**
		 * Whether the block editor preview uses self-hosted copies of
		 * thumbnails instead of loading them from the Bunny CDN.
		 *
		 * @param bool $enabled Default true.
		 */
		if ( ! apply_filters( 'nahnu_video_editor_local_thumbnails', true ) || empty( $cdn_url ) ) {
			return $cdn_url;
		}

		$guid = self::clean_guid( $guid );
		if ( '' === $guid ) {
			return $cdn_url;
		}

		return add_query_arg(
			array(
				'action' => self::AJAX_ACTION,
				'guid'   => $guid,
				// Changes when the cover photo changes in Bunny, so the
				// browser never shows a stale copy from its own cache.
				'v'      => self::version_key( $thumbnail_filename ),
			),
			admin_url( 'admin-ajax.php' )
		);
	}

	/**
	 * admin-ajax handler: sends the thumbnail image itself, downloading
	 * and caching it first if needed. Only for users who can edit posts.
	 */
	public static function ajax_serve() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			status_header( 403 );
			exit;
		}

		$guid = isset( $_GET['guid'] ) ? self::clean_guid( sanitize_text_field( wp_unslash( $_GET['guid'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only image request, capability-checked above.
		if ( '' === $guid ) {
			status_header( 400 );
			exit;
		}

		$post_id  = Nahnu_Video_Data::get_post_by_guid( $guid );
		$thumb_fn = $post_id ? (string) get_post_meta( $post_id, Nahnu_Video_Sync::META_THUMBNAIL_FILENAME, true ) : '';
		$thumb_fn = $thumb_fn ? $thumb_fn : 'thumbnail.jpg';

		$api  = new Nahnu_Video_Bunny_API();
		$urls = $api->get_cdn_urls( $guid, $thumb_fn );

		$result = self::ensure_file( $guid, $thumb_fn, $urls['thumbnail'] );

		if ( ! empty( $result['path'] ) ) {
			self::send_file( $result['path'] );
		}

		self::send_placeholder( isset( $result['error'] ) ? $result['error'] : '' );
	}

	/**
	 * Makes sure a fresh cached copy exists.
	 *
	 * @param string $guid
	 * @param string $thumbnail_filename
	 * @param string $cdn_url Signed CDN URL to download from.
	 * @return array{path?: string, error?: string}
	 */
	public static function ensure_file( $guid, $thumbnail_filename, $cdn_url ) {
		$guid = self::clean_guid( $guid );
		if ( '' === $guid ) {
			return array( 'error' => 'invalid video id' );
		}

		$paths = self::paths();
		if ( ! $paths ) {
			return array( 'error' => 'uploads folder not writable' );
		}

		$file_path = $paths['dir'] . '/' . $guid . '-' . self::version_key( $thumbnail_filename ) . '.jpg';

		if ( file_exists( $file_path ) ) {
			if ( ( time() - (int) filemtime( $file_path ) ) >= self::MAX_AGE ) {
				// Stale: try to refresh, but keep the old copy if that fails.
				self::download( $cdn_url, $file_path, $guid, $paths['dir'] );
			}
			return array( 'path' => $file_path );
		}

		$error = self::download( $cdn_url, $file_path, $guid, $paths['dir'] );

		return '' === $error ? array( 'path' => $file_path ) : array( 'error' => $error );
	}

	/**
	 * The public URL of a cached copy, or '' if there isn't one yet. Kept
	 * for anything that wants the file itself; the editor no longer uses it.
	 *
	 * @param string $guid
	 * @param string $thumbnail_filename
	 * @param string $cdn_url
	 * @return string
	 */
	public static function ensure( $guid, $thumbnail_filename, $cdn_url ) {
		$result = self::ensure_file( $guid, $thumbnail_filename, $cdn_url );
		$paths  = self::paths( false );
		if ( empty( $result['path'] ) || ! $paths ) {
			return '';
		}
		return $paths['url'] . '/' . basename( $result['path'] );
	}

	/**
	 * Removes every cached copy for a GUID, e.g. when its thumbnail
	 * filename changed in Bunny or the video was removed.
	 *
	 * @param string $guid
	 */
	public static function forget( $guid ) {
		$guid = self::clean_guid( $guid );
		if ( '' === $guid ) {
			return;
		}

		// Always allow an immediate retry, even if there are no files.
		delete_transient( self::fail_key( $guid ) );

		$paths = self::paths( false );
		if ( ! $paths || ! is_dir( $paths['dir'] ) ) {
			return;
		}
		foreach ( (array) glob( $paths['dir'] . '/' . $guid . '-*.jpg' ) as $old ) {
			wp_delete_file( $old );
		}
	}

	/**
	 * Deletes the whole cache folder. Used by uninstall (opt-in data
	 * removal) and available for a manual reset.
	 */
	public static function clear_all() {
		$paths = self::paths( false );
		if ( ! $paths || ! is_dir( $paths['dir'] ) ) {
			return;
		}
		$fs = self::filesystem();
		if ( $fs ) {
			$fs->rmdir( $paths['dir'], true );
		}
	}

	/* =========================================================
	 * Internals
	 * ========================================================= */

	/**
	 * Downloads one thumbnail to disk. Never throws. A failure is
	 * remembered briefly (with its reason) so a preview with many videos
	 * doesn't hammer a CDN that's refusing requests.
	 *
	 * @param string $cdn_url
	 * @param string $file_path
	 * @param string $guid
	 * @param string $dir
	 * @return string '' on success, otherwise a short reason, e.g. "HTTP 403".
	 */
	private static function download( $cdn_url, $file_path, $guid, $dir ) {
		$fail_key = self::fail_key( $guid );
		$previous = get_transient( $fail_key );
		if ( is_string( $previous ) && '' !== $previous && ! is_numeric( $previous ) ) {
			return $previous;
		}

		$response = wp_remote_get(
			$cdn_url,
			array(
				'timeout'   => 10,
				'sslverify' => true,
				'headers'   => array(
					// Sent like a normal page view of this site, so Pull Zone
					// "allowed referrers" / hotlink rules let it through.
					'Referer' => home_url( '/' ),
					'Accept'  => 'image/avif,image/webp,image/jpeg,image/png,image/*;q=0.8',
				),
			)
		);

		$error = '';
		$body  = '';
		if ( is_wp_error( $response ) ) {
			$error = $response->get_error_message();
		} else {
			$status = (int) wp_remote_retrieve_response_code( $response );
			$type   = (string) wp_remote_retrieve_header( $response, 'content-type' );
			$body   = (string) wp_remote_retrieve_body( $response );
			if ( 200 !== $status ) {
				$error = 'HTTP ' . $status;
			} elseif ( '' === $body ) {
				$error = 'empty response';
			} elseif ( 0 !== strpos( $type, 'image/' ) ) {
				$error = 'not an image (' . ( $type ? $type : 'unknown type' ) . ')';
			}
		}

		if ( '' !== $error ) {
			set_transient( $fail_key, substr( sanitize_text_field( $error ), 0, 120 ), self::RETRY_AFTER );
			return $error;
		}

		$fs = self::filesystem();
		if ( ! $fs ) {
			return 'cannot write to the uploads folder';
		}

		// A new cover photo gets a new filename; drop the previous copies
		// so the folder doesn't collect one file per change forever.
		foreach ( (array) glob( $dir . '/' . $guid . '-*.jpg' ) as $old ) {
			if ( $old !== $file_path ) {
				wp_delete_file( $old );
			}
		}

		if ( ! $fs->put_contents( $file_path, $body, FS_CHMOD_FILE ) ) {
			return 'cannot write to the uploads folder';
		}

		self::shrink( $file_path );

		return '';
	}

	/**
	 * Scales a cached copy down to preview size. Best effort: if the
	 * server has no image library, the original is kept.
	 *
	 * @param string $file_path
	 */
	private static function shrink( $file_path ) {
		if ( ! function_exists( 'wp_get_image_editor' ) ) {
			return;
		}
		$editor = wp_get_image_editor( $file_path );
		if ( is_wp_error( $editor ) ) {
			return;
		}
		$size = $editor->get_size();
		if ( empty( $size['width'] ) || $size['width'] <= self::MAX_WIDTH ) {
			return;
		}
		if ( ! is_wp_error( $editor->resize( self::MAX_WIDTH, null ) ) ) {
			$editor->set_quality( 80 );
			$editor->save( $file_path, 'image/jpeg' );
		}
	}

	/**
	 * Sends a cached image and stops.
	 *
	 * @param string $file_path
	 */
	private static function send_file( $file_path ) {
		$mime = function_exists( 'wp_get_image_mime' ) ? wp_get_image_mime( $file_path ) : '';
		if ( ! $mime ) {
			$mime = 'image/jpeg';
		}

		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Length: ' . (int) filesize( $file_path ) );
		// The URL changes whenever the cover photo changes (v=...), so
		// the editor's browser may keep it for a while.
		header( 'Cache-Control: private, max-age=86400' );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming this plugin's own cached image file.
		exit;
	}

	/**
	 * Sends a small "thumbnail unavailable" image that says why, and stops.
	 *
	 * @param string $reason What Bunny (or the server) answered.
	 */
	private static function send_placeholder( $reason ) {
		nocache_headers();
		header( 'Content-Type: image/svg+xml; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );

		$line1 = __( 'Thumbnail unavailable in the editor', 'nahnu-video-for-bunny-stream-bunny-net' );
		$line2 = $reason
			/* translators: %s: the answer the server got from Bunny, e.g. "HTTP 403" */
			? sprintf( __( 'Bunny answered: %s', 'nahnu-video-for-bunny-stream-bunny-net' ), $reason )
			: __( 'Your server could not get it from Bunny', 'nahnu-video-for-bunny-stream-bunny-net' );
		$line3 = __( 'The published page is not affected', 'nahnu-video-for-bunny-stream-bunny-net' );

		printf(
			'<svg xmlns="http://www.w3.org/2000/svg" width="640" height="360" viewBox="0 0 640 360"><rect width="640" height="360" fill="#1d1f24"/><g font-family="-apple-system,Segoe UI,Roboto,sans-serif" text-anchor="middle" fill="#ffffff"><text x="320" y="160" font-size="22" font-weight="600">%1$s</text><text x="320" y="196" font-size="18" fill="#f2c94c">%2$s</text><text x="320" y="230" font-size="14" fill="#a0a4ab">%3$s</text></g></svg>',
			esc_html( $line1 ),
			esc_html( $line2 ),
			esc_html( $line3 )
		);
		exit;
	}

	/**
	 * @param mixed $guid
	 * @return string Lowercase GUID, or '' if it isn't one.
	 */
	private static function clean_guid( $guid ) {
		$guid = strtolower( trim( (string) $guid ) );
		return preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $guid ) ? $guid : '';
	}

	/**
	 * @param string $thumbnail_filename
	 * @return string Short hash of Bunny's thumbnail filename.
	 */
	private static function version_key( $thumbnail_filename ) {
		return substr( md5( (string) $thumbnail_filename ), 0, 8 );
	}

	/**
	 * @param string $guid
	 * @return string
	 */
	private static function fail_key( $guid ) {
		// "_err_" rather than the earlier builds' "_fail_": those stored
		// just 1 instead of the reason, so they're simply left to expire.
		return 'nahnu_video_thumb_err_' . md5( $guid );
	}

	/**
	 * @return WP_Filesystem_Base|null
	 */
	private static function filesystem() {
		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}
		return $wp_filesystem ? $wp_filesystem : null;
	}

	/**
	 * The cache folder's path and URL, creating the folder (with an
	 * index.html, like uploads itself) when asked to.
	 *
	 * @param bool $create
	 * @return array{dir: string, url: string}|null
	 */
	private static function paths( $create = true ) {
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return null;
		}

		$dir = trailingslashit( $uploads['basedir'] ) . self::DIR;
		$url = trailingslashit( $uploads['baseurl'] ) . self::DIR;

		if ( $create && ! is_dir( $dir ) ) {
			if ( ! wp_mkdir_p( $dir ) ) {
				return null;
			}
			$fs = self::filesystem();
			if ( $fs ) {
				$fs->put_contents( $dir . '/index.html', '', FS_CHMOD_FILE );
			}
		}

		return array(
			'dir' => $dir,
			'url' => set_url_scheme( $url, is_ssl() ? 'https' : 'http' ),
		);
	}
}
