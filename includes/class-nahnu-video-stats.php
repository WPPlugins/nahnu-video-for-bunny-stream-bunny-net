<?php
/**
 * Play count and watch-time statistics.
 *
 * Play count rides along for free on the regular sync (Bunny returns a
 * lifetime "views" total on every video object, see
 * Nahnu_Video_Sync::META_VIEWS). Watch time does not: it only comes
 * from the separate /statistics endpoint, which returns a time-series
 * that has to be summed, and is heavy enough that it's kept as its own
 * refresh path (manual per-video, manual "refresh all", or its own
 * slower daily cron) rather than being bolted onto every library sync.
 *
 * This class is also the plugin's public stats API for other plugins:
 * nahnu_video_get_stats() (a plain PHP function, the normal WordPress
 * convention for cross-plugin integration, see
 * nahnu-video-functions.php) and a read-only REST endpoint for
 * anything that isn't PHP running on the same site.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nahnu_Video_Stats {

	const META_WATCH_TIME_SECONDS = '_nahnu_video_watch_time_seconds';
	const META_ENGAGEMENT_SCORE   = '_nahnu_video_engagement_score';
	const META_STATS_UPDATED      = '_nahnu_video_stats_updated_at';

	const CRON_HOOK = 'nahnu_video_cron_stats_refresh';

	/** Follow-up event that continues a background refresh, one small batch at a time. */
	const BATCH_HOOK = 'nahnu_video_cron_stats_batch';

	/** Videos refreshed per background batch, and per "Refresh All" request. */
	const BATCH_SIZE = 10;

	/** Seconds one batch may spend talking to Bunny before it hands over to the next. */
	const BATCH_SECONDS = 20;

	/**
	 * Earliest date passed to Bunny's statistics endpoint when asking
	 * for a "lifetime" total. Bunny defaults to the last 30 days if
	 * dateFrom is omitted, so this has to be set explicitly and far
	 * enough back to predate any video on the library. Bunny's own
	 * data retention may not actually go back this far, see the
	 * caveat in refresh_stats_for_post().
	 */
	const LIFETIME_START_DATE = '2015-01-01T00:00:00Z';

	public static function init() {
		add_action( 'wp_ajax_nahnu_video_refresh_stats', array( __CLASS__, 'ajax_refresh_single' ) );
		add_action( 'wp_ajax_nahnu_video_refresh_all_stats', array( __CLASS__, 'ajax_refresh_all' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest_routes' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_cron' ) );
		add_action( self::BATCH_HOOK, array( __CLASS__, 'run_cron_batch' ) );

		// Checked on admin and cron requests only, never on visitors' page views.
		if ( is_admin() || wp_doing_cron() ) {
			add_action( 'init', array( __CLASS__, 'maybe_schedule_cron' ) );
		}
	}

	/**
	 * A daily background refresh so stats stay reasonably current
	 * without anyone needing to click a button, deliberately a fixed
	 * daily cadence (not user-configurable like library sync) since
	 * watch-time data doesn't change fast enough to justify anything
	 * more frequent, and this endpoint is heavier per call than the
	 * regular video-list sync.
	 */
	public static function maybe_schedule_cron() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time(), 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Pulls fresh watch-time/engagement data for one video from Bunny
	 * and stores it as post meta.
	 *
	 * @param int $post_id
	 * @return array|WP_Error The stored stats array on success.
	 */
	public static function refresh_stats_for_post( $post_id ) {
		$guid = get_post_meta( $post_id, Nahnu_Video_Sync::META_GUID, true );
		if ( empty( $guid ) ) {
			return new WP_Error( 'nahnu_video_no_guid', __( 'This video has no Bunny GUID on file.', 'nahnu-video-for-bunny-stream-bunny-net' ) );
		}

		$api = new Nahnu_Video_Bunny_API();

		// Ask Bunny only for the days this video has existed. Asking from
		// LIFETIME_START_DATE for every video means a decade of daily
		// figures to download and decode each time; from the upload date
		// the answer is the same and far smaller.
		$date_from = self::LIFETIME_START_DATE;
		$uploaded  = strtotime( (string) get_post_meta( $post_id, Nahnu_Video_Sync::META_UPLOADED, true ) );
		if ( $uploaded && $uploaded > strtotime( self::LIFETIME_START_DATE ) ) {
			$date_from = gmdate( 'Y-m-d\T00:00:00\Z', $uploaded - DAY_IN_SECONDS );
		}

		// NOTE: Bunny's statistics history may not actually retain data
		// back to LIFETIME_START_DATE for older accounts/videos, this
		// requests the widest window the API allows and sums whatever
		// comes back, which is the best "lifetime" approximation
		// available without Bunny exposing a single cumulative field.
		$response = $api->get_video_statistics( $guid, $date_from, gmdate( 'c' ) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$watch_time_seconds = 0;
		if ( ! empty( $response['watchTimeChart'] ) && is_array( $response['watchTimeChart'] ) ) {
			$watch_time_seconds = array_sum( $response['watchTimeChart'] );
		}

		$engagement = isset( $response['engagementScore'] ) ? (int) $response['engagementScore'] : null;
		unset( $response ); // Can be large; not needed past this point.

		update_post_meta( $post_id, self::META_WATCH_TIME_SECONDS, (int) $watch_time_seconds );
		if ( null !== $engagement ) {
			update_post_meta( $post_id, self::META_ENGAGEMENT_SCORE, $engagement );
		}
		update_post_meta( $post_id, self::META_STATS_UPDATED, current_time( 'mysql' ) );

		$stats = self::get_stats( $post_id );

		/**
		 * Fires after one video's watch-time/engagement stats have been
		 * freshly pulled from Bunny, the hook point for another plugin
		 * to merge in its own tracking data or mirror stats elsewhere.
		 *
		 * @param int   $post_id
		 * @param array $stats See Nahnu_Video_Stats::get_stats().
		 */
		do_action( 'nahnu_video_stats_refreshed', $post_id, $stats );

		return $stats;
	}

	/**
	 * Refreshes one small batch of videos, in ID order, starting after
	 * $after_id. There is no bulk statistics endpoint (it is one Bunny
	 * API call per video), so a whole library is never done in a single
	 * request: the daily cron and the "Refresh All Stats" button both
	 * walk through it batch by batch.
	 *
	 * @param int $after_id Only videos with a higher post ID. 0 starts from the beginning.
	 * @return array{refreshed: int, failed: int, last_id: int, done: bool}
	 */
	public static function refresh_batch( $after_id = 0 ) {
		$after_id = max( 0, (int) $after_id );
		$filter   = static function ( $where ) use ( $after_id ) {
			global $wpdb;
			return $where . $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", $after_id );
		};

		add_filter( 'posts_where', $filter );
		$query = new WP_Query(
			array(
				'post_type'              => Nahnu_Video_Post_Type::POST_TYPE,
				'post_status'            => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page'         => self::BATCH_SIZE,
				'fields'                 => 'ids',
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'suppress_filters'       => false,
			)
		);
		remove_filter( 'posts_where', $filter );

		$post_ids  = array_map( 'intval', $query->posts );
		$refreshed = 0;
		$failed    = 0;
		$last_id   = $after_id;
		$started   = microtime( true );
		$stopped   = false;

		foreach ( $post_ids as $post_id ) {
			// Out of time: the rest of this batch is picked up by the next one.
			if ( ( microtime( true ) - $started ) > self::BATCH_SECONDS ) {
				$stopped = true;
				break;
			}
			$result = self::refresh_stats_for_post( $post_id );
			is_wp_error( $result ) ? $failed++ : $refreshed++;
			$last_id = $post_id;
		}

		return array(
			'refreshed' => $refreshed,
			'failed'    => $failed,
			'last_id'   => $last_id,
			'done'      => ! $stopped && count( $post_ids ) < self::BATCH_SIZE,
		);
	}

	/**
	 * Refreshes every synced video in one go. Kept for other code that
	 * calls it directly; the plugin itself uses refresh_batch().
	 *
	 * @return array{refreshed: int, failed: int}
	 */
	public static function refresh_all_stats() {
		$refreshed = 0;
		$failed    = 0;
		$after_id  = 0;

		do {
			$batch      = self::refresh_batch( $after_id );
			$refreshed += $batch['refreshed'];
			$failed    += $batch['failed'];
			$moved      = $batch['last_id'] > $after_id;
			$after_id   = $batch['last_id'];
		} while ( ! $batch['done'] && $moved );

		return array( 'refreshed' => $refreshed, 'failed' => $failed );
	}

	/**
	 * Daily cron: starts a background refresh from the first video.
	 */
	public static function run_cron() {
		self::run_cron_batch( 0 );
	}

	/**
	 * Runs one background batch and, if videos are left, queues the next
	 * one a minute later. Spreading the work out keeps any single request
	 * short, so the daily refresh never holds a PHP worker for minutes.
	 *
	 * @param int $after_id
	 */
	public static function run_cron_batch( $after_id = 0 ) {
		$api = new Nahnu_Video_Bunny_API();
		if ( ! $api->has_credentials() ) {
			return;
		}

		/**
		 * Whether watch-time statistics are refreshed in the background
		 * once a day. Return false to turn that off (the buttons in the
		 * dashboard still work).
		 *
		 * @param bool $enabled Default true.
		 */
		if ( ! apply_filters( 'nahnu_video_auto_refresh_stats', true ) ) {
			return;
		}

		$batch = self::refresh_batch( (int) $after_id );

		// Stop on a batch that made no progress (e.g. Bunny is not answering):
		// tomorrow's run starts again, instead of this one retrying all day.
		if ( $batch['done'] || $batch['last_id'] <= (int) $after_id || 0 === $batch['refreshed'] ) {
			return;
		}

		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::BATCH_HOOK, array( (int) $batch['last_id'] ) );
	}

	/**
	 * The plugin's core stats read, everything else (the PHP helper
	 * function, the REST endpoints, the admin column) calls this same
	 * method, so there's exactly one place that defines what "stats for
	 * a video" means.
	 *
	 * @param int $post_id
	 * @return array{
	 *     post_id: int,
	 *     play_count: int,
	 *     watch_time_seconds: int,
	 *     watch_time_human: string,
	 *     engagement_score: int|null,
	 *     last_updated: string|null
	 * }|WP_Error
	 */
	public static function get_stats( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || Nahnu_Video_Post_Type::POST_TYPE !== $post->post_type ) {
			return new WP_Error( 'nahnu_video_not_found', __( 'No video found with that ID.', 'nahnu-video-for-bunny-stream-bunny-net' ) );
		}

		$watch_time_seconds = (int) get_post_meta( $post_id, self::META_WATCH_TIME_SECONDS, true );
		$engagement         = get_post_meta( $post_id, self::META_ENGAGEMENT_SCORE, true );

		$stats = array(
			'post_id'            => $post_id,
			// Play count rides along on the regular sync already, see
			// the class docblock, so it's read from that existing meta
			// rather than duplicated here.
			'play_count'         => (int) get_post_meta( $post_id, Nahnu_Video_Sync::META_VIEWS, true ),
			'watch_time_seconds' => $watch_time_seconds,
			'watch_time_human'   => self::format_watch_time( $watch_time_seconds ),
			'engagement_score'   => ( '' === $engagement ) ? null : (int) $engagement,
			'last_updated'       => get_post_meta( $post_id, self::META_STATS_UPDATED, true ) ?: null,
		);

		/**
		 * Filters the stats array returned for one video, by
		 * nahnu_video_get_stats(), the REST stats endpoints, and the
		 * Video Control stats column. The hook point for another plugin
		 * to add its own fields (e.g. a separate analytics number) or
		 * adjust these before they're shown/returned.
		 *
		 * @param array $stats   See the return shape documented above get_stats().
		 * @param int   $post_id
		 */
		return apply_filters( 'nahnu_video_stats', $stats, $post_id );
	}

	/**
	 * @param int $seconds
	 * @return string e.g. "3h 12m", "45m", "0m"
	 */
	public static function format_watch_time( $seconds ) {
		$seconds = max( 0, (int) $seconds );
		$hours   = floor( $seconds / 3600 );
		$minutes = floor( ( $seconds % 3600 ) / 60 );

		if ( $hours > 0 ) {
			return sprintf( '%dh %dm', $hours, $minutes );
		}
		return sprintf( '%dm', $minutes );
	}

	/**
	 * AJAX: manually refresh one video's stats (row-level "refresh"
	 * button in the admin list).
	 */
	public static function ajax_refresh_single() {
		check_ajax_referer( 'nahnu_video_stats', 'nonce' );

		$post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'nahnu-video-for-bunny-stream-bunny-net' ) ), 403 );
		}

		$result = self::refresh_stats_for_post( $post_id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: the Settings screen's "Refresh All Stats Now" button.
	 */
	public static function ajax_refresh_all() {
		check_ajax_referer( 'nahnu_video_stats', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'nahnu-video-for-bunny-stream-bunny-net' ) ), 403 );
		}

		// One batch per request; the button keeps calling until 'done'.
		$after_id = isset( $_POST['after_id'] ) ? absint( $_POST['after_id'] ) : 0;

		wp_send_json_success( self::refresh_batch( $after_id ) );
	}

	/**
	 * Public REST surface for stats, for anything that isn't a PHP
	 * plugin on the same WordPress install (a separate app, a
	 * dashboard, JS running elsewhere). Read-only and deliberately
	 * public (no auth) for published videos only, the same way a view
	 * counter on any public video page would be. This exposes
	 * aggregate numbers, not anything sensitive like API keys.
	 */
	public static function register_rest_routes() {
		register_rest_route(
			'nahnu-video/v1',
			'/stats/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_get_single' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'id' => array( 'type' => 'integer' ),
				),
			)
		);

		register_rest_route(
			'nahnu-video/v1',
			'/stats',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_get_list' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'category' => array( 'type' => 'string', 'default' => '' ),
					'tag'      => array( 'type' => 'string', 'default' => '' ),
					'orderby'  => array( 'type' => 'string', 'default' => 'plays' ),
					'count'    => array( 'type' => 'integer', 'default' => 20 ),
				),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_get_single( $request ) {
		$post_id = (int) $request->get_param( 'id' );
		$post    = get_post( $post_id );

		if ( ! $post || 'publish' !== $post->post_status || Nahnu_Video_Post_Type::POST_TYPE !== $post->post_type ) {
			return new WP_Error( 'nahnu_video_not_found', __( 'No published video found with that ID.', 'nahnu-video-for-bunny-stream-bunny-net' ), array( 'status' => 404 ) );
		}

		return new WP_REST_Response( self::get_stats( $post_id ), 200 );
	}

	/**
	 * List variant, e.g. "top 10 most-played videos in the Tutorials
	 * category", the kind of query a related plugin (a leaderboard
	 * widget, a "trending videos" block elsewhere) would actually want
	 * rather than fetching every video's stats one at a time.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response
	 */
	public static function rest_get_list( $request ) {
		$orderby_param = $request->get_param( 'orderby' );
		$meta_key      = ( 'watch_time' === $orderby_param ) ? self::META_WATCH_TIME_SECONDS : Nahnu_Video_Sync::META_VIEWS;

		// Hard cap regardless of what's requested. This is a public,
		// unauthenticated endpoint, so an unbounded or negative count
		// (WP_Query treats -1 as "no limit") could be used to pull a
		// site's entire video library in one request.
		$count = min( 100, max( 1, (int) $request->get_param( 'count' ) ) );

		$query_args = array(
			'post_type'      => Nahnu_Video_Post_Type::POST_TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => $count,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_key'       => $meta_key,
			'orderby'        => 'meta_value_num',
			'order'          => 'DESC',
		);

		$tax_query = array();
		if ( $request->get_param( 'category' ) ) {
			$tax_query[] = array( 'taxonomy' => Nahnu_Video_Post_Type::TAX_CATEGORY, 'field' => 'slug', 'terms' => sanitize_title( $request->get_param( 'category' ) ) );
		}
		if ( $request->get_param( 'tag' ) ) {
			$tax_query[] = array( 'taxonomy' => Nahnu_Video_Post_Type::TAX_TAG, 'field' => 'slug', 'terms' => sanitize_title( $request->get_param( 'tag' ) ) );
		}
		if ( ! empty( $tax_query ) ) {
			$query_args['tax_query'] = $tax_query; // phpcs:ignore
		}

		$post_ids = ( new WP_Query( $query_args ) )->posts;
		Nahnu_Video_Data::prime_caches( $post_ids ); // Avoids a fresh query per video in the get_stats() loop below.

		$results = array();
		foreach ( $post_ids as $post_id ) {
			$stats          = self::get_stats( $post_id );
			$stats['title'] = get_the_title( $post_id );
			$results[]      = $stats;
		}

		return new WP_REST_Response( $results, 200 );
	}
}
