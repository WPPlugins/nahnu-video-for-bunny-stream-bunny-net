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
	const META_CAPTIONS           = '_nahnu_video_captions';      // JSON list of {srclang, label} from Bunny, for the Nahnu Player's <track>s.
	const META_SOURCE             = '_nahnu_video_source';        // Who imported it via the integration API, e.g. "wp-media-cloud".
	const META_ATTACHMENT_ID      = '_nahnu_video_attachment_id'; // Media Library attachment the video came from, if any.
	const META_UPLOADED           = '_nahnu_video_uploaded_at';   // When the video was uploaded to Bunny (keeps statistics requests small).

	/** Transient that stops two full syncs from running at the same time. */
	const LOCK_KEY = 'nahnu_video_sync_lock';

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

		// Keep the cron schedule in step with the saved setting. Only
		// checked on admin and cron requests: visitors' page views never
		// pay for it, and it still self-heals if a schedule gets cleared.
		if ( is_admin() || wp_doing_cron() ) {
			add_action( 'init', array( __CLASS__, 'maybe_reschedule_cron' ) );
		}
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
	 * library and upserts each into the CPT. After a complete, error-free
	 * pass it also moves posts whose GUID is no longer in the library to
	 * the Trash (see trash_missing()).
	 *
	 * @param bool $manual Whether this run was user-triggered (affects only
	 *                      the response payload, not the sync behavior).
	 * @return array{created: int, updated: int, skipped: int, removed: int, total: int, manual: bool}|WP_Error
	 */
	public static function run_sync( $manual = false ) {
		$api = new Nahnu_Video_Bunny_API();

		// Nothing to talk to: stop before loading every video from the database.
		if ( ! $api->has_credentials() ) {
			return new WP_Error( 'nahnu_video_missing_credentials', __( 'Bunny Library ID or API key is not set.', 'nahnu-video-for-bunny-stream-bunny-net' ) );
		}

		// One sync at a time. A slow run (big library, slow API) must not
		// be joined by the next cron tick or a second click on Sync Now.
		if ( get_transient( self::LOCK_KEY ) ) {
			return new WP_Error( 'nahnu_video_sync_running', __( 'A sync is already running. Please wait for it to finish.', 'nahnu-video-for-bunny-stream-bunny-net' ) );
		}
		set_transient( self::LOCK_KEY, time(), 10 * MINUTE_IN_SECONDS );

		try {
			return self::do_sync( $api, $manual );
		} finally {
			delete_transient( self::LOCK_KEY );
		}
	}

	/**
	 * The sync itself. See run_sync(), which guards it.
	 *
	 * @param Nahnu_Video_Bunny_API $api
	 * @param bool                  $manual
	 * @return array|WP_Error
	 */
	private static function do_sync( $api, $manual ) {
		$created  = 0;
		$updated  = 0;
		$changed  = 0;
		$skipped  = 0;
		$page     = 1;
		$per_page = 100;
		$seen     = array();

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
				// Bail before trash_missing() ever runs: a half-finished
				// listing must never be mistaken for "these videos are gone".
				return $response;
			}

			$items = isset( $response['items'] ) && is_array( $response['items'] ) ? $response['items'] : array();

			foreach ( $items as $bunny_video ) {
				if ( ! empty( $bunny_video['guid'] ) ) {
					$seen[ sanitize_text_field( $bunny_video['guid'] ) ] = true;
				}

				$result = self::upsert_video( $bunny_video, $guid_map );

				if ( is_wp_error( $result ) ) {
					$skipped++;
				} elseif ( $result['is_new'] ) {
					$created++;
				} else {
					$updated++;
					if ( ! empty( $result['changed'] ) ) {
						$changed++;
					}
				}
			}

			$total_items = isset( $response['totalItems'] ) ? (int) $response['totalItems'] : count( $items );
			$page_count  = count( $items );
			$page++;

			// A page of up to 100 raw video objects: let it go before fetching the next.
			unset( $response, $items );
		} while ( ( $page - 1 ) * $per_page < $total_items && $page_count > 0 );

		$removed = self::trash_missing( $guid_map, $seen );

		Nahnu_Video_Settings::update(
			array(
				'last_synced' => current_time( 'mysql' ),
			)
		);

		$result = array(
			'created' => $created,
			'updated' => $updated,
			'skipped' => $skipped,
			'removed' => $removed,
			'changed' => $changed, // How many existing videos really had something new.
			'total'   => $created + $updated,
			'manual'  => $manual,
		);

		/**
		 * Fires after a full sync run completes (manual "Sync Now" or the
		 * scheduled cron), the hook point for post-sync side effects
		 * across the whole batch, e.g. sending a summary notification.
		 *
		 * @param array $result {created, updated, skipped, removed, total, manual}
		 */
		do_action( 'nahnu_video_sync_completed', $result );

		return $result;
	}

	/**
	 * Moves posts whose Bunny GUID did not appear anywhere in a complete
	 * library listing to the Trash (never a permanent delete, so anything
	 * caught by mistake is one click to restore).
	 *
	 * Safety rails: it only runs after every page was fetched without an
	 * error (run_sync() returns early otherwise), and it does nothing at
	 * all when the listing came back completely empty, since "Bunny
	 * returned zero videos" is far more likely to be a wrong library ID
	 * or a temporary API problem than a library that was really emptied.
	 *
	 * @param array<string,int>  $guid_map Every existing GUID => post ID.
	 * @param array<string,bool> $seen     Every GUID present in this listing.
	 * @return int Number of posts moved to the Trash.
	 */
	private static function trash_missing( array $guid_map, array $seen ) {
		if ( empty( $seen ) || empty( $guid_map ) ) {
			return 0;
		}

		/**
		 * Whether a full sync should move videos that no longer exist in
		 * Bunny to the Trash. Return false to keep them instead.
		 *
		 * @param bool $enabled Default true.
		 */
		if ( ! apply_filters( 'nahnu_video_remove_missing_on_sync', true ) ) {
			return 0;
		}

		$removed = 0;
		foreach ( $guid_map as $guid => $post_id ) {
			if ( isset( $seen[ $guid ] ) || 'trash' === get_post_status( $post_id ) ) {
				continue;
			}
			if ( self::trash_post( (int) $post_id, (string) $guid, 'sync' ) ) {
				$removed++;
			}
		}

		return $removed;
	}

	/**
	 * Trashes one nahnu_video post and fires nahnu_video_removed. Shared
	 * by the full-sync cleanup above and Nahnu_Video_Integration::remove(),
	 * so both paths behave identically. Never touches the video in Bunny.
	 *
	 * @param int    $post_id
	 * @param string $guid
	 * @param string $context 'sync' or 'remove'.
	 * @return bool True if the post was moved to the Trash.
	 */
	public static function trash_post( $post_id, $guid, $context = 'remove' ) {
		if ( ! $post_id || Nahnu_Video_Post_Type::POST_TYPE !== get_post_type( $post_id ) ) {
			return false;
		}

		if ( ! wp_trash_post( $post_id ) ) {
			return false;
		}
		Nahnu_Video_Data::flush_guid_cache();

		/**
		 * Fires after a video post was moved to the Trash because its
		 * video is gone from Bunny (or another plugin said so). The
		 * video in Bunny itself is never touched by this plugin.
		 *
		 * @param int    $post_id
		 * @param string $guid
		 * @param string $context 'sync' (missing from a full sync) or 'remove' (nahnu_video_remove()).
		 */
		do_action( 'nahnu_video_removed', $post_id, $guid, $context );

		return true;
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
	 * Public so the integration API (nahnu_video_import() and friends)
	 * runs exactly the same code path as a full sync.
	 *
	 * @param array             $bunny_video Raw video object from Bunny's API.
	 * @param array<string,int> $guid_map    GUID => post_id map from build_guid_map(). Pass null
	 *                                        (single-video imports) to look the GUID up directly.
	 * @param array             $args {
	 *     Optional. Extra context, used by the integration API.
	 *
	 *     @type string $source        Who imported it, e.g. 'wp-media-cloud'. Stored as post meta.
	 *     @type int    $attachment_id Media Library attachment the video came from. Stored as post meta.
	 *     @type string $context       'sync' (default), 'import' or 'refresh'.
	 * }
	 * @return array{post_id: int, is_new: bool, changed: bool}|WP_Error
	 */
	public static function upsert_video( array $bunny_video, $guid_map = null, array $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'source'        => '',
				'attachment_id' => 0,
				'context'       => 'sync',
			)
		);

		$guid = isset( $bunny_video['guid'] ) ? sanitize_text_field( $bunny_video['guid'] ) : '';

		if ( empty( $guid ) ) {
			// Malformed entry from the API, skip rather than create a junk post.
			return new WP_Error( 'nahnu_video_missing_guid', __( 'Bunny returned a video without a GUID.', 'nahnu-video-for-bunny-stream-bunny-net' ) );
		}

		// During a full sync $guid_map is authoritative (built from every
		// existing post): if $guid isn't a key in it, the video genuinely
		// doesn't exist yet. Single-video calls pass null and do one
		// direct lookup instead.
		if ( is_array( $guid_map ) ) {
			$existing_id = $guid_map[ $guid ] ?? 0;
		} else {
			$existing_id = Nahnu_Video_Data::get_post_by_guid( $guid );
		}

		/**
		 * Whether a video should be imported/updated at all. Return false
		 * to skip it, e.g. to leave out videos from one Bunny collection,
		 * or to wait until encoding has finished.
		 *
		 * @param bool  $should      Default true.
		 * @param array $bunny_video Raw video object from Bunny's API.
		 * @param int   $existing_id Existing post ID, 0 if this would be a new import.
		 * @param array $args        Import context (source, attachment_id, context).
		 */
		if ( ! apply_filters( 'nahnu_video_should_import', true, $bunny_video, (int) $existing_id, $args ) ) {
			return new WP_Error( 'nahnu_video_import_skipped', __( 'Import skipped by the nahnu_video_should_import filter.', 'nahnu-video-for-bunny-stream-bunny-net' ) );
		}

		$title  = isset( $bunny_video['title'] ) && '' !== $bunny_video['title'] ? sanitize_text_field( $bunny_video['title'] ) : __( '(untitled video)', 'nahnu-video-for-bunny-stream-bunny-net' );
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

		/**
		 * Filters the post data right before the video post is created or
		 * updated, e.g. to use a Media Library attachment's title and
		 * description instead of Bunny's raw file name.
		 *
		 * ID and post_type are always restored afterwards, so this filter
		 * can't accidentally point the write at a different post.
		 *
		 * @param array $post_args   Arguments for wp_insert_post().
		 * @param array $bunny_video Raw video object from Bunny's API.
		 * @param bool  $is_new      True for a brand-new import.
		 * @param array $args        Import context (source, attachment_id, context).
		 */
		$post_args = (array) apply_filters( 'nahnu_video_insert_post_args', $post_args, $bunny_video, $is_new, $args );

		$post_args['ID']        = $is_new ? 0 : $existing_id;
		$post_args['post_type'] = Nahnu_Video_Post_Type::POST_TYPE;

		// Only write the post when something about it is different.
		// Saving a post is the most expensive thing a sync does (it runs
		// every save_post hook on the site: SEO plugins, cache purges,
		// search indexes), and on a scheduled sync almost every video is
		// exactly as it was last time.
		$changed = $is_new || self::post_needs_write( (int) $existing_id, $post_args );

		if ( $changed ) {
			$post_id = wp_insert_post( $post_args, true );

			if ( is_wp_error( $post_id ) ) {
				return $post_id;
			}
			Nahnu_Video_Data::flush_guid_cache();
		} else {
			$post_id = (int) $existing_id;
		}

		$meta_changed = false;

		$meta_changed = self::set_meta( $post_id, self::META_GUID, $guid ) || $meta_changed;
		$meta_changed = self::set_meta( $post_id, self::META_DURATION, isset( $bunny_video['length'] ) ? (int) $bunny_video['length'] : 0 ) || $meta_changed;
		$meta_changed = self::set_meta( $post_id, self::META_VIEWS, isset( $bunny_video['views'] ) ? (int) $bunny_video['views'] : 0 ) || $meta_changed;
		$meta_changed = self::set_meta( $post_id, self::META_STATUS, isset( $bunny_video['status'] ) ? sanitize_text_field( (string) $bunny_video['status'] ) : '' ) || $meta_changed;

		if ( ! empty( $bunny_video['dateUploaded'] ) ) {
			$meta_changed = self::set_meta( $post_id, self::META_UPLOADED, sanitize_text_field( (string) $bunny_video['dateUploaded'] ) ) || $meta_changed;
		}

		$captions = array();
		if ( ! empty( $bunny_video['captions'] ) && is_array( $bunny_video['captions'] ) ) {
			foreach ( $bunny_video['captions'] as $caption ) {
				$srclang = isset( $caption['srclang'] ) ? sanitize_key( str_replace( '_', '-', (string) $caption['srclang'] ) ) : '';
				if ( '' === $srclang ) {
					continue;
				}
				$captions[] = array(
					'srclang' => $srclang,
					'label'   => isset( $caption['label'] ) ? sanitize_text_field( (string) $caption['label'] ) : strtoupper( $srclang ),
				);
			}
		}
		$meta_changed = self::set_meta( $post_id, self::META_CAPTIONS, wp_json_encode( $captions ) ) || $meta_changed;

		// Only written when a caller says where the video came from, so a
		// plain sync never wipes the source another plugin recorded.
		if ( '' !== $args['source'] ) {
			$meta_changed = self::set_meta( $post_id, self::META_SOURCE, sanitize_key( $args['source'] ) ) || $meta_changed;
		}
		if ( $args['attachment_id'] ) {
			$meta_changed = self::set_meta( $post_id, self::META_ATTACHMENT_ID, absint( $args['attachment_id'] ) ) || $meta_changed;
		}

		// Bunny only uses "thumbnail.jpg" for the auto-generated
		// default cover photo. The moment someone picks a different
		// one (dashboard or the Set Thumbnail API), Bunny assigns it
		// its own filename here, so a hardcoded "thumbnail.jpg" guess
		// would 404 for exactly the videos where someone customized
		// this. See Nahnu_Video_Bunny_API::get_cdn_urls().
		$thumbnail_filename = isset( $bunny_video['thumbnailFileName'] ) && $bunny_video['thumbnailFileName']
			? sanitize_file_name( $bunny_video['thumbnailFileName'] )
			: 'thumbnail.jpg';
		$previous_thumbnail_filename = get_post_meta( $post_id, self::META_THUMBNAIL_FILENAME, true );
		if ( $previous_thumbnail_filename && $previous_thumbnail_filename !== $thumbnail_filename ) {
			Nahnu_Video_Thumbnail_Cache::forget( $guid ); // New cover photo in Bunny: drop the editor's cached copy.
		}
		$meta_changed = self::set_meta( $post_id, self::META_THUMBNAIL_FILENAME, $thumbnail_filename ) || $meta_changed;

		// Stored UNSIGNED on purpose. A signed URL carries an expiry, so
		// storing one means every place that reads this meta (the block
		// editor's video picker, the REST meta) breaks a day after the
		// last sync on token-protected Pull Zones. Anything that shows
		// this thumbnail signs it at display time instead.
		$api  = new Nahnu_Video_Bunny_API();
		$urls = $api->get_cdn_urls( $guid, $thumbnail_filename, false );
		$meta_changed = self::set_meta( $post_id, self::META_THUMB_URL, esc_url_raw( $urls['thumbnail'] ) ) || $meta_changed;

		$changed         = $changed || $meta_changed;
		$args['changed'] = $changed;

		/**
		 * Fires after one video has been created or updated, by a full
		 * sync, nahnu_video_import() or nahnu_video_refresh(). The hook
		 * point for another plugin to react to a video appearing or
		 * changing (auto-tag it, notify someone, mirror it elsewhere).
		 *
		 * @param int   $post_id     The nahnu_video post ID.
		 * @param array $bunny_video Raw video object from Bunny's API.
		 * @param bool  $is_new      True if this was a brand-new import, false if an existing video was updated.
		 * @param array $args        Import context: source, attachment_id, context ('sync', 'import' or 'refresh'),
		 *                           and changed (bool): false when the video was exactly as it was last time,
		 *                           so a listener with heavy work can skip it.
		 */
		do_action( 'nahnu_video_synced', $post_id, $bunny_video, $is_new, $args );

		return array(
			'post_id' => (int) $post_id,
			'is_new'  => $is_new,
			'changed' => $changed,
		);
	}

	/**
	 * Whether saving $post_args would change anything about an existing post.
	 *
	 * @param int   $existing_id
	 * @param array $post_args Arguments meant for wp_insert_post().
	 * @return bool
	 */
	private static function post_needs_write( $existing_id, array $post_args ) {
		$existing = get_post( $existing_id );
		if ( ! $existing ) {
			return true;
		}

		foreach ( $post_args as $key => $value ) {
			if ( 'ID' === $key || 'post_type' === $key ) {
				continue;
			}
			// Anything that isn't a plain post field (meta_input, tax_input,
			// something a filter added): save, to be safe.
			if ( ! is_scalar( $value ) || ! property_exists( $existing, $key ) ) {
				return true;
			}
			$old = (string) $existing->$key;
			$new = (string) $value;
			if ( 'post_title' === $key ) {
				// WordPress may store "A & B" as "A &amp; B"; those are the same title.
				$old = html_entity_decode( $old, ENT_QUOTES, 'UTF-8' );
				$new = html_entity_decode( $new, ENT_QUOTES, 'UTF-8' );
			}
			if ( $old !== $new ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Writes one post meta value only when it is different from what is
	 * stored. update_post_meta() compares strictly, so an integer was
	 * never equal to the string the database gives back and got rewritten
	 * on every sync; values are stored as strings here so "no change"
	 * really costs no query.
	 *
	 * @param int    $post_id
	 * @param string $key
	 * @param mixed  $value Scalar.
	 * @return bool True if the stored value changed.
	 */
	private static function set_meta( $post_id, $key, $value ) {
		$value = (string) $value;

		if ( metadata_exists( 'post', $post_id, $key ) && get_post_meta( $post_id, $key, true ) === $value ) {
			return false;
		}

		// wp_slash(): update_post_meta() strips slashes, which used to break
		// JSON values containing escaped characters (e.g. caption labels with accents).
		update_post_meta( $post_id, $key, wp_slash( $value ) );
		return true;
	}

}
