<?php
/**
 * Thin wrapper around the Bunny Stream REST API.
 *
 * Every method returns either the decoded response array, or a
 * WP_Error, the standard WordPress convention, so calling code
 * (the sync engine in Phase 2, the "Test Connection" AJAX handler in
 * Phase 3) can use the same is_wp_error() check everywhere instead of
 * juggling exceptions, HTTP codes, and JSON errors separately.
 *
 * No caching or transients here on purpose. This class is deliberately
 * "dumb pipe to the API." Sync logic and caching decisions belong in
 * Phase 2, so this class stays easy to unit test in isolation.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nahnu_Video_Bunny_API {

	/** Bunny Stream API base URL. */
	const BASE_URL = 'https://video.bunnycdn.com';

	/** @var string */
	private $library_id;

	/** @var string */
	private $api_key;

	/**
	 * Reads credentials from saved settings by default, but accepts
	 * explicit overrides, needed by the "Test Connection" button,
	 * which must validate credentials the user just typed and hasn't
	 * saved yet.
	 *
	 * @param string|null $library_id
	 * @param string|null $api_key
	 */
	public function __construct( $library_id = null, $api_key = null ) {
		// Explicit arguments (the Test Connection button) always win, so
		// the credentials filter can never make that test check something
		// other than what the person just typed.
		if ( null !== $library_id || null !== $api_key ) {
			$this->library_id = (string) $library_id;
			$this->api_key    = (string) $api_key;
			return;
		}

		$credentials      = self::credentials();
		$this->library_id = $credentials['library_id'];
		$this->api_key    = $credentials['api_key'];
	}

	/**
	 * The Bunny Stream Library ID and API key this plugin uses, after the
	 * nahnu_video_bunny_credentials filter. Every API call, CDN/embed URL
	 * and webhook check reads credentials through here.
	 *
	 * @return array{library_id: string, api_key: string}
	 */
	public static function credentials() {
		$credentials = array(
			'library_id' => (string) Nahnu_Video_Settings::get( 'library_id', '' ),
			'api_key'    => (string) Nahnu_Video_Settings::get( 'api_key', '' ),
		);

		/**
		 * Filters the Bunny Stream credentials, so another plugin that
		 * already stores them (e.g. an offload plugin) can share its own
		 * instead of the site owner entering them twice. A good callback
		 * only fills in values that are empty here, so anything the site
		 * owner typed into Settings still wins. Return the array unchanged
		 * to keep this plugin's own values. The CDN Pull Zone is not part
		 * of this; it always comes from this plugin's Settings.
		 *
		 * @param array $credentials { library_id: string, api_key: string }
		 */
		$filtered = apply_filters( 'nahnu_video_bunny_credentials', $credentials );

		return array(
			'library_id' => isset( $filtered['library_id'] ) ? trim( (string) $filtered['library_id'] ) : $credentials['library_id'],
			'api_key'    => isset( $filtered['api_key'] ) ? trim( (string) $filtered['api_key'] ) : $credentials['api_key'],
		);
	}

	/**
	 * The Library ID this instance talks to.
	 *
	 * @return string
	 */
	public function get_library_id() {
		return (string) $this->library_id;
	}

	/**
	 * Whether both the Library ID and the API key are set.
	 *
	 * @return bool
	 */
	public function has_credentials() {
		return '' !== (string) $this->library_id && '' !== (string) $this->api_key;
	}

	/**
	 * List videos in the library.
	 *
	 * @see https://docs.bunny.net/api-reference/stream
	 *
	 * @param array $args {
	 *     Optional. Query params Bunny's endpoint accepts.
	 *
	 *     @type int    $page      Page number, 1-indexed. Default 1.
	 *     @type int    $itemsPerPage Default 100.
	 *     @type string $search    Filter by title.
	 *     @type string $orderBy   date | title.
	 * }
	 * @return array|WP_Error Decoded response body on success.
	 */
	public function list_videos( array $args = array() ) {
		$defaults = array(
			'page'         => 1,
			'itemsPerPage' => 100,
		);
		$query = wp_parse_args( $args, $defaults );

		return $this->request( 'GET', '/library/' . rawurlencode( $this->library_id ) . '/videos', $query );
	}

	/**
	 * Get a single video's full metadata by its Bunny GUID.
	 *
	 * @param string $video_guid
	 * @return array|WP_Error
	 */
	public function get_video( $video_guid ) {
		return $this->request( 'GET', '/library/' . rawurlencode( $this->library_id ) . '/videos/' . rawurlencode( $video_guid ) );
	}

	/**
	 * Create a video "slot" (metadata only, no binary yet). Matches
	 * Bunny's two-step upload flow: create the object, then PUT the
	 * file. Only the first step is needed for Phase 1/2, since this
	 * plugin's primary flow is importing videos already uploaded
	 * directly in the Bunny dashboard, not uploading through WP.
	 *
	 * @param string $title
	 * @return array|WP_Error
	 */
	public function create_video( $title ) {
		return $this->request(
			'POST',
			'/library/' . rawurlencode( $this->library_id ) . '/videos',
			array(),
			array( 'title' => $title )
		);
	}

	/**
	 * Delete a video from the Bunny library (not just from WordPress).
	 *
	 * @param string $video_guid
	 * @return array|WP_Error
	 */
	public function delete_video( $video_guid ) {
		return $this->request( 'DELETE', '/library/' . rawurlencode( $this->library_id ) . '/videos/' . rawurlencode( $video_guid ) );
	}

	/**
	 * Lightweight credentials check for the Settings screen's
	 * "Test Connection" button, just confirms the library ID and key
	 * are accepted, without caring about the video list contents.
	 *
	 * @return true|WP_Error
	 */
	public function test_connection() {
		$result = $this->list_videos( array( 'itemsPerPage' => 1 ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return true;
	}

	/**
	 * Fetches view/watch-time statistics for one video (or, with
	 * $video_guid omitted, the whole library). This is a separate,
	 * heavier endpoint from list_videos()/get_video(), it returns
	 * time-series data that has to be summed to get a lifetime total,
	 * so it's deliberately NOT called once per video during every
	 * regular sync. See Nahnu_Video_Stats for how/when it's actually used.
	 *
	 * @see https://docs.bunny.net/api-reference/stream/manage-videos/get-video-statistics
	 *
	 * @param string      $video_guid
	 * @param string|null $date_from ISO 8601 UTC datetime. Bunny defaults to "last 30 days" if omitted, pass an early date for a lifetime total.
	 * @param string|null $date_to   ISO 8601 UTC datetime. Defaults to now.
	 * @param bool        $hourly    Hourly buckets instead of daily. Irrelevant once summed, but affects how many data points come back.
	 * @return array|WP_Error Decoded response: viewsChart, watchTimeChart, countryViewCounts, countryWatchTime, engagementScore.
	 */
	public function get_video_statistics( $video_guid, $date_from = null, $date_to = null, $hourly = false ) {
		$query = array( 'videoGuid' => $video_guid );

		if ( $date_from ) {
			$query['dateFrom'] = $date_from;
		}
		if ( $date_to ) {
			$query['dateTo'] = $date_to;
		}
		if ( $hourly ) {
			$query['hourly'] = 'true';
		}

		return $this->request( 'GET', '/library/' . rawurlencode( $this->library_id ) . '/statistics', $query );
	}

	/**
	 * Build the predictable CDN URLs for a video, given its GUID and
	 * the configured pull zone *name* (not full hostname, see
	 * Nahnu_Video_Settings::normalize_pull_zone()). These are plain
	 * string templates, no API call needed for most of them, which is
	 * what lets the shortcode/block render grids instantly instead of
	 * making one request per thumbnail.
	 *
	 * The one exception is the thumbnail filename itself: Bunny only
	 * uses "thumbnail.jpg" for the auto-generated default. The moment
	 * someone picks a different cover photo (dashboard or the Set
	 * Thumbnail API), Bunny assigns it its own filename, returned as
	 * `thumbnailFileName` on the video object, confirmed directly
	 * against how Bunny's own API responses are documented to shape
	 * this field, not assumed. Callers that have already synced this
	 * video should pass that stored filename in; this only falls back
	 * to the "thumbnail.jpg" guess when nothing more specific is known
	 * (e.g. an unsynced raw GUID typed directly into a shortcode).
	 *
	 * @see https://docs.bunny.net/docs/video-storage-structure
	 * @see https://bunny.net/docs/domains, every pull zone's hostname is
	 *      always <pull-zone-name>.b-cdn.net; the ".b-cdn.net" suffix is
	 *      appended here rather than asked of the user, so a typo'd
	 *      "b.cdn.net" or a pasted "https://" can't silently break every
	 *      thumbnail on the site.
	 *
	 * @param string $video_guid
	 * @param string $thumbnail_filename The actual filename Bunny is serving for this video's cover photo, if known. Defaults to Bunny's own default.
	 * @param bool   $sign               Whether to sign the direct file URLs when a Token Authentication key is set. Pass false
	 *                                   for a URL that will be stored (signed URLs expire, so they must only ever be built at render time).
	 * @return array{thumbnail: string, preview: string, hls: string, iframe: string}
	 */
	public function get_cdn_urls( $video_guid, $thumbnail_filename = 'thumbnail.jpg', $sign = true ) {
		// Worked out once per request, not once per video (a grid calls this for every card).
		static $zone_cache = array();
		$raw_zone = (string) Nahnu_Video_Settings::get( 'pull_zone' );
		if ( ! isset( $zone_cache[ $raw_zone ] ) ) {
			$zone_cache[ $raw_zone ] = Nahnu_Video_Settings::normalize_pull_zone( $raw_zone );
		}
		$zone_name = $zone_cache[ $raw_zone ];
		$hostname  = $zone_name . '.b-cdn.net';
		// GUIDs are always plain UUIDs in practice, but this comes from
		// either a shortcode/block attribute or Bunny's own API, encode
		// it defensively so a malformed value can't reshape the path
		// instead of just producing a 404 for that one video.
		$guid = rawurlencode( $video_guid );

		$thumbnail_filename = $thumbnail_filename ? rawurlencode( $thumbnail_filename ) : 'thumbnail.jpg';

		$urls = array(
			'thumbnail'       => "https://{$hostname}/{$guid}/{$thumbnail_filename}",
			// preview.webp is Bunny's small, lightweight animated
			// thumbnail, fine as a lowest-common-denominator fallback,
			// but it's generated at a fixed, low resolution by design,
			// not a quality setting this plugin can raise. Bunny
			// separately provides full-quality preview clips as short
			// video files (preview_hq_webm/mp4 below), used by this
			// plugin's own opt-in front-end hover-preview layer (see
			// class-nahnu-video-render.php, Settings → Hover Preview),
			// and exposed here regardless since Video Control's
			// admin-side browsing UI also uses them, and a theme dev
			// can build their own hover-preview card from this same
			// data via nahnu_video_get_video_data().
			'preview'         => "https://{$hostname}/{$guid}/preview.webp",
			'preview_hq_webm' => "https://{$hostname}/{$guid}/preview_hq.webm",
			'preview_hq_mp4'  => "https://{$hostname}/{$guid}/preview_hq.mp4",
			'hls'             => "https://{$hostname}/{$guid}/playlist.m3u8",
			// Caption files live next to the video: /{guid}/captions/{lang}.vtt
			// (docs.bunny.net/docs/stream-video-storage-structure). Only the
			// folder is built here; Nahnu_Video_Data adds the language.
			'captions_base'   => "https://{$hostname}/{$guid}/captions/",
			// player.mediadelivery.net is the current documented embed
			// domain (docs.bunny.net/stream/storage-structure, confirmed
			// directly rather than assumed from memory, the older
			// iframe.mediadelivery.net domain shows up in a lot of
			// outdated tutorials but isn't what Bunny's own docs list today).
			'iframe'          => 'https://player.mediadelivery.net/embed/' . rawurlencode( $this->library_id ) . '/' . $guid,
		);

		// Signs the direct CDN file URLs above (everything except `hls`
		// and `iframe`) when a Pull Zone Token Authentication key is
		// configured in Settings, off (unsigned, exactly as before) by
		// default. `hls` is deliberately left unsigned: Basic Token
		// Authentication signs one exact file path, and an HLS playlist
		// is useless without its segment files, which would need
		// Bunny's separate directory-level Advanced Token
		// Authentication to also cover, out of scope here, since
		// nothing in this plugin plays HLS directly (playback always
		// goes through Bunny's own `iframe` embed, which authenticates
		// itself through its own, separate Embed View Token mechanism,
		// not this Pull Zone key). `iframe` is left alone for the same
		// reason, it isn't a Pull Zone file URL at all.
		if ( $sign ) {
			$urls = self::sign_cdn_urls( $urls );
		}

		/**
		 * Filters the CDN URLs built for one video, the hook point for
		 * routing thumbnails/previews/HLS/embed through a custom proxy,
		 * a different CDN in front of Bunny, or a signed-URL wrapper,
		 * without touching this class.
		 *
		 * @param array  $urls       thumbnail, preview, preview_hq_webm, preview_hq_mp4, hls, iframe.
		 * @param string $video_guid
		 * @param string $library_id
		 */
		return apply_filters( 'nahnu_video_cdn_urls', $urls, $video_guid, $this->library_id );
	}

	/**
	 * Signs one direct CDN file URL the same way sign_cdn_urls() does,
	 * for files built outside get_cdn_urls() (caption .vtt files).
	 * Returns the URL unchanged when no Token Authentication key is set.
	 *
	 * @param string $url
	 * @return string
	 */
	public function sign_url( $url ) {
		$security_key = Nahnu_Video_Settings::get( 'cdn_token_auth_key', '' );
		if ( empty( $security_key ) || empty( $url ) ) {
			return $url;
		}
		$expires = time() + (int) apply_filters( 'nahnu_video_cdn_token_expiry', DAY_IN_SECONDS );
		return self::sign_one_url( $url, $security_key, $expires );
	}

	/**
	 * Signs a set of direct Bunny CDN file URLs with a token+expires
	 * pair, per Bunny's documented Basic Token Authentication algorithm
	 * (docs.bunny.net/cdn/security/token-authentication/basic, fetched
	 * and confirmed directly rather than assumed from memory):
	 *
	 *     token = Base64(MD5(security_key + path + expires))
	 *
	 * with '+' → '-', '/' → '_', and '=' padding stripped from the
	 * Base64 result. `path` is the URL path only (no scheme/host/query)
	 *, signing the wrong string (e.g. including the hostname) produces
	 * a token that looks plausible but never validates.
	 *
	 * A no-op, returns $urls completely unchanged, when no key is
	 * configured, which is the default, so every existing unsigned site
	 * keeps working exactly as before.
	 *
	 * @param array $urls Map of label => full https URL, as built in get_cdn_urls().
	 * @return array Same shape, with a token/expires query string appended to each signable URL.
	 */
	private static function sign_cdn_urls( array $urls ) {
		$security_key = Nahnu_Video_Settings::get( 'cdn_token_auth_key', '' );
		if ( empty( $security_key ) ) {
			return $urls;
		}

		// Signing happens in every context, including the block editor's
		// REST-powered live preview. (1.0.0 and 1.0.1 skipped signing
		// there as a workaround for editor thumbnails not loading, but a
		// Pull Zone that enforces Token Authentication refuses unsigned
		// URLs with a 403, so on exactly the sites that have this key
		// set, that workaround guaranteed broken editor thumbnails.)

		/**
		 * Filters how many seconds a signed CDN URL stays valid for.
		 * These URLs are rebuilt fresh on every page render (they're
		 * plain string templates, not stored), so a short expiry is
		 * fine for a normal front-end page view. But the block
		 * editor's preview of a video/grid/playlist block is rendered
		 * once and then sits in the DOM for as long as that tab stays
		 * open, it does NOT silently re-fetch on a timer, only when
		 * the block's own settings change. A short expiry here means
		 * thumbnails quietly 404 in any editing session (or any
		 * front-end page cache) that outlives it. Default is 24 hours,
		 * comfortably longer than a normal editing session or page
		 * cache TTL, while still expiring eventually rather than never.
		 *
		 * @param int $expires_in Seconds until expiry. Default 86400 (24 hours).
		 */
		$expires_in = (int) apply_filters( 'nahnu_video_cdn_token_expiry', DAY_IN_SECONDS );
		$expires    = time() + $expires_in;

		$signable = array( 'thumbnail', 'preview', 'preview_hq_webm', 'preview_hq_mp4' );

		foreach ( $signable as $key ) {
			if ( empty( $urls[ $key ] ) ) {
				continue;
			}
			$urls[ $key ] = self::sign_one_url( $urls[ $key ], $security_key, $expires );
		}

		return $urls;
	}

	/**
	 * Signs a single Bunny CDN URL. Split out from sign_cdn_urls() so
	 * it's independently testable and so the hashable-string
	 * construction (the one part that has to match Bunny's algorithm
	 * exactly, byte for byte) lives in exactly one place.
	 *
	 * @param string $url          Full https URL to sign.
	 * @param string $security_key Pull Zone Token Authentication key.
	 * @param int    $expires      Unix timestamp.
	 * @return string The URL with `?token=...&expires=...` appended.
	 */
	private static function sign_one_url( $url, $security_key, $expires ) {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( ! $path ) {
			return $url; // Malformed URL, fail open rather than sign garbage.
		}

		$hashable = $security_key . $path . $expires;
		$token    = base64_encode( md5( $hashable, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- this is URL-signing per Bunny's own documented algorithm, not data obfuscation.
		$token    = rtrim( strtr( $token, '+/', '-_' ), '=' );

		return add_query_arg(
			array(
				'token'   => $token,
				'expires' => $expires,
			),
			$url
		);
	}

	/**
	 * Shared request handler: builds the authenticated request, fires it
	 * via wp_remote_request (never curl directly, since that keeps the
	 * plugin compatible with whatever HTTP transport WP or the host has
	 * configured), and normalizes every failure mode into a WP_Error.
	 *
	 * @param string $method  GET | POST | DELETE
	 * @param string $path    Endpoint path, e.g. "/library/123/videos".
	 * @param array  $query   Query string params.
	 * @param array  $body    Request body, JSON-encoded if non-empty.
	 * @return array|WP_Error Decoded JSON body on success.
	 */
	private function request( $method, $path, array $query = array(), array $body = array() ) {
		if ( empty( $this->library_id ) || empty( $this->api_key ) ) {
			return new WP_Error(
				'nahnu_video_missing_credentials',
				__( 'Bunny Library ID or API key is not set.', 'nahnu-video-for-bunny-stream-bunny-net' )
			);
		}

		$url = self::BASE_URL . $path;
		if ( ! empty( $query ) ) {
			$url = add_query_arg( $query, $url );
		}

		$request_args = array(
			'method'  => $method,
			'timeout' => 15,
			'headers' => array(
				'AccessKey' => $this->api_key,
				'Accept'    => 'application/json',
			),
		);

		if ( ! empty( $body ) ) {
			$request_args['headers']['Content-Type'] = 'application/json';
			$request_args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( $url, $request_args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = wp_remote_retrieve_response_code( $response );
		$raw    = wp_remote_retrieve_body( $response );
		$data   = json_decode( $raw, true );

		if ( $status < 200 || $status >= 300 ) {
			$message = is_array( $data ) && ! empty( $data['message'] )
				? $data['message']
				: sprintf(
					/* translators: %d: HTTP status code returned by Bunny's API */
					__( 'Bunny API returned an unexpected status: %d', 'nahnu-video-for-bunny-stream-bunny-net' ),
					$status
				);

			return new WP_Error( 'nahnu_video_api_error', $message, array( 'status' => $status ) );
		}

		// Some Bunny endpoints (e.g. DELETE) return an empty 200 body.
		return is_array( $data ) ? $data : array();
	}
}
