<?php
/**
 * Block editor integration.
 *
 * Registers "Nahnu Video", "Nahnu Video Grid", and "Nahnu Video
 * Playlist" blocks. Every render callback translates block attributes into the same $render_args
 * shape Nahnu_Video_Shortcodes already builds, then hand off to
 * Nahnu_Video_Render, the one and only place that outputs video
 * markup (see class-nahnu-video-render.php). This is what guarantees a
 * block-inserted video and a shortcode-inserted video are identical:
 * neither this class nor the shortcode class contains any actual
 * rendering logic of its own.
 *
 * No build step (webpack/JSX) is used, the editor script is plain JS
 * using wp.element.createElement directly, and live preview in the
 * editor uses <ServerSideRender>, which calls this same render_callback
 * over the REST API rather than duplicating the rendering logic in
 * JavaScript.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nahnu_Video_Blocks {

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_assets_and_blocks' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_picker_endpoint' ) );
	}

	/**
	 * Registers the editor script/style handles first, then both blocks
	 *, block.json references these handles by name (not a file: path),
	 * so registration order matters: the handle must exist before
	 * register_block_type() reads the block.json that points to it.
	 */
	public static function register_assets_and_blocks() {
		wp_register_script(
			'nahnu-video-blocks-editor',
			NAHNU_VIDEO_URL . 'assets/js/blocks/editor.js',
			array(
				'wp-blocks',
				'wp-element',
				'wp-block-editor',
				'wp-components',
				'wp-i18n',
				'wp-api-fetch',
				'wp-server-side-render',
			),
			NAHNU_VIDEO_VERSION,
			true
		);

		wp_register_style(
			'nahnu-video-blocks-editor-style',
			NAHNU_VIDEO_URL . 'assets/css/blocks-editor.css',
			array(),
			NAHNU_VIDEO_VERSION
		);

		// Registered (not enqueued) here so block.json's "style" field,
		// which references this by bare handle name, can find it. This
		// is what makes the aspect-ratio box render correctly inside a
		// ServerSideRender preview in the block editor, not just on the
		// real front end: a render_callback calling wp_enqueue_style()
		// only takes effect on an actual page render, never on the REST
		// API request that powers the editor preview. No script handle
		// is needed here, the embed is a plain iframe with nothing
		// layered on it, so there's nothing for JS to do.
		// Nahnu_Video_Render::ensure_assets() still separately enqueues
		// this same handle for the shortcode path.
		wp_register_style(
			'nahnu-video-frontend',
			NAHNU_VIDEO_URL . 'assets/css/frontend.css',
			array(),
			NAHNU_VIDEO_VERSION
		);

		register_block_type(
			NAHNU_VIDEO_PATH . 'blocks/video',
			array( 'render_callback' => array( __CLASS__, 'render_video_block' ) )
		);

		register_block_type(
			NAHNU_VIDEO_PATH . 'blocks/video-grid',
			array( 'render_callback' => array( __CLASS__, 'render_grid_block' ) )
		);

		register_block_type(
			NAHNU_VIDEO_PATH . 'blocks/video-playlist',
			array( 'render_callback' => array( __CLASS__, 'render_playlist_block' ) )
		);
	}

	/**
	 * @param array $attributes Block attributes (already camelCase, per block.json).
	 * @return string
	 */
	public static function render_video_block( $attributes ) {
		if ( empty( $attributes['videoId'] ) ) {
			return '';
		}

		$render_args = array(
			'id'             => $attributes['videoId'],
			'label'          => sanitize_text_field( $attributes['label'] ?? '' ),
			'label_position' => $attributes['labelPosition'] ?? 'top-right',
			'label_bg'       => sanitize_hex_color( $attributes['labelBg'] ?? '' ),
			'label_color'    => sanitize_hex_color( $attributes['labelColor'] ?? '' ),
			'note'           => sanitize_text_field( $attributes['note'] ?? '' ),
			'note_position'  => $attributes['notePosition'] ?? 'top-right',
			'autoplay'       => Nahnu_Video_Shortcodes::parse_optional_bool( $attributes['autoplay'] ?? '' ),
			'preload'        => Nahnu_Video_Shortcodes::parse_optional_bool( $attributes['preload'] ?? '' ),
			'class'          => sanitize_html_class( $attributes['className'] ?? '' ),
		);

		return Nahnu_Video_Render::render_video( $render_args );
	}

	/**
	 * @param array $attributes
	 * @return string
	 */
	public static function render_grid_block( $attributes ) {
		$render_args = array(
			'ids'            => isset( $attributes['videoIds'] ) ? preg_replace( '/[^0-9,]/', '', $attributes['videoIds'] ) : '',
			'columns'        => (int) ( $attributes['columns'] ?? 3 ),
			'columns_tablet' => (int) ( $attributes['columnsTablet'] ?? 2 ),
			'columns_mobile' => (int) ( $attributes['columnsMobile'] ?? 1 ),
			'category'       => sanitize_title( $attributes['category'] ?? '' ),
			'tag'            => sanitize_title( $attributes['tag'] ?? '' ),
			'count'          => (int) ( $attributes['count'] ?? 9 ),
			'orderby'        => $attributes['orderby'] ?? 'date',
			'order'          => $attributes['order'] ?? 'DESC',
			'class'          => sanitize_html_class( $attributes['className'] ?? '' ),
		);

		return Nahnu_Video_Render::render_grid( $render_args );
	}

	/**
	 * @param array $attributes Block attributes (already camelCase, per block.json).
	 * @return string
	 */
	public static function render_playlist_block( $attributes ) {
		$render_args = array(
			'ids'            => isset( $attributes['videoIds'] ) ? preg_replace( '/[^0-9,]/', '', $attributes['videoIds'] ) : '',
			'columns'        => (int) ( $attributes['columns'] ?? 3 ),
			'columns_tablet' => (int) ( $attributes['columnsTablet'] ?? 2 ),
			'columns_mobile' => (int) ( $attributes['columnsMobile'] ?? 1 ),
			'category'       => sanitize_title( $attributes['category'] ?? '' ),
			'tag'            => sanitize_title( $attributes['tag'] ?? '' ),
			'count'          => (int) ( $attributes['count'] ?? 9 ),
			'orderby'        => $attributes['orderby'] ?? 'date',
			'order'          => $attributes['order'] ?? 'DESC',
			'class'          => sanitize_html_class( $attributes['className'] ?? '' ),
		);

		return Nahnu_Video_Render::render_playlist( $render_args );
	}

	/**
	 * A small custom REST endpoint backing the video-picker modal in the
	 * editor. The core /wp/v2/nahnu_video endpoint could be used instead,
	 * but it returns far more than a picker needs (full content, links,
	 * meta boxes data). This trims the response to exactly id/title/
	 * thumbnail/duration, which keeps the picker fast even on a library
	 * with hundreds of synced videos.
	 */
	public static function register_picker_endpoint() {
		register_rest_route(
			'nahnu-video/v1',
			'/picker',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'handle_picker_request' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'search' => array( 'type' => 'string', 'default' => '' ),
					'page'   => array( 'type' => 'integer', 'default' => 1 ),
				),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response
	 */
	public static function handle_picker_request( $request ) {
		// Anyone with edit_posts (including Contributors) can reach this
		// endpoint, but a video that's still a draft for whatever reason
		// (manually unpublished, still mid-import) shouldn't be
		// browsable by a role that isn't otherwise trusted to see
		// others' unpublished content. Only a role that can already see
		// others' drafts elsewhere in wp-admin
		// (edit_others_posts. Editor and above by default) gets the
		// unpublished ones here too.
		$post_status = current_user_can( 'edit_others_posts' ) ? 'any' : 'publish';

		$query = new WP_Query(
			array(
				'post_type'      => Nahnu_Video_Post_Type::POST_TYPE,
				'post_status'    => $post_status,
				's'              => $request->get_param( 'search' ),
				'paged'          => max( 1, (int) $request->get_param( 'page' ) ),
				'posts_per_page' => 24,
				'no_found_rows'  => true,
			)
		);

		$results = array();
		foreach ( $query->posts as $post ) {
			$results[] = array(
				'id'        => $post->ID,
				'title'     => get_the_title( $post ),
				'thumbnail' => get_post_meta( $post->ID, Nahnu_Video_Sync::META_THUMB_URL, true ),
				'duration'  => (int) get_post_meta( $post->ID, Nahnu_Video_Sync::META_DURATION, true ),
				'status'    => $post->post_status,
			);
		}

		return new WP_REST_Response( $results, 200 );
	}
}
