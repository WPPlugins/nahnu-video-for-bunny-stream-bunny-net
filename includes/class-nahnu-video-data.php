<?php
/**
 * Data access helpers shared by the sync engine, shortcodes, and
 * (Phase 6) the block editor's render_callback. Centralizing this here
 * means "how do we turn an ID into a playable video" is answered in
 * exactly one place, so shortcodes and blocks can never disagree about
 * what a video looks like.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nahnu_Video_Data {

	/**
	 * Look up an existing nahnu_video post by its stored Bunny GUID.
	 * Made public (moved out of the sync class) since shortcodes/blocks
	 * need this same lookup, not just the sync engine.
	 *
	 * @param string $guid
	 * @return int 0 if not found.
	 */
	public static function get_post_by_guid( $guid ) {
		$guid = (string) $guid;

		// The same GUID is often looked up several times in one request
		// (a page embedding one video in a few places, the webhook, an
		// import). Only hits are remembered, so a video imported later in
		// the same request is still found.
		if ( isset( self::$guid_cache[ $guid ] ) ) {
			return self::$guid_cache[ $guid ];
		}

		$query = new WP_Query(
			array(
				'post_type'      => Nahnu_Video_Post_Type::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => Nahnu_Video_Sync::META_GUID,
				'meta_value'     => $guid,
				'no_found_rows'  => true,
			)
		);

		$post_id = ! empty( $query->posts ) ? (int) $query->posts[0] : 0;
		if ( $post_id ) {
			self::$guid_cache[ $guid ] = $post_id;
		}

		return $post_id;
	}

	/** @var array<string,int> GUID => post ID, for this request only. */
	private static $guid_cache = array();

	/**
	 * Forgets remembered GUID lookups (after a video is created or trashed).
	 */
	public static function flush_guid_cache() {
		self::$guid_cache = array();
	}

	/**
	 * Resolves whatever identifier a shortcode/block was given, either
	 * a nahnu_video post ID, or a raw Bunny GUID typed directly, into
	 * one consistent data shape for rendering.
	 *
	 * Supporting a raw GUID (not just a synced CPT post) matters because
	 * it lets someone embed a video by shortcode the moment they upload
	 * it to Bunny, without waiting on a sync run. CDN URLs are plain
	 * string templates, so no API call is needed to make that work.
	 *
	 * @param string $id_or_guid Either a numeric nahnu_video post ID or a Bunny GUID.
	 * @return array{
	 *     found: bool,
	 *     post_id: int,
	 *     guid: string,
	 *     title: string,
	 *     duration: int,
	 *     thumbnail: string,
	 *     preview: string,
	 *     hls: string,
	 *     iframe: string,
	 *     categories: string[],
	 *     tags: string[]
	 * }
	 */
	public static function resolve_video( $id_or_guid ) {
		$id_or_guid = trim( (string) $id_or_guid );
		$post_id    = 0;
		$guid       = '';
		$title      = '';

		// Numeric input that matches a real nahnu_video post, the
		// common case once a library has been synced.
		if ( ctype_digit( $id_or_guid ) ) {
			$maybe_post = get_post( (int) $id_or_guid );
			if ( $maybe_post && Nahnu_Video_Post_Type::POST_TYPE === $maybe_post->post_type ) {
				$post_id = $maybe_post->ID;
				$guid    = get_post_meta( $post_id, Nahnu_Video_Sync::META_GUID, true );
				$title   = $maybe_post->post_title;
			}
		}

		// Otherwise treat the input as a raw Bunny GUID, check whether
		// it happens to already be synced (to pick up its title/tags),
		// but don't require it.
		if ( empty( $guid ) ) {
			$guid       = $id_or_guid;
			$existing   = self::get_post_by_guid( $guid );
			if ( $existing ) {
				$post_id = $existing;
				$title   = get_the_title( $existing );
			}
		}

		if ( empty( $guid ) ) {
			return array( 'found' => false );
		}

		$api      = new Nahnu_Video_Bunny_API();
		$thumb_fn = $post_id ? get_post_meta( $post_id, Nahnu_Video_Sync::META_THUMBNAIL_FILENAME, true ) : '';
		$urls     = $api->get_cdn_urls( $guid, $thumb_fn ?: 'thumbnail.jpg' );

		$categories = array();
		$tags       = array();
		$duration   = 0;

		if ( $post_id ) {
			$duration   = (int) get_post_meta( $post_id, Nahnu_Video_Sync::META_DURATION, true );
			$categories = wp_get_post_terms( $post_id, Nahnu_Video_Post_Type::TAX_CATEGORY, array( 'fields' => 'names' ) );
			$tags       = wp_get_post_terms( $post_id, Nahnu_Video_Post_Type::TAX_TAG, array( 'fields' => 'names' ) );
			$categories = is_wp_error( $categories ) ? array() : $categories;
			$tags       = is_wp_error( $tags ) ? array() : $tags;
		}

		return array(
			'found'      => true,
			'post_id'    => $post_id,
			'guid'       => $guid,
			'title'      => $title,
			'duration'   => $duration,
			'thumbnail'  => $urls['thumbnail'],
			'preview'    => $urls['preview'],
			'preview_hq_webm' => $urls['preview_hq_webm'],
			'preview_hq_mp4'  => $urls['preview_hq_mp4'],
			'hls'        => $urls['hls'],
			'captions'   => $post_id ? self::caption_tracks( $post_id, $urls['captions_base'], $api ) : array(),
			'iframe'     => $urls['iframe'],
			'categories' => $categories,
			'tags'       => $tags,
		);
	}

	/**
	 * Caption tracks for the Nahnu Player: the languages Bunny reported
	 * at sync time, each with its .vtt URL (signed when a Token
	 * Authentication key is set, since each caption file is a single
	 * direct file URL).
	 *
	 * @param int                  $post_id
	 * @param string               $captions_base URL of the video's captions folder.
	 * @param Nahnu_Video_Bunny_API $api
	 * @return array<int,array{srclang:string,label:string,src:string}>
	 */
	private static function caption_tracks( $post_id, $captions_base, $api ) {
		$stored = json_decode( (string) get_post_meta( $post_id, Nahnu_Video_Sync::META_CAPTIONS, true ), true );
		if ( empty( $stored ) || ! is_array( $stored ) || empty( $captions_base ) ) {
			return array();
		}
		$tracks = array();
		foreach ( $stored as $caption ) {
			if ( empty( $caption['srclang'] ) ) {
				continue;
			}
			$src = $captions_base . rawurlencode( $caption['srclang'] ) . '.vtt';
			$tracks[] = array(
				'srclang' => $caption['srclang'],
				'label'   => isset( $caption['label'] ) ? $caption['label'] : strtoupper( $caption['srclang'] ),
				'src'     => $api->sign_url( $src ),
			);
		}
		return $tracks;
	}

	/**
	 * Primes the meta and term caches for a batch of post IDs in two
	 * bulk queries, so that calling get_post_meta()/wp_get_post_terms()
	 * once per ID afterward (as resolve_video() and Nahnu_Video_Stats::
	 * get_stats() both do) hits an in-memory cache instead of running a
	 * fresh query per post.
	 *
	 * WP_Query itself does this automatically for 'fields' => 'ids'
	 * queries as of WordPress 6.1, but this plugin's declared minimum
	 * is 6.0, so this is called explicitly after every ids-only query
	 * that feeds into a per-post loop, rather than relying on a core
	 * behavior that's only guaranteed on newer versions.
	 *
	 * @param int[] $post_ids
	 */
	public static function prime_caches( array $post_ids ) {
		if ( empty( $post_ids ) ) {
			return;
		}

		// _prime_post_caches() (despite the leading underscore) is a
		// long-stable, widely-relied-upon core function. It's what
		// WP_Query itself calls internally for this exact purpose, and
		// primes the post object cache as well as meta/terms in one pass,
		// which resolve_video()'s own get_post() call then benefits from
		// too. Falling back to the two public functions covers the
		// unlikely case it's ever renamed/removed.
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $post_ids, true, true );
			return;
		}

		update_postmeta_cache( $post_ids );
		update_object_term_cache( $post_ids, Nahnu_Video_Post_Type::POST_TYPE );
	}

	/**
	 * Resolves a manually picked list of video post IDs, e.g. from the
	 * Shortcode Generator's grid builder, or a hand-written "ids"
	 * attribute, into an ordered, validated list. Order is preserved
	 * exactly as given (unlike query_videos(), which orders by date/
	 * title/views), since a manually curated grid implies the person
	 * picked a deliberate order.
	 *
	 * @param string|int[] $ids Comma-separated string ("12,45,3") or an array of IDs.
	 * @return int[] Only IDs that are real, published nahnu_video posts.
	 */
	public static function get_videos_by_ids( $ids ) {
		if ( is_string( $ids ) ) {
			$ids = array_map( 'trim', explode( ',', $ids ) );
		}
		$ids = array_filter( array_map( 'intval', (array) $ids ) );

		if ( empty( $ids ) ) {
			return array();
		}

		$query = new WP_Query(
			array(
				'post_type'      => Nahnu_Video_Post_Type::POST_TYPE,
				'post_status'    => 'publish',
				'post__in'       => $ids,
				'posts_per_page' => count( $ids ),
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'orderby'        => 'post__in', // Preserve the picked order, not WordPress's default.
			)
		);

		self::prime_caches( $query->posts );

		return $query->posts;
	}

	/**
	 * Query synced videos for the grid shortcode/block, filtered by
	 * category/tag slug and ordered per the given args.
	 *
	 * @param array $args {
	 *     @type string $category Taxonomy term slug, or '' for any.
	 *     @type string $tag      Taxonomy term slug, or '' for any.
	 *     @type int    $count    Max videos to return.
	 *     @type string $orderby  date | title | views.
	 *     @type string $order    ASC | DESC.
	 * }
	 * @return int[] Post IDs.
	 */
	public static function query_videos( array $args ) {
		$defaults = array(
			'category' => '',
			'tag'      => '',
			'count'    => 9,
			'orderby'  => 'date',
			'order'    => 'DESC',
		);
		$args = wp_parse_args( $args, $defaults );

		$query_args = array(
			'post_type'      => Nahnu_Video_Post_Type::POST_TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => (int) $args['count'],
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'order'          => ( 'ASC' === strtoupper( $args['order'] ) ) ? 'ASC' : 'DESC',
		);

		if ( 'views' === $args['orderby'] ) {
			$query_args['meta_key'] = Nahnu_Video_Sync::META_VIEWS;
			$query_args['orderby']  = 'meta_value_num';
		} else {
			$query_args['orderby'] = in_array( $args['orderby'], array( 'date', 'title' ), true ) ? $args['orderby'] : 'date';
		}

		$tax_query = array();
		if ( ! empty( $args['category'] ) ) {
			$tax_query[] = array(
				'taxonomy' => Nahnu_Video_Post_Type::TAX_CATEGORY,
				'field'    => 'slug',
				'terms'    => sanitize_title( $args['category'] ),
			);
		}
		if ( ! empty( $args['tag'] ) ) {
			$tax_query[] = array(
				'taxonomy' => Nahnu_Video_Post_Type::TAX_TAG,
				'field'    => 'slug',
				'terms'    => sanitize_title( $args['tag'] ),
			);
		}
		if ( ! empty( $tax_query ) ) {
			$query_args['tax_query'] = $tax_query; // phpcs:ignore -- deliberate, simple AND of at most two filters.
		}

		/**
		 * Filters the WP_Query args used to find videos for [bunny_grid]
		 * and nahnu_video_query(), the hook point for a custom sort, an
		 * extra meta_query condition, or excluding specific videos, all
		 * without touching this class.
		 *
		 * @param array $query_args Args passed to WP_Query.
		 * @param array $args       The original, unprocessed query args.
		 */
		$query_args = apply_filters( 'nahnu_video_query_args', $query_args, $args );

		$query = new WP_Query( $query_args );
		self::prime_caches( $query->posts );
		return $query->posts;
	}

	/**
	 * Find videos related to a given post by shared category/tag terms
	 *, the payoff for storing videos as a taxonomy-backed CPT instead
	 * of a flat list. Excludes the source video itself.
	 *
	 * @param int $post_id
	 * @param int $count
	 * @return int[] Post IDs.
	 */
	public static function get_related_videos( $post_id, $count = 4 ) {
		$term_ids = array();
		foreach ( array( Nahnu_Video_Post_Type::TAX_CATEGORY, Nahnu_Video_Post_Type::TAX_TAG ) as $taxonomy ) {
			$terms = wp_get_post_terms( $post_id, $taxonomy, array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $terms ) ) {
				$term_ids = array_merge( $term_ids, $terms );
			}
		}

		if ( empty( $term_ids ) ) {
			return array();
		}

		$query = new WP_Query(
			array(
				'post_type'      => Nahnu_Video_Post_Type::POST_TYPE,
				'post_status'    => 'publish',
				'post__not_in'   => array( $post_id ),
				'posts_per_page' => (int) $count,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'tax_query'      => array( // phpcs:ignore
					'relation' => 'OR',
					array(
						'taxonomy' => Nahnu_Video_Post_Type::TAX_CATEGORY,
						'field'    => 'id',
						'terms'    => $term_ids,
					),
					array(
						'taxonomy' => Nahnu_Video_Post_Type::TAX_TAG,
						'field'    => 'id',
						'terms'    => $term_ids,
					),
				),
			)
		);

		self::prime_caches( $query->posts );
		return $query->posts;
	}
}
