<?php
/**
 * Sync engine.
 *
 * Pulls the video list from Bunny and upserts each one into the
 * nahnu_video CPT as post meta. Two entry points call the same
 * run_sync() method so "Sync Now" and the cron job can never drift
 * out of sync (pun intended) with each other:
 *
 *   - Manual: AJAX action fired by the "Sync Now" button (Phase 3 UI).
 *   - Scheduled: WP-Cron, interval controlled by the auto_sync setting.
 *
 * Dedupe is keyed on the Bunny GUID (stored as post meta), never on
 * post title, titles can be edited or duplicated in Bunny itself,
 * but the GUID is permanent, so it's the only safe match key.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nahnu_Video_Sync {

	/** Post meta keys. Centralized here so no other class hardcodes a string key. */
	const META_GUID               = '_nahnu_video_guid';
	const META_DURATION           = '_nahnu_video_duration';
	const META_THUMB_URL          = '_nahnu_video_thumbnail_url';
	const META_THUMBNAIL_FILENAME = '_nahnu_video_thumbnail_filename';
	const META_VIEWS              = '_nahnu_video_views';
	const META_STATUS             = '_nahnu_video_bunny_status'; // Bunny's own encoding status (e.g. "finished").

	/** Cron hook name. */
	const CRON_HOOK = 'nahnu_video_cron_sync';

	/** Maps the auto_sync setting value to a WP-Cron recurrence key. */
	const SCHEDULE_MAP = array(
		'15min'  => 'nahnu_video_15min',
		'hourly' => 'hourly',
		'daily'  => 'daily',
	);

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'register_cron_interval' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_scheduled_sync' ) );
		add_action( 'wp_ajax_nahnu_video_sync_now', array( __CLASS__, 'ajax_sync_now' ) );

		// Keep the cron schedule in sync with the saved setting on every
		// load rather than only when settings are saved, cheap check
		// (wp_next_scheduled is a single option read) and self-healing if
		// a schedule ever gets cleared by a host or another plugin.
		add_action( 'init', array( __CLASS__, 'maybe_reschedule_cron' ) );
	}

	/**
	 * Registers a "every 15 minutes" recurrence. WP-Cron only ships
	 * with hourly/twicedaily/daily out of the box.
	 *
	 * @param array $schedules
	 * @return array
	 */
	public static function register_cron_interval( $schedules ) {
		$schedules['nahnu_video_15min'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 15 Minutes', 'nahnu-video-for-bunny-stream-bunny-net' ),
		);
		return $schedules;
	}

	/**
	 * Ensures exactly one cron schedule is active, matching the current
	 * auto_sync setting, clears any existing schedule first so changing
	 * the interval in Settings (Phase 3) doesn't leave a stale duplicate
	 * event running alongside the new one.
	 */
	public static function maybe_reschedule_cron() {
		$desired = Nahnu_Video_Settings::get( 'auto_sync', 'off' );
		$current = wp_next_scheduled( self::CRON_HOOK );

		if ( 'off' === $desired ) {
			if ( $current ) {
				wp_unschedule_event( $current, self::CRON_HOOK );
			}
			return;
		}

		if ( ! isset( self::SCHEDULE_MAP[ $desired ] ) ) {
			return; // Unknown value, fail safe by doing nothing.
		}

		$recurrence = self::SCHEDULE_MAP[ $desired ];

		// Already scheduled at the right cadence. Nothing to do. Comparing
		// against get_event() avoids unscheduling/rescheduling every single
		// page load, which would reset the timer and effectively delay
		// sync forever on a busy site.
		$event = $current ? wp_get_scheduled_event( self::CRON_HOOK ) : false;
		if ( $event && $event->schedule === $recurrence ) {
			return;
		}

		if ( $current ) {
			wp_unschedule_event( $current, self::CRON_HOOK );
		}
		wp_schedule_event( time(), $recurrence, self::CRON_HOOK );
	}

	/**
	 * Cron callback, thin wrapper so the cron hook and the AJAX handler
	 * both funnel through run_sync(), just with different $manual flags
	 * for logging/response purposes.
	 */
	public static function run_scheduled_sync() {
		self::run_sync( false );
	}

	/**
	 * AJAX handler for the "Sync Now" button (Phase 3 wires the button
	 * up; this handler works standalone via wp-admin/admin-ajax.php
	 * regardless of which screen calls it).
	 */
	public static function ajax_sync_now() {
		check_ajax_referer( 'nahnu_video_sync', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'nahnu-video-for-bunny-stream-bunny-net' ) ), 403 );
		}

		$result = self::run_sync( true );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( $result );
	}

	/**
	 * The actual sync: paginates through every video in the Bunny
	 * library and upserts each into the CPT.
	 *
	 * @param bool $manual Whether this run was user-triggered (affects only
	 *                      the response payload, not the sync behavior).
	 * @return array{created: int, updated: int, total: int}|WP_Error
	 */
	public static function run_sync( $manual = false ) {
		$api = new Nahnu_Video_Bunny_API();

		$created = 0;
		$updated = 0;
		$page    = 1;
		$per_page = 100;

		// Built once per sync run rather than looked up per video: without
		// this, upsert_video() would run one individual meta_value query
		// per Bunny video just to check whether it already exists.
		// For a library of hundreds of videos, that's hundreds of queries
		// on every single sync (including every scheduled cron tick).
		// One bulk query here, then in-memory lookups, regardless of
		// library size.
		$guid_map = self::build_guid_map();

		do {
			$response = $api->list_videos(
				array(
					'page'         => $page,
					'itemsPerPage' => $per_page,
				)
			);

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$items = isset( $response['items'] ) && is_array( $response['items'] ) ? $response['items'] : array();

			foreach ( $items as $bunny_video ) {
				$was_created = self::upsert_video( $bunny_video, $guid_map );
				$was_created ? $created++ : $updated++;
			}

			$total_items = isset( $response['totalItems'] ) ? (int) $response['totalItems'] : count( $items );
			$page++;
		} while ( ( $page - 1 ) * $per_page < $total_items && ! empty( $items ) );

		Nahnu_Video_Settings::update(
			array(
				'last_synced' => current_time( 'mysql' ),
			)
		);

		$result = array(
			'created' => $created,
			'updated' => $updated,
			'total'   => $created + $updated,
			'manual'  => $manual,
		);

		/**
		 * Fires after a full sync run completes (manual "Sync Now" or the
		 * scheduled cron), the hook point for post-sync side effects
		 * across the whole batch, e.g. sending a summary notification.
		 *
		 * @param array $result {created, updated, total, manual}
		 */
		do_action( 'nahnu_video_sync_completed', $result );

		return $result;
	}

	/**
	 * Builds a guid => post_id map for every already-synced video in one
	 * pass: one query to get all the IDs, one bulk query to prime their
	 * meta cache, then in-memory reads, instead of one fresh database
	 * query per video during the sync loop. See run_sync().
	 *
	 * @return array<string,int>
	 */
	private static function build_guid_map() {
		$post_ids = get_posts(
			array(
				'post_type'      => Nahnu_Video_Post_Type::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);

		if ( empty( $post_ids ) ) {
			return array();
		}

		// One query loads the GUID meta (and everything else) for every
		// post in $post_ids at once; the get_post_meta() calls below then
		// read from that primed cache instead of hitting the database.
		update_postmeta_cache( $post_ids );

		$map = array();
		foreach ( $post_ids as $post_id ) {
			$guid = get_post_meta( $post_id, self::META_GUID, true );
			if ( $guid ) {
				$map[ $guid ] = $post_id;
			}
		}

		return $map;
	}

	/**
	 * Create or update a single nahnu_video post from a Bunny API video
	 * object. Matching is done purely on the GUID meta value, never on
	 * title, so renaming a video in Bunny updates the existing post
	 * instead of creating a duplicate.
	 *
	 * @param array          $bunny_video Raw video object from Bunny's API.
	 * @param array<string,int> $guid_map GUID => post_id map from build_guid_map(), so this
	 *                                     doesn't have to run its own lookup query per video.
	 * @return bool True if a new post was created, false if an existing one was updated.
	 */
	private static function upsert_video( array $bunny_video, array $guid_map = array() ) {
		$guid = isset( $bunny_video['guid'] ) ? sanitize_text_field( $bunny_video['guid'] ) : '';

		if ( empty( $guid ) ) {
			return false; // Malformed entry from the API, skip rather than create a junk post.
		}

		// $guid_map is authoritative (built from every existing post),
		// if $guid isn't a key in it, the video genuinely doesn't exist
		// yet. No fallback query needed (or wanted: on a first sync with
		// many new videos, falling back to a live lookup per video would
		// undo most of the point of building the map).
		$existing_id = $guid_map[ $guid ] ?? 0;
		$title       = isset( $bunny_video['title'] ) ? sanitize_text_field( $bunny_video['title'] ) : __( '(untitled video)', 'nahnu-video-for-bunny-stream-bunny-net' );

		$is_new = empty( $existing_id );

		$post_args = array(
			'ID'          => $is_new ? 0 : $existing_id,
			'post_type'   => Nahnu_Video_Post_Type::POST_TYPE,
			'post_title'  => $title,
			// Only decide status for brand-new imports. An existing post's
			// status (e.g. one an editor manually set to draft, or already
			// published) is left alone on update, a sync should never
			// silently re-publish something someone intentionally unpublished.
			'post_status' => $is_new ? 'publish' : get_post_status( $existing_id ),
		);

		$post_id = wp_insert_post( $post_args, true );

		if ( is_wp_error( $post_id ) ) {
			return false;
		}

		update_post_meta( $post_id, self::META_GUID, $guid );
		update_post_meta( $post_id, self::META_DURATION, isset( $bunny_video['length'] ) ? (int) $bunny_video['length'] : 0 );
		update_post_meta( $post_id, self::META_VIEWS, isset( $bunny_video['views'] ) ? (int) $bunny_video['views'] : 0 );
		update_post_meta( $post_id, self::META_STATUS, isset( $bunny_video['status'] ) ? sanitize_text_field( $bunny_video['status'] ) : '' );

		// Bunny only uses "thumbnail.jpg" for the auto-generated
		// default cover photo. The moment someone picks a different
		// one (dashboard or the Set Thumbnail API), Bunny assigns it
		// its own filename here, so a hardcoded "thumbnail.jpg" guess
		// would 404 for exactly the videos where someone customized
		// this. See Nahnu_Video_Bunny_API::get_cdn_urls().
		$thumbnail_filename = isset( $bunny_video['thumbnailFileName'] ) && $bunny_video['thumbnailFileName']
			? sanitize_file_name( $bunny_video['thumbnailFileName'] )
			: 'thumbnail.jpg';
		update_post_meta( $post_id, self::META_THUMBNAIL_FILENAME, $thumbnail_filename );

		$api  = new Nahnu_Video_Bunny_API();
		$urls = $api->get_cdn_urls( $guid, $thumbnail_filename );
		update_post_meta( $post_id, self::META_THUMB_URL, esc_url_raw( $urls['thumbnail'] ) );

		/**
		 * Fires after one video has been created or updated from a sync
		 * run, the hook point for another plugin to react to a video
		 * appearing/changing (e.g. auto-tag based on the Bunny title,
		 * notify someone, mirror it into another system).
		 *
		 * @param int   $post_id     The nahnu_video post ID.
		 * @param array $bunny_video Raw video object from Bunny's API.
		 * @param bool  $is_new      True if this was a brand-new import, false if an existing video was updated.
		 */
		do_action( 'nahnu_video_synced', $post_id, $bunny_video, $is_new );

		return $is_new;
	}

}
