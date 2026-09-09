<?php
/**
 * Registers the nahnu_video custom post type and its two taxonomies.
 *
 * One CPT entry = one Bunny video. We deliberately reuse WordPress's
 * native hierarchical/non-hierarchical taxonomy machinery instead of
 * inventing our own category/tag system. That's what makes "related
 * videos" and shortcode filtering (category="tutorials") free later on,
 * and gives editors the same tagging UI they already know from Posts.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nahnu_Video_Post_Type {

	/** Post type slug. Kept short; WP enforces a 20-char max. */
	const POST_TYPE = 'nahnu_video';

	/** Taxonomy slugs. */
	const TAX_CATEGORY = 'nahnu_video_category';
	const TAX_TAG      = 'nahnu_video_tag';

	/**
	 * Hook registration. Called on plugins_loaded and again on
	 * activation (see nahnu-video-for-bunny-stream-bunny-net.php) so rewrite rules exist
	 * before the post-activation flush runs.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_post_type' ) );
		add_action( 'init', array( __CLASS__, 'register_taxonomies' ) );
		add_action( 'init', array( __CLASS__, 'register_meta' ) );

		// Late priority so this runs after every submenu item. WP
		// core's own auto-added "All Videos"/"Add New"/taxonomy items,
		// and every other class's own add_submenu_page() call, has
		// already been added, regardless of file load order.
		add_action( 'admin_menu', array( __CLASS__, 'reorder_menu' ), 999 );

		// Videos and their taxonomies have no real front-end URL at all
		// (publicly_queryable/public are both false below), so there's
		// nothing for a search engine to usefully index in the first
		// place, a sitemap entry for one would just point at a 404.
		// 'public' => false already makes SEO plugins that check it
		// (Yoast explicitly documents this: "some content types are not
		// added publicly and thus do not appear for exclusion") leave
		// this post type out of their sitemap UI entirely. These
		// filters are the explicit, belt-and-suspenders version of the
		// same thing, confirmed directly against each plugin's own
		// current documentation rather than assumed: WordPress core's
		// own sitemaps (wp_sitemaps_post_types/wp_sitemaps_taxonomies,
		// available since WP 5.5 regardless of any SEO plugin), Yoast
		// SEO (wpseo_sitemap_exclude_post_type/_taxonomy), and Rank
		// Math (rank_math/sitemap/exclude_post_type).
		add_filter( 'wp_sitemaps_post_types', array( __CLASS__, 'remove_from_core_sitemap_post_types' ) );
		add_filter( 'wp_sitemaps_taxonomies', array( __CLASS__, 'remove_from_core_sitemap_taxonomies' ) );
		add_filter( 'wpseo_sitemap_exclude_post_type', array( __CLASS__, 'exclude_from_yoast_sitemap_post_type' ), 10, 2 );
		add_filter( 'wpseo_sitemap_exclude_taxonomy', array( __CLASS__, 'exclude_from_yoast_sitemap_taxonomy' ), 10, 2 );
		add_filter( 'rank_math/sitemap/exclude_post_type', array( __CLASS__, 'exclude_from_rank_math_sitemap' ), 10, 2 );
	}

	/**
	 * @param array $post_types Post type objects keyed by slug, as WP core builds its own /wp-sitemap.xml.
	 * @return array
	 */
	public static function remove_from_core_sitemap_post_types( $post_types ) {
		unset( $post_types[ self::POST_TYPE ] );
		return $post_types;
	}

	/**
	 * @param array $taxonomies Taxonomy objects keyed by slug, as WP core builds its own /wp-sitemap.xml.
	 * @return array
	 */
	public static function remove_from_core_sitemap_taxonomies( $taxonomies ) {
		unset( $taxonomies[ self::TAX_CATEGORY ] );
		unset( $taxonomies[ self::TAX_TAG ] );
		return $taxonomies;
	}

	/**
	 * @param bool   $excluded
	 * @param string $post_type
	 * @return bool
	 */
	public static function exclude_from_yoast_sitemap_post_type( $excluded, $post_type ) {
		return self::POST_TYPE === $post_type ? true : $excluded;
	}

	/**
	 * @param bool   $excluded
	 * @param string $taxonomy
	 * @return bool
	 */
	public static function exclude_from_yoast_sitemap_taxonomy( $excluded, $taxonomy ) {
		return in_array( $taxonomy, array( self::TAX_CATEGORY, self::TAX_TAG ), true ) ? true : $excluded;
	}

	/**
	 * @param bool   $excluded
	 * @param string $post_type
	 * @return bool
	 */
	public static function exclude_from_rank_math_sitemap( $excluded, $post_type ) {
		return self::POST_TYPE === $post_type ? true : $excluded;
	}

	/**
	 * WordPress and this plugin's own classes each add their submenu
	 * item independently (WP core adds "All Videos" for the CPT and
	 * "Categories"/"Tags" for its taxonomies; each admin screen class
	 * adds its own), so the order they end up in depends on file load
	 * order rather than anything intentional. This re-sorts the
	 * finished $submenu array for this CPT's parent into: All Videos,
	 * Shortcode Generator, Categories, Tags, Settings, Usage, About.
	 *
	 * Everything except the two taxonomy items is matched by an exact,
	 * known slug, this plugin's own admin pages, and WP's own "All
	 * Videos" (which core always points at the parent slug itself).
	 * The taxonomy items are matched differently, deliberately not by
	 * predicting core's exact URL string: pulled out by whichever
	 * item's slug actually contains `taxonomy=<name>` as a query
	 * parameter, parsed properly rather than string-matched, so this
	 * can't be thrown off by a different parameter order or an extra
	 * query arg some WP version/setup adds that a hand-built string
	 * wouldn't have predicted.
	 */
	public static function reorder_menu() {
		global $submenu;

		$parent = 'edit.php?post_type=' . self::POST_TYPE;
		if ( empty( $submenu[ $parent ] ) ) {
			return;
		}

		// Pull the two taxonomy items out first, identified by their
		// actual `taxonomy` query parameter rather than a predicted
		// URL, leaving every other item (all exact-slug matches, or
		// truly unrelated ones) in $remaining.
		$category_item = null;
		$tag_item      = null;
		$remaining     = array();

		foreach ( $submenu[ $parent ] as $item ) {
			$slug  = $item[2];
			$query = wp_parse_url( $slug, PHP_URL_QUERY );
			$args  = array();
			if ( $query ) {
				parse_str( $query, $args );
			}

			if ( isset( $args['taxonomy'] ) && self::TAX_CATEGORY === $args['taxonomy'] ) {
				$category_item = $item;
			} elseif ( isset( $args['taxonomy'] ) && self::TAX_TAG === $args['taxonomy'] ) {
				$tag_item = $item;
			} else {
				$remaining[ $slug ] = $item;
			}
		}

		$ordered = array();

		// All Videos, then Shortcode Generator.
		foreach ( array( $parent, Nahnu_Video_Generator_Page::PAGE_SLUG ) as $slug ) {
			if ( isset( $remaining[ $slug ] ) ) {
				$ordered[] = $remaining[ $slug ];
				unset( $remaining[ $slug ] );
			}
		}

		// Categories, then Tags.
		if ( $category_item ) {
			$ordered[] = $category_item;
		}
		if ( $tag_item ) {
			$ordered[] = $tag_item;
		}

		// Settings, Usage, About.
		foreach ( array( Nahnu_Video_Admin_Settings::PAGE_SLUG, Nahnu_Video_Admin_Docs::PAGE_SLUG, Nahnu_Video_Admin_About::PAGE_SLUG ) as $slug ) {
			if ( isset( $remaining[ $slug ] ) ) {
				$ordered[] = $remaining[ $slug ];
				unset( $remaining[ $slug ] );
			}
		}

		// Anything left over (not one of ours, or not yet accounted
		// for above) keeps its relative order, appended at the end.
		foreach ( $remaining as $leftover ) {
			$ordered[] = $leftover;
		}

		$submenu[ $parent ] = $ordered;
	}

	/**
	 * The nahnu_video CPT.
	 *
	 * show_ui/show_in_menu/show_in_rest are each set explicitly below
	 * rather than left to inherit from 'public', a REST-enabled admin
	 * UI is what the block editor's video-picker actually needs, not
	 * "public" in the sense search engines and SEO plugins mean it.
	 * 'public' itself is false on purpose: these are video *records*
	 * meant to be embedded via shortcode/block inside real posts and
	 * pages, never their own front-end page (publicly_queryable/
	 * has_archive are both false too), so there's nothing for a search
	 * engine to usefully find here, and 'public' => false is also the
	 * actual signal Yoast/Rank Math/WordPress core's own sitemap check
	 * before listing a post type at all (see the sitemap-exclusion
	 * filters in init() for the explicit, redundant version of the
	 * same thing).
	 */
	public static function register_post_type() {
		$labels = array(
			'name'               => __( 'Videos', 'nahnu-video-for-bunny-stream-bunny-net' ),
			'singular_name'      => __( 'Video', 'nahnu-video-for-bunny-stream-bunny-net' ),
			'menu_name'          => __( 'Nahnu Video', 'nahnu-video-for-bunny-stream-bunny-net' ),
			'add_new_item'       => __( 'Add New Video', 'nahnu-video-for-bunny-stream-bunny-net' ),
			'edit_item'          => __( 'Edit Video', 'nahnu-video-for-bunny-stream-bunny-net' ),
			'new_item'           => __( 'New Video', 'nahnu-video-for-bunny-stream-bunny-net' ),
			'view_item'          => __( 'View Video', 'nahnu-video-for-bunny-stream-bunny-net' ),
			'search_items'       => __( 'Search Videos', 'nahnu-video-for-bunny-stream-bunny-net' ),
			'not_found'          => __( 'No videos found. Try syncing your Bunny library.', 'nahnu-video-for-bunny-stream-bunny-net' ),
			'not_found_in_trash' => __( 'No videos found in Trash.', 'nahnu-video-for-bunny-stream-bunny-net' ),
			'all_items'          => __( 'All Videos', 'nahnu-video-for-bunny-stream-bunny-net' ),
		);

		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => $labels,
				'public'              => false,
				'publicly_queryable'  => false,
				'has_archive'         => false,
				'exclude_from_search' => true,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'show_in_rest'        => true,
				'menu_icon'           => 'dashicons-video-alt3',
				'menu_position'       => 25,
				'supports'            => array( 'title', 'thumbnail', 'custom-fields' ),
				'capability_type'     => 'post',
				'map_meta_cap'        => true,
				// Videos only ever come from a Bunny library sync, a
				// manually created blank post here has no real Bunny
				// GUID attached and can't actually play anything, so
				// there's no legitimate use for "Add New". Mapping
				// create_posts to a capability nobody has removes the
				// "Add New" menu item and button automatically (core
				// checks this same capability before showing either)
				// and blocks direct access to post-new.php for this
				// post type, without touching edit_posts/edit_post,
				// existing videos, and the sync engine's own
				// wp_insert_post() calls (which aren't capability-
				// checked to begin with), are both unaffected.
				'capabilities'        => array(
					'create_posts' => 'do_not_allow',
				),
			)
		);
	}

	/**
	 * Category (hierarchical, like Posts > Categories) and Tag
	 * (non-hierarchical, free-tagging) taxonomies for videos.
	 *
	 * Both are REST-enabled for the same block editor reason as the CPT.
	 * show_admin_column surfaces them directly in the video list table
	 * we build in Phase 5, without extra work there.
	 */
	public static function register_taxonomies() {
		register_taxonomy(
			self::TAX_CATEGORY,
			self::POST_TYPE,
			array(
				'labels'            => array(
					'name'          => __( 'Video Categories', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'singular_name' => __( 'Video Category', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'menu_name'     => __( 'Categories', 'nahnu-video-for-bunny-stream-bunny-net' ),
				),
				'hierarchical'      => true,
				'public'            => false,
				'show_ui'           => true,
				// Admin column is deliberately off: the Video Control
				// screen (class-nahnu-video-admin-list.php) renders its
				// own richer chip-based category/tag columns instead of
				// WordPress's default comma-separated term list, so the
				// built-in column would just be a redundant duplicate.
				'show_admin_column' => false,
				'show_in_rest'      => true,
				'rewrite'           => false,
			)
		);

		register_taxonomy(
			self::TAX_TAG,
			self::POST_TYPE,
			array(
				'labels'            => array(
					'name'          => __( 'Video Tags', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'singular_name' => __( 'Video Tag', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'menu_name'     => __( 'Tags', 'nahnu-video-for-bunny-stream-bunny-net' ),
				),
				'hierarchical'      => false,
				'public'            => false,
				'show_ui'           => true,
				'show_admin_column' => false,
				'show_in_rest'      => true,
				'rewrite'           => false,
			)
		);
	}

	/**
	 * Exposes the post meta the block editor's video picker (Phase 6)
	 * needs to render thumbnails and duration without a second round
	 * trip, read-only from the REST API's perspective, since these
	 * values are written by the sync engine, never by a REST client.
	 */
	public static function register_meta() {
		register_post_meta(
			self::POST_TYPE,
			Nahnu_Video_Sync::META_GUID,
			array(
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => true,
				'auth_callback' => '__return_false', // Read-only over REST; only the sync engine writes this, directly via update_post_meta().
			)
		);
		register_post_meta(
			self::POST_TYPE,
			Nahnu_Video_Sync::META_THUMB_URL,
			array(
				'type'          => 'string',
				'single'        => true,
				'show_in_rest'  => true,
				'auth_callback' => '__return_false',
			)
		);
		register_post_meta(
			self::POST_TYPE,
			Nahnu_Video_Sync::META_DURATION,
			array(
				'type'          => 'integer',
				'single'        => true,
				'show_in_rest'  => true,
				'auth_callback' => '__return_false',
			)
		);
	}
}
