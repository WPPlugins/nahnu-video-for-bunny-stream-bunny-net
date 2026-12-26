<?php
/**
 * Public functions other plugins/themes can call directly, the same
 * convention WooCommerce (wc_get_product()), ACF (get_field()), and
 * most mature WordPress plugins use for cross-plugin integration:
 * a plain global function, not a class another developer has to know
 * the internal name of.
 *
 * This file is procedural on purpose and is required directly from the
 * main plugin file rather than picked up by the class autoloader,
 * since it defines functions, not a class.
 *
 * Every function here is a thin wrapper around one of the plugin's
 * classes (Stats, Render, Data, Integration). This file adds no logic of
 * its own, just a stable, documented public name for each one.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'nahnu_video_get_stats' ) ) {
	/**
	 * Get play count, watch time, and engagement score for one video.
	 *
	 * Example:
	 *
	 *     $stats = nahnu_video_get_stats( 123 );
	 *     if ( ! is_wp_error( $stats ) ) {
	 *         echo $stats['play_count'] . ' plays, ' . $stats['watch_time_human'] . ' watched';
	 *     }
	 *
	 * @param int $post_id The Nahnu Video post ID (same ID used in [bunny_video id="..."]).
	 * @return array{
	 *     post_id: int,
	 *     play_count: int,
	 *     watch_time_seconds: int,
	 *     watch_time_human: string,
	 *     engagement_score: int|null,
	 *     last_updated: string|null
	 * }|WP_Error WP_Error if no video exists with that ID.
	 */
	function nahnu_video_get_stats( $post_id ) {
		if ( ! class_exists( 'Nahnu_Video_Stats' ) ) {
			return new WP_Error( 'nahnu_video_inactive', 'Nahnu Video For Bunny Stream (Bunny.net) is not active.' );
		}
		return Nahnu_Video_Stats::get_stats( $post_id );
	}
}

if ( ! function_exists( 'nahnu_video_refresh_stats' ) ) {
	/**
	 * Force an immediate refresh of one video's watch-time/engagement
	 * data from Bunny (bypassing the daily cron), then return the
	 * updated stats. Useful for another plugin that wants a guaranteed
	 * up-to-the-minute number rather than whatever the last scheduled
	 * refresh happened to catch.
	 *
	 * @param int $post_id
	 * @return array|WP_Error Same shape as nahnu_video_get_stats().
	 */
	function nahnu_video_refresh_stats( $post_id ) {
		if ( ! class_exists( 'Nahnu_Video_Stats' ) ) {
			return new WP_Error( 'nahnu_video_inactive', 'Nahnu Video For Bunny Stream (Bunny.net) is not active.' );
		}
		return Nahnu_Video_Stats::refresh_stats_for_post( $post_id );
	}
}

if ( ! function_exists( 'nahnu_video_get_top_videos' ) ) {
	/**
	 * Get the top videos by play count or watch time, optionally
	 * filtered by category/tag slug, for building a "most watched"
	 * or "trending" widget elsewhere without hand-rolling the query.
	 *
	 * Example:
	 *
	 *     $top = nahnu_video_get_top_videos( array( 'orderby' => 'watch_time', 'count' => 5 ) );
	 *
	 * @param array $args {
	 *     @type string $orderby  'plays' (default) or 'watch_time'.
	 *     @type string $category Category slug filter.
	 *     @type string $tag      Tag slug filter.
	 *     @type int    $count    Max results. Default 20.
	 * }
	 * @return array[] List of stats arrays (see nahnu_video_get_stats()), each with an added 'title' key.
	 */
	function nahnu_video_get_top_videos( array $args = array() ) {
		if ( ! class_exists( 'Nahnu_Video_Stats' ) || ! class_exists( 'Nahnu_Video_Post_Type' ) ) {
			return array();
		}

		$defaults = array(
			'orderby'  => 'plays',
			'category' => '',
			'tag'      => '',
			'count'    => 20,
		);
		$args = wp_parse_args( $args, $defaults );

		$meta_key = ( 'watch_time' === $args['orderby'] ) ? Nahnu_Video_Stats::META_WATCH_TIME_SECONDS : Nahnu_Video_Sync::META_VIEWS;

		$query_args = array(
			'post_type'      => Nahnu_Video_Post_Type::POST_TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => (int) $args['count'],
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_key'       => $meta_key,
			'orderby'        => 'meta_value_num',
			'order'          => 'DESC',
		);

		$tax_query = array();
		if ( ! empty( $args['category'] ) ) {
			$tax_query[] = array( 'taxonomy' => Nahnu_Video_Post_Type::TAX_CATEGORY, 'field' => 'slug', 'terms' => sanitize_title( $args['category'] ) );
		}
		if ( ! empty( $args['tag'] ) ) {
			$tax_query[] = array( 'taxonomy' => Nahnu_Video_Post_Type::TAX_TAG, 'field' => 'slug', 'terms' => sanitize_title( $args['tag'] ) );
		}
		if ( ! empty( $tax_query ) ) {
			$query_args['tax_query'] = $tax_query; // phpcs:ignore
		}

		$post_ids = ( new WP_Query( $query_args ) )->posts;
		if ( class_exists( 'Nahnu_Video_Data' ) ) {
			Nahnu_Video_Data::prime_caches( $post_ids ); // Avoids a fresh query per video in the get_stats() loop below.
		}

		$results = array();
		foreach ( $post_ids as $post_id ) {
			$stats          = Nahnu_Video_Stats::get_stats( $post_id );
			$stats['title'] = get_the_title( $post_id );
			$results[]      = $stats;
		}

		return $results;
	}
}

/* =========================================================
 * Rendering & data functions, the door for custom design work.
 * These wrap Nahnu_Video_Render / Nahnu_Video_Data directly, so a
 * theme or another plugin can either use this plugin's own markup
 * (nahnu_video_render()) or pull raw data and build something
 * completely custom (nahnu_video_get_video_data()).
 * ========================================================= */

if ( ! function_exists( 'nahnu_video_render' ) ) {
	/**
	 * Renders a single video using this plugin's own markup, the exact
	 * same output [bunny_video] and the "Nahnu Video" block produce.
	 * Useful for a theme template or another plugin that wants to drop
	 * a video into its own output without writing a shortcode string.
	 *
	 * The first argument can be the full attribute array, or just a post
	 * ID / Bunny GUID with the other attributes as a second array. A GUID
	 * works even before the video has been imported.
	 *
	 * Examples:
	 *
	 *     echo nahnu_video_render( array( 'id' => 123, 'label' => 'Featured' ) );
	 *     echo nahnu_video_render( $guid, array( 'autoplay' => true ) );
	 *
	 * The output goes through the nahnu_video_html filter, the hook for
	 * changing the final embed HTML.
	 *
	 * @param array|int|string $args_or_id Same shape [bunny_video] accepts, or a post ID / GUID.
	 * @param array            $args       Extra attributes when the first argument is an ID/GUID.
	 * @return string HTML.
	 */
	function nahnu_video_render( $args_or_id, array $args = array() ) {
		if ( ! class_exists( 'Nahnu_Video_Render' ) ) {
			return '';
		}
		if ( ! is_array( $args_or_id ) ) {
			$args['id']  = (string) $args_or_id;
			$args_or_id = $args;
		}
		return Nahnu_Video_Render::render_video( $args_or_id );
	}
}

if ( ! function_exists( 'nahnu_video_render_grid' ) ) {
	/**
	 * Renders a grid of videos using this plugin's own markup, the
	 * same output [bunny_grid] produces.
	 *
	 * Example:
	 *
	 *     echo nahnu_video_render_grid( array( 'category' => 'tutorials', 'columns' => 4 ) );
	 *
	 * @param array $args Same shape [bunny_grid] accepts.
	 * @return string HTML.
	 */
	function nahnu_video_render_grid( array $args = array() ) {
		if ( ! class_exists( 'Nahnu_Video_Render' ) ) {
			return '';
		}
		return Nahnu_Video_Render::render_grid( $args );
	}
}

if ( ! function_exists( 'nahnu_video_get_video_data' ) ) {
	/**
	 * Get a video's raw resolved data, thumbnail/preview/HLS/embed
	 * URLs, title, duration, categories, tags. WITHOUT any of this
	 * plugin's own HTML wrapped around it. This is the function to
	 * reach for when building fully custom markup or a different
	 * design than this plugin's own [bunny_video] output, since it
	 * hands back the same data nahnu_video_render() uses internally.
	 *
	 * Example:
	 *
	 *     $video = nahnu_video_get_video_data( 123 );
	 *     if ( $video['found'] ) {
	 *         printf( '<img src="%s" alt="%s">', esc_url( $video['thumbnail'] ), esc_attr( $video['title'] ) );
	 *     }
	 *
	 * @param string $id_or_guid A nahnu_video post ID or a raw Bunny GUID.
	 * @return array{
	 *     found: bool,
	 *     post_id: int,
	 *     guid: string,
	 *     title: string,
	 *     duration: int,
	 *     thumbnail: string,
	 *     preview: string,
	 *     preview_hq_webm: string,
	 *     preview_hq_mp4: string,
	 *     hls: string,
	 *     iframe: string,
	 *     categories: string[],
	 *     tags: string[]
	 * }
	 */
	function nahnu_video_get_video_data( $id_or_guid ) {
		if ( ! class_exists( 'Nahnu_Video_Data' ) ) {
			return array( 'found' => false );
		}
		return Nahnu_Video_Data::resolve_video( $id_or_guid );
	}
}

if ( ! function_exists( 'nahnu_video_query' ) ) {
	/**
	 * Get post IDs for videos matching a category/tag/sort filter,
	 * for a custom loop where you'll call nahnu_video_get_video_data()
	 * or nahnu_video_render() on each one yourself, rather than using
	 * the built-in grid markup wholesale.
	 *
	 * Example:
	 *
	 *     foreach ( nahnu_video_query( array( 'category' => 'tutorials', 'count' => 6 ) ) as $post_id ) {
	 *         echo nahnu_video_render( array( 'id' => $post_id ) );
	 *     }
	 *
	 * @param array $args {
	 *     @type string $category
	 *     @type string $tag
	 *     @type int    $count
	 *     @type string $orderby date|title|views
	 *     @type string $order   ASC|DESC
	 * }
	 * @return int[] Post IDs.
	 */
	function nahnu_video_query( array $args = array() ) {
		if ( ! class_exists( 'Nahnu_Video_Data' ) ) {
			return array();
		}
		return Nahnu_Video_Data::query_videos( $args );
	}
}

if ( ! function_exists( 'nahnu_video_get_related' ) ) {
	/**
	 * Get post IDs for videos related to a given video by shared
	 * category/tag, for a "related videos" block on a custom
	 * single-video template.
	 *
	 * @param int $post_id
	 * @param int $count   Default 4.
	 * @return int[] Post IDs, excluding $post_id itself.
	 */
	function nahnu_video_get_related( $post_id, $count = 4 ) {
		if ( ! class_exists( 'Nahnu_Video_Data' ) ) {
			return array();
		}
		return Nahnu_Video_Data::get_related_videos( $post_id, $count );
	}
}

/* =========================================================
 * Integration API: for plugins that put videos into Bunny Stream
 * themselves (an offload plugin, an upload form, a course builder) and
 * want Nahnu Video to know about one specific video right away instead
 * of waiting for the next full sync. See Nahnu_Video_Integration.
 *
 * Every function takes a Bunny video GUID. The matching actions
 * (nahnu_video_import_guid, nahnu_video_refresh_guid,
 * nahnu_video_remove_guid) do the same thing without a return value,
 * and are safely ignored when Nahnu Video isn't active.
 * ========================================================= */

if ( ! function_exists( 'nahnu_video_api_version' ) ) {
	/**
	 * Version of the integration API (not the plugin version). Check it
	 * once to know which integration functions and hooks exist.
	 *
	 * Example:
	 *
	 *     if ( function_exists( 'nahnu_video_api_version' ) && version_compare( nahnu_video_api_version(), '1.0', '>=' ) ) {
	 *         // Every function below is available.
	 *     }
	 *
	 * @return string e.g. "1.0".
	 */
	function nahnu_video_api_version() {
		return class_exists( 'Nahnu_Video_Integration' ) ? Nahnu_Video_Integration::API_VERSION : '0';
	}
}

if ( ! function_exists( 'nahnu_video_library_id' ) ) {
	/**
	 * The Bunny Stream Library ID Nahnu Video is connected to. Compare it
	 * with your own before sending GUIDs: GUIDs from another library will
	 * never resolve here.
	 *
	 * @return string '' if not configured.
	 */
	function nahnu_video_library_id() {
		return class_exists( 'Nahnu_Video_Integration' ) ? Nahnu_Video_Integration::library_id() : '';
	}
}

if ( ! function_exists( 'nahnu_video_import' ) ) {
	/**
	 * Import one video by GUID right now: fetch it from Bunny and create
	 * (or update) its Nahnu Video post. While Bunny is still encoding it,
	 * Nahnu Video checks back automatically until the thumbnail and
	 * duration are final.
	 *
	 * Example (right after uploading a file to Bunny Stream):
	 *
	 *     $post_id = nahnu_video_import( $guid, array(
	 *         'library_id'    => $library_id,
	 *         'source'        => 'my-plugin',
	 *         'attachment_id' => $attachment_id,
	 *     ) );
	 *
	 * @param string $guid Bunny video GUID.
	 * @param array  $args {
	 *     Optional.
	 *
	 *     @type string $library_id    Library you uploaded to. Refused if it isn't Nahnu Video's library.
	 *     @type string $source        Your plugin's slug. Saved on the post.
	 *     @type int    $attachment_id Media Library attachment the video came from. Saved on the post.
	 * }
	 * @return int|WP_Error Nahnu Video post ID.
	 */
	function nahnu_video_import( $guid, array $args = array() ) {
		if ( ! class_exists( 'Nahnu_Video_Integration' ) ) {
			return new WP_Error( 'nahnu_video_inactive', 'Nahnu Video For Bunny Stream (Bunny.net) is not active.' );
		}
		return Nahnu_Video_Integration::import( $guid, $args );
	}
}

if ( ! function_exists( 'nahnu_video_refresh' ) ) {
	/**
	 * Re-pull one already-imported video's data from Bunny (title,
	 * duration, thumbnail, encoding status, views).
	 *
	 * @param string $guid
	 * @param array  $args Same as nahnu_video_import(), plus 'import_if_missing' (bool, default false).
	 * @return int|WP_Error Nahnu Video post ID. WP_Error 'nahnu_video_not_imported' if there's no post yet.
	 */
	function nahnu_video_refresh( $guid, array $args = array() ) {
		if ( ! class_exists( 'Nahnu_Video_Integration' ) ) {
			return new WP_Error( 'nahnu_video_inactive', 'Nahnu Video For Bunny Stream (Bunny.net) is not active.' );
		}
		return Nahnu_Video_Integration::refresh( $guid, $args );
	}
}

if ( ! function_exists( 'nahnu_video_remove' ) ) {
	/**
	 * Move one video's post to the Trash after its video was deleted from
	 * Bunny. Never deletes anything in Bunny.
	 *
	 * @param string $guid
	 * @param array  $args Optional. 'library_id' safety check, same as nahnu_video_import().
	 * @return bool|WP_Error True if trashed, false if there was no post for that GUID.
	 */
	function nahnu_video_remove( $guid, array $args = array() ) {
		if ( ! class_exists( 'Nahnu_Video_Integration' ) ) {
			return new WP_Error( 'nahnu_video_inactive', 'Nahnu Video For Bunny Stream (Bunny.net) is not active.' );
		}
		return Nahnu_Video_Integration::remove( $guid, $args );
	}
}

if ( ! function_exists( 'nahnu_video_get_post_id' ) ) {
	/**
	 * The Nahnu Video post ID for a Bunny GUID, without importing anything.
	 *
	 * @param string $guid
	 * @return int 0 if the video hasn't been imported (or is in the Trash).
	 */
	function nahnu_video_get_post_id( $guid ) {
		return class_exists( 'Nahnu_Video_Integration' ) ? Nahnu_Video_Integration::get_post_id( $guid ) : 0;
	}
}

if ( ! function_exists( 'nahnu_video_get_guid' ) ) {
	/**
	 * The Bunny GUID stored on a Nahnu Video post.
	 *
	 * @param int $post_id
	 * @return string '' if it isn't a Nahnu Video post.
	 */
	function nahnu_video_get_guid( $post_id ) {
		return class_exists( 'Nahnu_Video_Integration' ) ? Nahnu_Video_Integration::get_guid( $post_id ) : '';
	}
}

if ( ! function_exists( 'nahnu_video_get_post_id_by_attachment' ) ) {
	/**
	 * The Nahnu Video post linked to a Media Library attachment (linked by
	 * passing 'attachment_id' to nahnu_video_import()).
	 *
	 * @param int $attachment_id
	 * @return int 0 if none.
	 */
	function nahnu_video_get_post_id_by_attachment( $attachment_id ) {
		return class_exists( 'Nahnu_Video_Integration' ) ? Nahnu_Video_Integration::get_post_id_by_attachment( $attachment_id ) : 0;
	}
}

if ( ! function_exists( 'nahnu_video_webhook_url' ) ) {
	/**
	 * The URL to paste into Bunny's Webhook URL field (Stream > your
	 * library > API) so Nahnu Video hears about uploads, finished
	 * encodes and changes within seconds. It contains a secret key, so
	 * only show it to administrators.
	 *
	 * @return string
	 */
	function nahnu_video_webhook_url() {
		return class_exists( 'Nahnu_Video_Integration' ) ? Nahnu_Video_Integration::webhook_url() : '';
	}
}

if ( ! function_exists( 'nahnu_video_asset_version' ) ) {
	/**
	 * Cache-busting version for one of this plugin's own asset files: the
	 * plugin version plus the file's last-modified time. A plain plugin
	 * version (?ver=1.0.2) makes browsers keep serving an old copy of a
	 * CSS/JS file that changed without a version bump; this changes the
	 * URL whenever the file itself changes.
	 *
	 * @param string $relative_path Path inside the plugin folder, e.g. "assets/css/admin.css".
	 * @return string
	 */
	function nahnu_video_asset_version( $relative_path ) {
		// The file's modified time only matters in the dashboard (the block
		// editor caches hard between test builds). On the front end the
		// plugin version is enough, and it saves reading the disk for every
		// asset on every page view.
		if ( ! is_admin() && ! ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) ) {
			return NAHNU_VIDEO_VERSION;
		}

		static $versions = array();
		if ( ! isset( $versions[ $relative_path ] ) ) {
			$file                        = NAHNU_VIDEO_PATH . ltrim( $relative_path, '/' );
			$versions[ $relative_path ] = file_exists( $file ) ? NAHNU_VIDEO_VERSION . '.' . filemtime( $file ) : NAHNU_VIDEO_VERSION;
		}
		return $versions[ $relative_path ];
	}
}
