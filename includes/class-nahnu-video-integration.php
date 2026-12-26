<?php
/**
 * Integration API: lets other plugins (an offload plugin that uploads
 * Media Library videos to Bunny Stream, for example) tell Nahnu Video
 * about one specific video, instead of waiting for the next full sync.
 *
 * Everything here is keyed on the Bunny video GUID alone. The calling
 * plugin never needs to know any of this plugin's class names: it can
 * fire a plain action (do_action( 'nahnu_video_import_guid', $guid ))
 * that is simply ignored when Nahnu Video isn't active, or call the
 * public functions in nahnu-video-functions.php when it wants a result.
 *
 * The lifecycle this covers:
 *
 *   1. Upload finished   -> nahnu_video_import_guid / nahnu_video_import()
 *   2. Bunny encoding    -> automatic retries, plus the Bunny webhook,
 *                           refresh the post until encoding finishes
 *   3. Video changed     -> nahnu_video_refresh_guid / nahnu_video_refresh()
 *   4. Video deleted     -> nahnu_video_remove_guid / nahnu_video_remove()
 *
 * Nothing in this class ever deletes or changes a video in Bunny itself.
 * Data always comes from Bunny's own API using this plugin's API key,
 * never from what a caller or webhook payload claims, so a caller can
 * only ever say "go look at this GUID", not inject video data.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nahnu_Video_Integration {

	/**
	 * Version of the integration API (the hooks and functions documented
	 * on the Usage page), separate from the plugin version. Bumped only
	 * when this public surface changes.
	 */
	const API_VERSION = '1.0';

	/** WP-Cron hook for the "still encoding, check again later" retries. */
	const RETRY_HOOK = 'nahnu_video_refresh_retry';

	/** Option holding the secret key that authenticates Bunny webhooks. */
	const WEBHOOK_SECRET_OPTION = 'nahnu_video_webhook_secret';

	/** REST namespace and route for the Bunny webhook. */
	const REST_NAMESPACE = 'nahnu-video/v1';
	const WEBHOOK_ROUTE  = '/bunny-webhook';

	public static function init() {
		// Fire-and-forget actions for other plugins.
		add_action( 'nahnu_video_import_guid', array( __CLASS__, 'action_import' ), 10, 2 );
		add_action( 'nahnu_video_refresh_guid', array( __CLASS__, 'action_refresh' ), 10, 2 );
		add_action( 'nahnu_video_remove_guid', array( __CLASS__, 'action_remove' ), 10, 2 );

		// "Still encoding" retries.
		add_action( self::RETRY_HOOK, array( __CLASS__, 'run_retry' ), 10, 2 );

		// Bunny Stream webhook endpoint.
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest_routes' ) );

		// Tell other plugins when a video post is permanently deleted.
		add_action( 'before_delete_post', array( __CLASS__, 'on_before_delete_post' ), 10, 2 );
	}

	/* =========================================================
	 * Action wrappers. Same as the functions, minus the return value.
	 * ========================================================= */

	/**
	 * @param mixed $guid
	 * @param mixed $args
	 */
	public static function action_import( $guid, $args = array() ) {
		self::import( (string) $guid, is_array( $args ) ? $args : array() );
	}

	/**
	 * @param mixed $guid
	 * @param mixed $args
	 */
	public static function action_refresh( $guid, $args = array() ) {
		self::refresh( (string) $guid, is_array( $args ) ? $args : array() );
	}

	/**
	 * @param mixed $guid
	 * @param mixed $args
	 */
	public static function action_remove( $guid, $args = array() ) {
		self::remove( (string) $guid, is_array( $args ) ? $args : array() );
	}

	/* =========================================================
	 * Core operations
	 * ========================================================= */

	/**
	 * Imports one video by GUID: fetches it from Bunny and creates its
	 * nahnu_video post, or updates the post if it already exists. Runs the
	 * exact same code a full sync does, so every sync hook and filter
	 * applies here too.
	 *
	 * @param string $guid Bunny video GUID.
	 * @param array  $args {
	 *     Optional.
	 *
	 *     @type string $library_id    The Bunny library the caller uploaded to. When set and it
	 *                                 isn't this plugin's library, nothing happens (WP_Error).
	 *     @type string $source        Who is importing, e.g. 'wp-media-cloud'. Saved on the post.
	 *     @type int    $attachment_id Media Library attachment the video came from. Saved on the post.
	 * }
	 * @return int|WP_Error The nahnu_video post ID.
	 */
	public static function import( $guid, array $args = array() ) {
		$args['context'] = 'import';
		return self::fetch_and_upsert( $guid, $args, true );
	}

	/**
	 * Re-pulls one already-imported video's data from Bunny (title,
	 * duration, thumbnail, encoding status, views). Use it when you know
	 * something changed, or once encoding has finished.
	 *
	 * @param string $guid
	 * @param array  $args {
	 *     Optional. Same keys as import(), plus:
	 *
	 *     @type bool $import_if_missing Import the video if it has no post yet. Default false.
	 * }
	 * @return int|WP_Error The nahnu_video post ID.
	 */
	public static function refresh( $guid, array $args = array() ) {
		$args['context'] = 'refresh';
		return self::fetch_and_upsert( $guid, $args, ! empty( $args['import_if_missing'] ) );
	}

	/**
	 * Moves one video's post to the Trash, for when its video was deleted
	 * from Bunny. Never deletes anything in Bunny itself. Calling this for
	 * a GUID that has no post is not an error; there is simply nothing to do.
	 *
	 * @param string $guid
	 * @param array  $args {
	 *     Optional.
	 *
	 *     @type string $library_id Same safety check as import().
	 * }
	 * @return bool|WP_Error True if a post was trashed, false if there was none.
	 */
	public static function remove( $guid, array $args = array() ) {
		$guid = self::clean_guid( $guid );
		if ( '' === $guid ) {
			return self::error( 'nahnu_video_invalid_guid', __( 'That is not a valid Bunny video GUID.', 'nahnu-video-for-bunny-stream-bunny-net' ) );
		}

		$library_check = self::check_library( $args );
		if ( is_wp_error( $library_check ) ) {
			return $library_check;
		}

		$post_id = self::get_post_id( $guid );
		if ( ! $post_id ) {
			return false;
		}

		return Nahnu_Video_Sync::trash_post( $post_id, $guid, 'remove' );
	}

	/**
	 * The nahnu_video post ID for a GUID, or 0 if it hasn't been imported.
	 * Trashed posts count as "not imported".
	 *
	 * @param string $guid
	 * @return int
	 */
	public static function get_post_id( $guid ) {
		$guid = self::clean_guid( $guid );
		if ( '' === $guid ) {
			return 0;
		}

		$post_id = Nahnu_Video_Data::get_post_by_guid( $guid );

		return ( $post_id && 'trash' !== get_post_status( $post_id ) ) ? (int) $post_id : 0;
	}

	/**
	 * The Bunny GUID stored on a nahnu_video post, or '' if none.
	 *
	 * @param int $post_id
	 * @return string
	 */
	public static function get_guid( $post_id ) {
		$post_id = absint( $post_id );
		if ( ! $post_id || Nahnu_Video_Post_Type::POST_TYPE !== get_post_type( $post_id ) ) {
			return '';
		}
		return (string) get_post_meta( $post_id, Nahnu_Video_Sync::META_GUID, true );
	}

	/**
	 * The nahnu_video post linked to a Media Library attachment (set by
	 * passing attachment_id to import()), or 0 if none.
	 *
	 * @param int $attachment_id
	 * @return int
	 */
	public static function get_post_id_by_attachment( $attachment_id ) {
		$attachment_id = absint( $attachment_id );
		if ( ! $attachment_id ) {
			return 0;
		}

		$query = new WP_Query(
			array(
				'post_type'      => Nahnu_Video_Post_Type::POST_TYPE,
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => Nahnu_Video_Sync::META_ATTACHMENT_ID,
				'meta_value'     => $attachment_id,
			)
		);

		return ! empty( $query->posts ) ? (int) $query->posts[0] : 0;
	}

	/**
	 * The Library ID this plugin is connected to (after the
	 * nahnu_video_bunny_credentials filter), so another plugin can
	 * confirm both point at the same library before sending GUIDs.
	 *
	 * @return string
	 */
	public static function library_id() {
		$credentials = Nahnu_Video_Bunny_API::credentials();
		return $credentials['library_id'];
	}

	/* =========================================================
	 * Shared fetch + upsert
	 * ========================================================= */

	/**
	 * @param string $guid
	 * @param array  $args
	 * @param bool   $allow_create Whether a missing post may be created.
	 * @return int|WP_Error
	 */
	private static function fetch_and_upsert( $guid, array $args, $allow_create ) {
		$guid = self::clean_guid( $guid );
		if ( '' === $guid ) {
			return self::error( 'nahnu_video_invalid_guid', __( 'That is not a valid Bunny video GUID.', 'nahnu-video-for-bunny-stream-bunny-net' ) );
		}

		$library_check = self::check_library( $args );
		if ( is_wp_error( $library_check ) ) {
			return $library_check;
		}

		$existing_id = Nahnu_Video_Data::get_post_by_guid( $guid );

		if ( ! $existing_id && ! $allow_create ) {
			return self::error( 'nahnu_video_not_imported', __( 'This video has not been imported into Nahnu Video yet.', 'nahnu-video-for-bunny-stream-bunny-net' ) );
		}

		// (get_post_by_guid() never returns trashed posts, the same rule a
		// full sync follows, so a trashed video imported again gets a fresh
		// post, exactly like it would on the next Sync Now.)

		// Two callers importing the same new GUID at the same moment (the
		// uploading plugin and Bunny's webhook, say) could otherwise both
		// see "no post yet" and create two. add_option() is atomic, so
		// only one of them gets the lock.
		$lock = null;
		if ( ! $existing_id ) {
			$lock = self::acquire_lock( $guid );
			if ( ! $lock ) {
				$existing_id = Nahnu_Video_Data::get_post_by_guid( $guid );
				if ( $existing_id ) {
					return (int) $existing_id;
				}
				return self::error( 'nahnu_video_busy', __( 'This video is being imported right now. Try again in a few seconds.', 'nahnu-video-for-bunny-stream-bunny-net' ) );
			}
		}

		$api         = new Nahnu_Video_Bunny_API();
		$bunny_video = $api->get_video( $guid );

		if ( is_wp_error( $bunny_video ) ) {
			self::release_lock( $lock );
			return $bunny_video;
		}

		// Bunny echoes the GUID back; insist on it rather than trusting
		// whatever the caller passed in as the identity of this post.
		if ( empty( $bunny_video['guid'] ) || strtolower( (string) $bunny_video['guid'] ) !== strtolower( $guid ) ) {
			self::release_lock( $lock );
			return self::error( 'nahnu_video_guid_mismatch', __( 'Bunny returned a different video than the one requested.', 'nahnu-video-for-bunny-stream-bunny-net' ) );
		}

		$result = Nahnu_Video_Sync::upsert_video( $bunny_video, null, $args );
		self::release_lock( $lock );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		self::maybe_schedule_retry( $guid, $bunny_video, isset( $args['attempt'] ) ? (int) $args['attempt'] : 0 );

		return $result['post_id'];
	}

	/**
	 * @param string $guid
	 * @return string|null Lock option name, or null if someone else holds it.
	 */
	private static function acquire_lock( $guid ) {
		$name = 'nahnu_video_lock_' . md5( strtolower( $guid ) );

		if ( add_option( $name, time(), '', 'no' ) ) {
			return $name;
		}

		// A lock older than a minute belongs to a request that died
		// half-way; take it over instead of being stuck forever.
		$since = (int) get_option( $name, 0 );
		if ( $since && ( time() - $since ) > MINUTE_IN_SECONDS ) {
			update_option( $name, time(), 'no' );
			return $name;
		}

		return null;
	}

	/**
	 * @param string|null $name
	 */
	private static function release_lock( $name ) {
		if ( $name ) {
			delete_option( $name );
		}
	}

	/**
	 * When the caller passes the library it uploaded to, refuse GUIDs
	 * from any other library. GUIDs from a different library would never
	 * resolve here anyway, so this turns a confusing "not found" later
	 * into a clear error now.
	 *
	 * @param array $args
	 * @return true|WP_Error
	 */
	private static function check_library( array $args ) {
		if ( empty( $args['library_id'] ) ) {
			return true;
		}

		$ours = self::library_id();
		if ( '' === $ours ) {
			return self::error( 'nahnu_video_missing_credentials', __( 'Bunny Library ID or API key is not set.', 'nahnu-video-for-bunny-stream-bunny-net' ) );
		}

		if ( (string) $args['library_id'] !== $ours ) {
			return self::error( 'nahnu_video_library_mismatch', __( 'That video belongs to a different Bunny library than the one Nahnu Video is connected to.', 'nahnu-video-for-bunny-stream-bunny-net' ) );
		}

		return true;
	}

	/**
	 * Bunny GUIDs are UUIDs. Anything else is rejected outright so a
	 * malformed value can't reach the API path or a meta query.
	 *
	 * @param mixed $guid
	 * @return string The trimmed GUID, or '' if it isn't one.
	 */
	private static function clean_guid( $guid ) {
		$guid = trim( (string) $guid );
		return preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $guid ) ? $guid : '';
	}

	/**
	 * @param string $code
	 * @param string $message
	 * @return WP_Error
	 */
	private static function error( $code, $message ) {
		return new WP_Error( $code, $message );
	}

	/* =========================================================
	 * "Still encoding" retries
	 * ========================================================= */

	/**
	 * Bunny's Get Video status values 0 to 3 (created, uploaded,
	 * processing, transcoding) mean encoding isn't done, so duration and
	 * thumbnail aren't final yet.
	 *
	 * @param array $bunny_video
	 * @return bool
	 */
	public static function is_still_encoding( array $bunny_video ) {
		if ( ! isset( $bunny_video['status'] ) || ! is_numeric( $bunny_video['status'] ) ) {
			return false;
		}
		return (int) $bunny_video['status'] <= 3;
	}

	/**
	 * Schedules one more refresh while a video is still encoding, backing
	 * off each time. The Bunny webhook (when set up) usually gets there
	 * first; these retries cover sites without it.
	 *
	 * @param string $guid
	 * @param array  $bunny_video
	 * @param int    $attempt Retries already made for this video.
	 */
	private static function maybe_schedule_retry( $guid, array $bunny_video, $attempt ) {
		if ( ! self::is_still_encoding( $bunny_video ) ) {
			return;
		}

		/**
		 * Delays in seconds between "is it done encoding yet?" checks.
		 * One entry per retry; once they run out, the next full sync or
		 * webhook picks it up instead. Return an empty array to disable.
		 *
		 * @param int[]  $delays Default: 1, 2, 5, 10, 15, 30 and 60 minutes.
		 * @param string $guid
		 */
		$delays = (array) apply_filters( 'nahnu_video_refresh_retry_delays', array( 60, 120, 300, 600, 900, 1800, 3600 ), $guid );

		if ( ! isset( $delays[ $attempt ] ) ) {
			return;
		}

		$hook_args = array( $guid, $attempt + 1 );
		if ( wp_next_scheduled( self::RETRY_HOOK, $hook_args ) ) {
			return;
		}

		wp_schedule_single_event( time() + max( 30, (int) $delays[ $attempt ] ), self::RETRY_HOOK, $hook_args );
	}

	/**
	 * Cron callback for one retry.
	 *
	 * @param string $guid
	 * @param int    $attempt
	 */
	public static function run_retry( $guid, $attempt = 1 ) {
		self::refresh(
			(string) $guid,
			array( 'attempt' => (int) $attempt )
		);
	}

	/**
	 * Removes every pending retry. Called on deactivation/uninstall.
	 */
	public static function clear_retries() {
		wp_unschedule_hook( self::RETRY_HOOK );
	}

	/* =========================================================
	 * Bunny Stream webhook
	 * ========================================================= */

	/**
	 * The secret that has to be in the webhook URL. Created on first use.
	 *
	 * @return string
	 */
	public static function webhook_secret() {
		$secret = (string) get_option( self::WEBHOOK_SECRET_OPTION, '' );

		if ( '' === $secret ) {
			$secret = wp_generate_password( 32, false, false );
			update_option( self::WEBHOOK_SECRET_OPTION, $secret, false );
		}

		return $secret;
	}

	/**
	 * Replaces the webhook secret, so an old webhook URL stops working.
	 *
	 * @return string The new secret.
	 */
	public static function regenerate_webhook_secret() {
		delete_option( self::WEBHOOK_SECRET_OPTION );
		return self::webhook_secret();
	}

	/**
	 * The full URL to paste into Bunny's Webhook URL field
	 * (Stream > your library > API).
	 *
	 * @return string
	 */
	public static function webhook_url() {
		return add_query_arg( 'key', rawurlencode( self::webhook_secret() ), rest_url( self::REST_NAMESPACE . self::WEBHOOK_ROUTE ) );
	}

	public static function register_rest_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			self::WEBHOOK_ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_webhook' ),
				'permission_callback' => array( __CLASS__, 'rest_webhook_permission' ),
			)
		);
	}

	/**
	 * Bunny can't send a WordPress login, so the webhook is authenticated
	 * by the secret key in its URL instead.
	 *
	 * @param WP_REST_Request $request
	 * @return true|WP_Error
	 */
	public static function rest_webhook_permission( $request ) {
		$given  = (string) $request->get_param( 'key' );
		$secret = (string) get_option( self::WEBHOOK_SECRET_OPTION, '' );

		if ( '' !== $secret && '' !== $given && hash_equals( $secret, $given ) ) {
			return true;
		}

		return new WP_Error( 'nahnu_video_webhook_forbidden', __( 'Invalid webhook key.', 'nahnu-video-for-bunny-stream-bunny-net' ), array( 'status' => 401 ) );
	}

	/**
	 * Handles a Bunny Stream webhook call. The payload is only used to
	 * learn which video changed: the video's actual data is re-fetched
	 * from Bunny's API, so a forged payload can't change anything here.
	 *
	 * Always answers 200 once authenticated, even when the call is
	 * ignored, so Bunny doesn't keep retrying things that will never work.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response
	 */
	public static function rest_webhook( $request ) {
		$payload = $request->get_json_params();
		if ( ! is_array( $payload ) ) {
			$payload = $request->get_params();
		}

		$library = isset( $payload['VideoLibraryId'] ) ? (string) $payload['VideoLibraryId'] : '';
		$guid    = isset( $payload['VideoGuid'] ) ? self::clean_guid( $payload['VideoGuid'] ) : '';
		$status  = isset( $payload['Status'] ) && is_numeric( $payload['Status'] ) ? (int) $payload['Status'] : null;

		if ( '' === $guid || '' === $library || $library !== self::library_id() ) {
			return new WP_REST_Response( array( 'ok' => true, 'action' => 'ignored' ), 200 );
		}

		/**
		 * Fires for every authenticated Bunny webhook call for this
		 * plugin's library, before Nahnu Video acts on it.
		 *
		 * @param string   $guid
		 * @param int|null $status  Bunny's webhook status code.
		 * @param array    $payload The raw payload. Informational only; don't trust its contents.
		 */
		do_action( 'nahnu_video_webhook_received', $guid, $status, $payload );

		$exists = (bool) self::get_post_id( $guid );

		/**
		 * Whether a webhook for a video that has no post yet should import
		 * it (e.g. something uploaded directly in the Bunny dashboard).
		 *
		 * @param bool   $import Default true.
		 * @param string $guid
		 */
		$may_import = (bool) apply_filters( 'nahnu_video_webhook_imports_new', true, $guid );

		if ( ! $exists && ! $may_import ) {
			return new WP_REST_Response( array( 'ok' => true, 'action' => 'ignored' ), 200 );
		}

		// Bunny sends a burst of webhooks while one video encodes (queued,
		// processing, every finished resolution, captions...). Each one
		// used to mean a call to Bunny's API and a post update. Now a video
		// that was refreshed a moment ago is refreshed once more shortly
		// after the burst, in the background, instead of once per webhook.
		// "Finished" (status 3) is always handled straight away.
		if ( $exists && 3 !== $status ) {
			/**
			 * Seconds during which repeat webhooks for the same video are
			 * collapsed into one delayed refresh. Return 0 to handle every
			 * webhook immediately.
			 *
			 * @param int    $seconds Default 20.
			 * @param string $guid
			 */
			$window = (int) apply_filters( 'nahnu_video_webhook_throttle_seconds', 20, $guid );
			if ( $window > 0 ) {
				$throttle_key = 'nahnu_video_wh_' . md5( strtolower( $guid ) );
				if ( get_transient( $throttle_key ) ) {
					$hook_args = array( $guid, 0 );
					if ( ! wp_next_scheduled( self::RETRY_HOOK, $hook_args ) ) {
						wp_schedule_single_event( time() + $window + 10, self::RETRY_HOOK, $hook_args );
					}
					return new WP_REST_Response( array( 'ok' => true, 'action' => 'queued' ), 200 );
				}
				set_transient( $throttle_key, 1, $window );
			}
		}

		$result = $exists
			? self::refresh( $guid, array( 'source' => '' ) )
			: self::import( $guid, array( 'source' => 'bunny-webhook' ) );

		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();

			// Bunny says the video no longer exists: treat that as a delete.
			if ( $exists && is_array( $data ) && isset( $data['status'] ) && 404 === (int) $data['status'] ) {
				self::remove( $guid );
				return new WP_REST_Response( array( 'ok' => true, 'action' => 'removed' ), 200 );
			}

			return new WP_REST_Response( array( 'ok' => false, 'action' => 'error', 'code' => $result->get_error_code() ), 200 );
		}

		return new WP_REST_Response(
			array(
				'ok'      => true,
				'action'  => $exists ? 'refreshed' : 'imported',
				'post_id' => (int) $result,
			),
			200
		);
	}

	/* =========================================================
	 * Delete notification
	 * ========================================================= */

	/**
	 * Fires nahnu_video_deleted just before a video post is permanently
	 * deleted, while its meta can still be read. Only notifies; this
	 * plugin never deletes the video in Bunny, so another plugin that
	 * listens and deletes things can't set off a delete loop with this one.
	 *
	 * @param int     $post_id
	 * @param WP_Post $post
	 */
	public static function on_before_delete_post( $post_id, $post = null ) {
		$post_type = $post instanceof WP_Post ? $post->post_type : get_post_type( $post_id );
		if ( Nahnu_Video_Post_Type::POST_TYPE !== $post_type ) {
			return;
		}

		$guid          = (string) get_post_meta( $post_id, Nahnu_Video_Sync::META_GUID, true );
		$attachment_id = (int) get_post_meta( $post_id, Nahnu_Video_Sync::META_ATTACHMENT_ID, true );

		/**
		 * Fires just before a nahnu_video post is permanently deleted
		 * (emptied from the Trash, or deleted in code). Nahnu Video does
		 * not delete the video in Bunny. That decision is left to whoever
		 * listens here.
		 *
		 * @param string $guid          Bunny video GUID ('' if the post had none).
		 * @param int    $post_id
		 * @param int    $attachment_id Linked Media Library attachment, 0 if none.
		 */
		do_action( 'nahnu_video_deleted', $guid, (int) $post_id, $attachment_id );
	}
}
