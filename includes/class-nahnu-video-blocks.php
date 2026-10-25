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
		add_action( 'enqueue_block_assets', array( __CLASS__, 'enqueue_editor_canvas_assets' ) );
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
			nahnu_video_asset_version( 'assets/js/blocks/editor.js' ),
			true
		);

		// Read by the editor's preview diagnostics notice, so a report
		// from a site always says which build produced it.
		wp_localize_script(
			'nahnu-video-blocks-editor',
			'NahnuVideoEditor',
			array(
				'version'     => NAHNU_VIDEO_VERSION,
				// Settings → Block Editor → Preview diagnostics (off by default).
				'diagnostics' => (bool) Nahnu_Video_Settings::get( 'editor_diagnostics', false ),
			)
		);

		wp_register_style(
			'nahnu-video-blocks-editor-style',
			NAHNU_VIDEO_URL . 'assets/css/blocks-editor.css',
			array(),
			nahnu_video_asset_version( 'assets/css/blocks-editor.css' )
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
			nahnu_video_asset_version( 'assets/css/frontend.css' )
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
	 * Makes the Nahnu Player playable inside the block editor's preview.
	 *
	 * The preview's HTML arrives over the REST API, so nothing it
	 * enqueues at render time ever reaches the editor. enqueue_block_assets
	 * is the hook WordPress uses to load files into the editor canvas
	 * (including the iframed editor), so the player's scripts and styles
	 * are loaded there up front, and local-player.js starts each player
	 * as its preview appears. Only in the admin (on the front end the
	 * player loads on demand, only on pages that use it), and not when
	 * Settings → Block Editor switches the preview to Bunny's player.
	 */
	public static function enqueue_editor_canvas_assets() {
		if ( ! is_admin() || Nahnu_Video_Settings::get( 'editor_bunny_player', false ) ) {
			return;
		}
		Nahnu_Video_Render::enqueue_local_player_assets();
		Nahnu_Video_Render::enqueue_playlist_script();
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
			'player'         => sanitize_key( $attributes['player'] ?? '' ),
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
			'player'         => sanitize_key( $attributes['player'] ?? '' ),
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
			'player'         => sanitize_key( $attributes['player'] ?? '' ),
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
					'search'  => array( 'type' => 'string', 'default' => '' ),
					'page'    => array( 'type' => 'integer', 'default' => 1 ),
					'include' => array( 'type' => 'string', 'default' => '' ), // Comma-separated post IDs: fetch exactly these (used to hydrate an already-saved block).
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

		$query_args = array(
			'post_type'      => Nahnu_Video_Post_Type::POST_TYPE,
			'post_status'    => $post_status,
			'posts_per_page' => 24,
			'no_found_rows'  => true,
		);

		$include = array_filter( array_map( 'absint', explode( ',', (string) $request->get_param( 'include' ) ) ) );
		if ( ! empty( $include ) ) {
			$query_args['post__in']       = $include;
			$query_args['orderby']        = 'post__in';
			$query_args['posts_per_page'] = count( $include );
		} else {
			$query_args['s']     = $request->get_param( 'search' );
			$query_args['paged'] = max( 1, (int) $request->get_param( 'page' ) );
		}

		$query = new WP_Query( $query_args );

		$api     = new Nahnu_Video_Bunny_API();
		$results = array();
		foreach ( $query->posts as $post ) {
			// Signed at request time (when a Token Authentication key is
			// set), never read from stored meta: a stored signed URL
			// would carry an expiry, see Nahnu_Video_Sync::upsert_video().
			$guid      = get_post_meta( $post->ID, Nahnu_Video_Sync::META_GUID, true );
			$thumb_fn  = get_post_meta( $post->ID, Nahnu_Video_Sync::META_THUMBNAIL_FILENAME, true );
			$thumbnail = $guid ? $api->get_cdn_urls( $guid, $thumb_fn ?: 'thumbnail.jpg' )['thumbnail'] : '';

			$results[] = array(
				'id'        => $post->ID,
				'title'     => get_the_title( $post ),
				'thumbnail' => $thumbnail,
				'duration'  => (int) get_post_meta( $post->ID, Nahnu_Video_Sync::META_DURATION, true ),
				'status'    => $post->post_status,
			);
		}

		return new WP_REST_Response( $results, 200 );
	}
}
