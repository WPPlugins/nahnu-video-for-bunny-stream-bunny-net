<?php
/**
 * Builds the actual front-end HTML for a video or grid of videos.
 *
 * Default behavior (Settings → Hover Preview off): a plain iframe,
 * full stop, exactly as pasting Bunny's own embed code would produce
 *, no cover, no click handler, no JavaScript deciding whether or how
 * it plays.
 *
 * When Hover Preview is turned on, this matches the reference
 * plugin's own working pattern exactly, not a live overlay on top of
 * the iframe: the card starts as a thumbnail image with a silent,
 * looping preview clip that crossfades in on hover (both
 * `pointer-events:none`) and a play button, and the real iframe is
 * only created, replacing all of that, once it's actually clicked.
 * The reference plugin's own hover-preview cards never show a preview
 * clip and a live embedded player at the same time either; the
 * preview always sits on a static image, and the genuinely live
 * player only exists once you're on the page/state that actually
 * plays it. This plugin has no separate "watch page" to send a click
 * to, so the swap happens in place instead, same rule, adapted to
 * one page instead of two.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nahnu_Video_Render {

	/** Tracks whether frontend assets have been enqueued yet this request. */
	private static $assets_enqueued = false;

	/** Tracks whether playlist.js has been enqueued yet this request. */
	private static $playlist_assets_enqueued = false;

	/** Tracks whether the Nahnu Player (Plyr + hls.js) assets have been enqueued yet this request. */
	private static $local_player_assets_enqueued = false;

	/**
	 * Which player an embed uses: 'nahnu' (the Nahnu Player, rendered on
	 * the page from the HLS stream) or 'bunny' (Bunny's iframe embed).
	 * A shortcode/block attribute wins, then the site-wide setting.
	 *
	 * @param array $atts Render attributes (may carry 'player').
	 * @return string 'nahnu' or 'bunny'.
	 */
	public static function player_mode( array $atts = array() ) {
		// The block editor's live preview: the Nahnu Player by default,
		// whatever the embed itself uses, because it works far better
		// inside the editor than Bunny's iframe. Settings → Block Editor
		// can switch the preview to Bunny's player for debugging.
		if ( self::is_editor_preview() ) {
			$mode = Nahnu_Video_Settings::get( 'editor_bunny_player', false ) ? 'bunny' : 'nahnu';
			/** This filter is documented below. */
			$mode = apply_filters( 'nahnu_video_player_mode', $mode, $atts );
			return 'nahnu' === $mode ? 'nahnu' : 'bunny';
		}

		$requested = isset( $atts['player'] ) ? strtolower( trim( (string) $atts['player'] ) ) : '';
		if ( in_array( $requested, array( 'nahnu', 'local', 'plyr' ), true ) ) {
			$mode = 'nahnu';
		} elseif ( in_array( $requested, array( 'bunny', 'iframe' ), true ) ) {
			$mode = 'bunny';
		} else {
			$mode = ( 'nahnu' === Nahnu_Video_Settings::get( 'player_mode', 'nahnu' ) ) ? 'nahnu' : 'bunny';
		}

		/**
		 * Filters which player renders an embed.
		 *
		 * @param string $mode 'nahnu' or 'bunny'.
		 * @param array  $atts Render attributes.
		 */
		$mode = apply_filters( 'nahnu_video_player_mode', $mode, $atts );
		return 'nahnu' === $mode ? 'nahnu' : 'bunny';
	}

	/**
	 * The JSON options one Nahnu Player reads from its wrapper's
	 * data-nahnu-player attribute (see assets/js/local-player.js).
	 *
	 * @param array $video  Resolved video data.
	 * @param array $params Resolved embed params (same array the iframe src is built from).
	 * @return array
	 */
	private static function local_player_options( array $video, array $params ) {
		$options = array(
			'hls'              => $video['hls'],
			'poster'           => self::thumbnail_src( $video ),
			'title'            => $video['title'],
			'autoplay'         => ! empty( $params['autoplay'] ) && ! self::is_editor_preview(), // Never start playing on its own while someone is editing.
			'muted'            => ! empty( $params['muted'] ),
			'loop'             => ! empty( $params['loop'] ),
			'preload'          => ! empty( $params['preload'] ) && ! self::is_editor_preview(),
			'show_speed'       => ! empty( $params['show_speed'] ),
			'compact'          => ! empty( $params['compact_controls'] ),
			'disable_airplay'  => ! empty( $params['disable_airplay'] ),
			'captions'         => isset( $video['captions'] ) ? $video['captions'] : array(),
			'captions_default' => false,
			'cast'             => (bool) Nahnu_Video_Settings::get( 'nahnu_cast', false ) && ! self::is_editor_preview(),
		);

		/**
		 * Filters the options handed to one Nahnu Player.
		 *
		 * @param array $options
		 * @param array $video
		 */
		return apply_filters( 'nahnu_video_local_player_options', $options, $video );
	}

	/**
	 * The <video> element (poster + caption tracks) a Nahnu Player boots
	 * from. Without JavaScript it stays a plain video with native
	 * controls; local-player.js replaces it with Plyr.
	 *
	 * Echoes directly through wp_kses() with an explicit allowlist (the
	 * same pattern the admin screens use), rather than returning a
	 * string for the caller to echo.
	 *
	 * @param array $options From local_player_options().
	 */
	private static function local_video_tag( array $options ) {
		$html = '<video class="nahnu-local-video" playsinline controls preload="none"'
			. ( $options['poster'] ? ' poster="' . esc_url( $options['poster'] ) . '"' : '' )
			. ( $options['muted'] ? ' muted' : '' )
			. ( $options['loop'] ? ' loop' : '' )
			. ' style="width:100%;height:100%;display:block;">';
		foreach ( (array) $options['captions'] as $track ) {
			if ( empty( $track['src'] ) ) {
				continue;
			}
			$html .= '<track kind="captions" srclang="' . esc_attr( $track['srclang'] ) . '" label="' . esc_attr( $track['label'] ) . '" src="' . esc_url( $track['src'] ) . '">';
		}
		$html .= '</video>';

		echo wp_kses(
			$html,
			array(
				'video' => array(
					'class'       => true,
					'playsinline' => true,
					'controls'    => true,
					'preload'     => true,
					'poster'      => true,
					'muted'       => true,
					'loop'        => true,
					'style'       => true,
				),
				'track' => array(
					'kind'    => true,
					'srclang' => true,
					'label'   => true,
					'src'     => true,
				),
			)
		);
	}

	/**
	 * Enqueues Plyr, hls.js and this plugin's player script/styles, once
	 * per request and only when a Nahnu Player is actually rendered.
	 * The editor preview skips the scripts (it only shows the poster).
	 */
	private static function ensure_local_player_assets() {
		if ( self::$local_player_assets_enqueued ) {
			return;
		}
		self::$local_player_assets_enqueued = true;
		self::enqueue_local_player_assets();
	}

	/**
	 * Enqueues everything the Nahnu Player needs: Plyr, hls.js, the
	 * player script and styles, the brand-color CSS and the script's
	 * settings. Used for real pages (on demand, from ensure_local_player_assets())
	 * and for the block editor canvas (Nahnu_Video_Blocks::enqueue_editor_canvas_assets()),
	 * where the preview's player is made playable.
	 */
	public static function enqueue_local_player_assets() {
		wp_enqueue_style( 'nahnu-video-frontend', NAHNU_VIDEO_URL . 'assets/css/frontend.css', array(), nahnu_video_asset_version( 'assets/css/frontend.css' ) );
		wp_enqueue_style( 'nahnu-video-plyr', NAHNU_VIDEO_URL . 'assets/vendor/plyr/plyr.css', array(), '3.8.5' );
		wp_enqueue_style( 'nahnu-video-local-player', NAHNU_VIDEO_URL . 'assets/css/local-player.css', array( 'nahnu-video-plyr', 'nahnu-video-frontend' ), nahnu_video_asset_version( 'assets/css/local-player.css' ) );
		wp_add_inline_style( 'nahnu-video-local-player', self::local_player_inline_css() );

		wp_enqueue_script( 'nahnu-video-hls', NAHNU_VIDEO_URL . 'assets/vendor/hls/hls.min.js', array(), '1.6.13', true );
		wp_enqueue_script( 'nahnu-video-plyr', NAHNU_VIDEO_URL . 'assets/vendor/plyr/plyr.min.js', array(), '3.8.5', true );
		wp_enqueue_script( 'nahnu-video-local-player', NAHNU_VIDEO_URL . 'assets/js/local-player.js', array( 'nahnu-video-hls', 'nahnu-video-plyr' ), nahnu_video_asset_version( 'assets/js/local-player.js' ), true );
		wp_localize_script(
			'nahnu-video-local-player',
			'NahnuVideoPlayerConfig',
			array(
				'iconUrl'    => NAHNU_VIDEO_URL . 'assets/vendor/plyr/plyr.svg',
				/**
				 * Filters the URL of Google's Cast sender script, loaded by
				 * local-player.js only when Chromecast is on (Settings →
				 * Player) and only in browsers that can cast. Google requires
				 * loading it from its own server.
				 *
				 * @param string $url
				 */
				'castSdkUrl' => ( Nahnu_Video_Settings::get( 'nahnu_cast', false ) && ! is_admin() )
					? (string) apply_filters( 'nahnu_video_cast_sdk_url', 'https://www.gstatic.com/cv/js/sender/v1/cast_sender.js?loadCastFramework=1' )
					: '',
				'i18n'       => array(
					'auto'     => __( 'Auto', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'play'     => __( 'Play', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'pause'    => __( 'Pause', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'mute'     => __( 'Mute', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'unmute'   => __( 'Unmute', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'settings' => __( 'Settings', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'speed'    => __( 'Speed', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'quality'  => __( 'Quality', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'captions' => __( 'Captions', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'enterFullscreen' => __( 'Enter fullscreen', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'exitFullscreen'  => __( 'Exit fullscreen', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'cast'            => __( 'Cast to a device', 'nahnu-video-for-bunny-stream-bunny-net' ),
					/* translators: %s: name of the Chromecast device, e.g. "Living Room TV" */
					'castingTo'       => __( 'Playing on %s', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'castingGeneric'  => __( 'Playing on your TV', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'castStop'        => __( 'Stop casting', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'castPlayPause'   => __( 'Play / pause on TV', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'castError'       => __( 'This video could not be cast. The Pull Zone may be blocking requests from the TV (CORS or Token Authentication).', 'nahnu-video-for-bunny-stream-bunny-net' ),
				),
			)
		);
	}

	/**
	 * playlist.js (thumbnail click switches the player), for the editor
	 * canvas, where render-time enqueueing doesn't reach.
	 */
	public static function enqueue_playlist_script() {
		wp_enqueue_script( 'nahnu-video-playlist', NAHNU_VIDEO_URL . 'assets/js/playlist.js', array(), nahnu_video_asset_version( 'assets/js/playlist.js' ), true );
	}

	/**
	 * Settings → Player Branding, written into the CSS variables Plyr is
	 * themed with, scoped to this plugin's players only.
	 *
	 * @return string CSS.
	 */
	public static function local_player_inline_css() {
		$settings = Nahnu_Video_Settings::get_all();
		$vars     = array(
			'--nahnu-player-key-color'           => $settings['player_key_color'],
			'--nahnu-player-control-color'       => $settings['player_control_color'],
			'--nahnu-player-control-color-hover' => $settings['player_control_color'],
			'--nahnu-player-captions-text'       => $settings['captions_font_color'],
			'--nahnu-player-captions-background' => $settings['captions_background'],
		);
		$css = '';
		foreach ( $vars as $name => $value ) {
			$value = sanitize_hex_color( (string) $value );
			if ( $value ) {
				$css .= $name . ':' . $value . ';';
			}
		}
		return $css ? '.nahnu-local-player,.nahnu-local-player-card{' . $css . '}' : '';
	}

	/**
	 * Whether this render is for the block editor's live preview, which
	 * arrives through WordPress's REST block-renderer endpoint
	 * (<ServerSideRender>) rather than a real page view. The markup is
	 * kept the same as the front end apart from two things that only
	 * make sense on a real page: images aren't lazy-loaded (the editor
	 * canvas is an iframe, and a lazy image there can sit unloaded
	 * until the canvas is scrolled, which reads as "broken"), and the
	 * hover-preview <video> is left out (hover-preview.js never runs in
	 * the editor, so nothing would ever play it).
	 *
	 * @return bool
	 */
	public static function is_editor_preview() {
		if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
			return false;
		}
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';

		/**
		 * Filters whether the current render is treated as a block
		 * editor preview.
		 *
		 * @param bool $is_preview
		 */
		return (bool) apply_filters( 'nahnu_video_is_editor_preview', false !== strpos( $request_uri, 'block-renderer' ) );
	}

	/**
	 * The thumbnail URL to put in an <img>: the CDN URL on the front end,
	 * a locally cached copy in the block editor preview (see
	 * Nahnu_Video_Thumbnail_Cache for why).
	 *
	 * @param array $video Resolved video data.
	 * @return string
	 */
	private static function thumbnail_src( array $video ) {
		if ( ! self::is_editor_preview() || empty( $video['thumbnail'] ) ) {
			return $video['thumbnail'];
		}
		$thumb_fn = ! empty( $video['post_id'] ) ? get_post_meta( $video['post_id'], Nahnu_Video_Sync::META_THUMBNAIL_FILENAME, true ) : '';
		return Nahnu_Video_Thumbnail_Cache::editor_src( $video['guid'], $thumb_fn ?: 'thumbnail.jpg', $video['thumbnail'] );
	}

	/**
	 * Registers frontend.css, but only actually prints it if a video is
	 * rendered on the page. JavaScript is only enqueued when Settings →
	 * Hover Preview is turned on (off by default), otherwise the embed
	 * stays a plain iframe with nothing layered on it, and there's
	 * nothing for a script to do.
	 */
	private static function ensure_assets() {
		if ( self::$assets_enqueued ) {
			return;
		}
		self::$assets_enqueued = true;

		wp_enqueue_style(
			'nahnu-video-frontend',
			NAHNU_VIDEO_URL . 'assets/css/frontend.css',
			array(),
			nahnu_video_asset_version( 'assets/css/frontend.css' )
		);

		if ( Nahnu_Video_Settings::get( 'hover_preview', false ) ) {
			wp_enqueue_script(
				'nahnu-video-hover-preview',
				NAHNU_VIDEO_URL . 'assets/js/hover-preview.js',
				array(),
				nahnu_video_asset_version( 'assets/js/hover-preview.js' ),
				true
			);
		}
	}

	/**
	 * Registers playlist.js, only when a [bunny_playlist]/"Nahnu Video
	 * Playlist" block is actually on the page, unlike frontend.css
	 * (needed for every single/grid embed too) this script only does
	 * anything on a page that has a playlist's main player + grid on
	 * it, so it stays out of every page that doesn't.
	 */
	private static function ensure_playlist_assets() {
		if ( self::$playlist_assets_enqueued ) {
			return;
		}
		self::$playlist_assets_enqueued = true;

		wp_enqueue_script(
			'nahnu-video-playlist',
			NAHNU_VIDEO_URL . 'assets/js/playlist.js',
			array(),
			nahnu_video_asset_version( 'assets/js/playlist.js' ),
			true
		);
	}

	/**
	 * Renders a single video: a plain iframe, full stop. Bunny's own
	 * player, exactly as pasting Bunny's own embed code would produce.
	 * Nothing is ever layered on or near it.
	 *
	 * @param array $atts {
	 *     @type string $id             Required. nahnu_video post ID or raw Bunny GUID.
	 *     @type string $label          Optional. Short corner badge text, e.g. "NEW".
	 *     @type string $label_position top-left | top-right (default top-right).
	 *     @type string $note           Optional. Short note/callout text.
	 *     @type string $note_position  top-left | top-right | bottom-left | bottom-right | bottom-banner.
	 *     @type bool   $autoplay       Overrides the global autoplay setting.
	 *     @type bool   $preload        Overrides the global preload setting.
	 *     @type string $class          Extra CSS class(es) on the wrapper.
	 * }
	 * @return string HTML. Empty string (with an admin-only notice) if the video can't be found.
	 */
	public static function render_video( array $atts ) {
		self::ensure_assets();

		$defaults = array(
			'id'             => '',
			'label'          => '',
			'label_position' => 'top-right',
			'note'           => '',
			'note_position'  => 'top-right',
			'autoplay'       => null,
			'preload'        => null,
			'class'          => '',
		);
		$atts = wp_parse_args( $atts, $defaults );

		/**
		 * Filters a single video's render attributes before it's resolved
		 * and drawn.
		 *
		 * @param array $atts Render attributes, same shape [bunny_video] accepts.
		 */
		$atts = apply_filters( 'nahnu_video_render_args', $atts );

		$video = Nahnu_Video_Data::resolve_video( $atts['id'] );

		if ( empty( $video['found'] ) ) {
			return self::not_found_notice( $atts['id'] );
		}

		/**
		 * Fires right before a single video's markup is built.
		 *
		 * @param array $video Resolved video data (see Nahnu_Video_Data::resolve_video()).
		 * @param array $atts  Render attributes.
		 */
		do_action( 'nahnu_video_before_render', $video, $atts );

		$html = self::build_video_markup( $video, $atts );

		/**
		 * Filters the final HTML for a single video.
		 *
		 * @param string $html  The rendered video markup.
		 * @param array  $video Resolved video data.
		 * @param array  $atts  Render attributes.
		 */
		return apply_filters( 'nahnu_video_html', $html, $video, $atts );
	}

	/**
	 * Renders a responsive 1–6 column grid of videos, optionally
	 * filtered by category/tag.
	 *
	 * @param array $atts {
	 *     @type int    $columns  1–6. Falls back to the global default.
	 *     @type string $category Category slug filter.
	 *     @type string $tag      Tag slug filter.
	 *     @type int    $count    Max videos.
	 *     @type string $orderby  date | title | views.
	 *     @type string $order    ASC | DESC.
	 *     @type string $class    Extra CSS class(es) on the wrapper.
	 * }
	 * @return string HTML.
	 */
	public static function render_grid( array $atts ) {
		self::ensure_assets();

		$defaults = array(
			'ids'            => '', // Comma-separated post IDs, manually picked videos, bypassing the category/tag query entirely when set.
			'columns'        => Nahnu_Video_Settings::get( 'default_columns', 3 ),
			'columns_tablet' => Nahnu_Video_Settings::get( 'default_columns_tablet', 2 ),
			'columns_mobile' => Nahnu_Video_Settings::get( 'default_columns_mobile', 1 ),
			'category'       => '',
			'tag'            => '',
			'count'          => 9,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'class'          => '',
		);
		$atts = wp_parse_args( $atts, $defaults );

		/** @see nahnu_video_render_args, same purpose, for [bunny_grid]. */
		$atts = apply_filters( 'nahnu_video_grid_render_args', $atts );

		$columns        = min( 6, max( 1, (int) $atts['columns'] ) );
		$columns_tablet = min( 6, max( 1, (int) $atts['columns_tablet'] ) );
		$columns_mobile = min( 6, max( 1, (int) $atts['columns_mobile'] ) );

		// A manually picked video list (from the Shortcode Generator's
		// grid builder, or a hand-written "ids" attribute) always wins
		// over category/tag filtering, those are two different ways to
		// choose the same thing, so honoring both at once would be
		// ambiguous about which takes priority.
		if ( ! empty( $atts['ids'] ) ) {
			$post_ids = Nahnu_Video_Data::get_videos_by_ids( $atts['ids'] );
		} else {
			$post_ids = Nahnu_Video_Data::query_videos(
				array(
					'category' => $atts['category'],
					'tag'      => $atts['tag'],
					'count'    => $atts['count'],
					'orderby'  => $atts['orderby'],
					'order'    => $atts['order'],
				)
			);
		}

		if ( empty( $post_ids ) ) {
			return '<p class="nahnu-video-empty">' . esc_html__( 'No videos found.', 'nahnu-video-for-bunny-stream-bunny-net' ) . '</p>';
		}

		$extra_class = sanitize_html_class( $atts['class'] );
		$style       = sprintf(
			'--nahnu-cols:%1$d;--nahnu-cols-tablet:%2$d;--nahnu-cols-mobile:%3$d;',
			$columns,
			$columns_tablet,
			$columns_mobile
		);

		$html  = '<div class="nahnu-video-grid ' . esc_attr( $extra_class ) . '" style="' . esc_attr( $style ) . '">';
		foreach ( $post_ids as $post_id ) {
			$video = Nahnu_Video_Data::resolve_video( (string) $post_id );
			if ( ! empty( $video['found'] ) ) {
				$html .= '<div class="nahnu-video-grid-item">' . self::build_video_markup( $video, array(), true ) . self::build_caption( $video ) . '</div>';
			}
		}
		$html .= '</div>';

		/**
		 * Filters the final HTML for a [bunny_grid] output.
		 *
		 * @param string $html     The rendered grid markup.
		 * @param int[]  $post_ids Post IDs included in the grid.
		 * @param array  $atts     Render attributes.
		 */
		return apply_filters( 'nahnu_video_grid_html', $html, $post_ids, $atts );
	}

	/**
	 * Title/meta caption shown beneath each iframe in a grid.
	 *
	 * @param array $video
	 * @return string
	 */
	private static function build_caption( array $video ) {
		if ( empty( $video['title'] ) ) {
			return '';
		}
		return '<div class="nahnu-video-caption">' . esc_html( $video['title'] ) . '</div>';
	}

	/**
	 * Renders a "playlist": one live main player, plus a grid of
	 * thumbnails below it. Clicking a thumbnail swaps the main
	 * player's iframe to that video (playlist.js), the way a YouTube
	 * playlist sidebar works, rather than each grid item being its own
	 * separate embed. Only ever one live iframe exists on the page for
	 * this component, same principle as the click-to-load hover-
	 * preview cards: never more than one real Bunny embed doing
	 * anything at once for one visual unit.
	 *
	 * @param array $atts {
	 *     @type string $ids      Comma-separated post IDs, overrides category/tag when set.
	 *     @type string $category Category slug filter.
	 *     @type string $tag      Tag slug filter.
	 *     @type int    $count    Max videos. Default 9.
	 *     @type string $orderby  date | title | views.
	 *     @type string $order    ASC | DESC.
	 *     @type int    $columns  1–6 for the thumbnail grid. Falls back to the global default.
	 *     @type string $class    Extra CSS class(es) on the wrapper.
	 * }
	 * @return string HTML.
	 */
	public static function render_playlist( array $atts ) {
		self::ensure_assets();
		self::ensure_playlist_assets();

		$defaults = array(
			'ids'            => '',
			'columns'        => Nahnu_Video_Settings::get( 'default_columns', 3 ),
			'columns_tablet' => Nahnu_Video_Settings::get( 'default_columns_tablet', 2 ),
			'columns_mobile' => Nahnu_Video_Settings::get( 'default_columns_mobile', 1 ),
			'category'       => '',
			'tag'            => '',
			'count'          => 9,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'class'          => '',
		);
		$atts = wp_parse_args( $atts, $defaults );

		/** @see nahnu_video_render_args, same purpose, for [bunny_playlist]. */
		$atts = apply_filters( 'nahnu_video_playlist_render_args', $atts );

		$columns        = min( 6, max( 1, (int) $atts['columns'] ) );
		$columns_tablet = min( 6, max( 1, (int) $atts['columns_tablet'] ) );
		$columns_mobile = min( 6, max( 1, (int) $atts['columns_mobile'] ) );

		if ( ! empty( $atts['ids'] ) ) {
			$post_ids = Nahnu_Video_Data::get_videos_by_ids( $atts['ids'] );
		} else {
			$post_ids = Nahnu_Video_Data::query_videos(
				array(
					'category' => $atts['category'],
					'tag'      => $atts['tag'],
					'count'    => $atts['count'],
					'orderby'  => $atts['orderby'],
					'order'    => $atts['order'],
				)
			);
		}

		$videos = array();
		foreach ( $post_ids as $post_id ) {
			$video = Nahnu_Video_Data::resolve_video( (string) $post_id );
			if ( ! empty( $video['found'] ) ) {
				$videos[] = $video;
			}
		}

		if ( empty( $videos ) ) {
			return '<p class="nahnu-video-empty">' . esc_html__( 'No videos found.', 'nahnu-video-for-bunny-stream-bunny-net' ) . '</p>';
		}

		// The first video in the resolved order plays by default, the
		// same convention a real playlist follows: whatever's first in
		// the tracklist is what starts playing until someone picks
		// something else.
		$current = $videos[0];

		$use_local_player = ( 'nahnu' === self::player_mode( $atts ) ) && ! empty( $current['hls'] );
		if ( $use_local_player ) {
			self::ensure_local_player_assets();
		}

		$extra_class = sanitize_html_class( $atts['class'] );
		$grid_style  = sprintf(
			'--nahnu-cols:%1$d;--nahnu-cols-tablet:%2$d;--nahnu-cols-mobile:%3$d;',
			$columns,
			$columns_tablet,
			$columns_mobile
		);

		ob_start();
		?>
		<div class="nahnu-video-playlist <?php echo esc_attr( $extra_class ); ?>">
			<?php if ( $use_local_player ) : ?>
				<?php $main_options = self::local_player_options( $current, self::playlist_embed_params( $current, false ) ); ?>
				<div class="nahnu-video-wrap nahnu-playlist-player nahnu-local-player" style="position:relative;aspect-ratio:16/9;width:100%;" data-nahnu-player="<?php echo esc_attr( wp_json_encode( $main_options ) ); ?>" data-error-text="<?php esc_attr_e( 'This video could not be played.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>">
					<?php self::local_video_tag( $main_options ); ?>
				</div>
			<?php else : ?>
			<div class="nahnu-video-wrap nahnu-playlist-player" style="position:relative;aspect-ratio:16/9;width:100%;">
				<iframe class="nahnu-playlist-iframe" src="<?php echo esc_url( self::playlist_iframe_src( $current ) ); ?>" style="border:none;position:absolute;top:0;inset-inline-start:0;height:100%;width:100%;" allow="accelerometer; gyroscope; autoplay; encrypted-media; picture-in-picture;" allowfullscreen></iframe>
			</div>
			<?php endif; ?>

			<?php if ( $current['title'] ) : ?>
				<div class="nahnu-playlist-now-playing"><?php echo esc_html( $current['title'] ); ?></div>
			<?php endif; ?>

			<div class="nahnu-playlist-grid" style="<?php echo esc_attr( $grid_style ); ?>">
				<?php foreach ( $videos as $index => $video ) : ?>
					<button
						type="button"
						class="nahnu-playlist-item<?php echo ( 0 === $index ) ? ' is-active' : ''; ?>"
						<?php if ( $use_local_player ) : ?>
						data-nahnu-player="<?php echo esc_attr( wp_json_encode( self::local_player_options( $video, self::playlist_embed_params( $video, true ) ) ) ); ?>"
						<?php else : ?>
						data-iframe-src="<?php echo esc_url( self::playlist_iframe_src( $video, true ) ); ?>"
						<?php endif; ?>
						data-title="<?php echo esc_attr( $video['title'] ); ?>"
					>
						<span class="nahnu-video-wrap" style="position:relative;aspect-ratio:16/9;width:100%;display:block;">
							<?php if ( $video['thumbnail'] ) : ?>
								<img class="nahnu-playlist-thumb" src="<?php echo esc_url( self::thumbnail_src( $video ) ); ?>" alt=""<?php if ( ! self::is_editor_preview() ) : ?> loading="lazy"<?php endif; ?>>
							<?php endif; ?>
							<?php if ( $video['duration'] ) : ?>
								<span class="nahnu-playlist-duration"><?php echo esc_html( self::format_duration( $video['duration'] ) ); ?></span>
							<?php endif; ?>
						</span>
						<?php if ( $video['title'] ) : ?>
							<span class="nahnu-playlist-item-title"><?php echo esc_html( $video['title'] ); ?></span>
						<?php endif; ?>
					</button>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
		$html = trim( ob_get_clean() );

		/**
		 * Filters the final HTML for a [bunny_playlist] output.
		 *
		 * @param string $html   The rendered playlist markup.
		 * @param array  $videos Resolved video data for every item, in display order.
		 * @param array  $atts   Render attributes.
		 */
		return apply_filters( 'nahnu_video_playlist_html', $html, $videos, $atts );
	}

	/**
	 * Builds one video's embed URL for use inside a playlist, sharing
	 * the exact same Settings-driven parameters (autoplay, loop,
	 * muted, and so on) every other embed on the site already uses,
	 * just without the shortcode-level label/note/per-embed overrides
	 * [bunny_video] supports, a playlist item doesn't have anywhere to
	 * carry those per-video attributes from.
	 *
	 * @param array $video          Resolved video data.
	 * @param bool  $force_autoplay True for a grid item's data-iframe-src:
	 *                              picking it is a real click, the same
	 *                              user gesture the hover-preview cards
	 *                              use to justify forcing autoplay on
	 *                              their own click-to-reveal iframe.
	 *                              False for the initial main player,
	 *                              which follows the site's own Autoplay
	 *                              setting like any other first-load embed.
	 * @return string
	 */
	private static function playlist_iframe_src( array $video, $force_autoplay = false ) {
		$params = self::playlist_embed_params( $video, $force_autoplay );

		return add_query_arg(
			array(
				'autoplay'         => $params['autoplay'] ? 'true' : 'false',
				'loop'             => $params['loop'] ? 'true' : 'false',
				'muted'            => $params['muted'] ? 'true' : 'false',
				'preload'          => $params['preload'] ? 'true' : 'false',
				'responsive'       => $params['responsive'] ? 'true' : 'false',
				'chromecast'       => $params['chromecast'] ? 'true' : 'false',
				'disableAirplay'   => $params['disable_airplay'] ? 'true' : 'false',
				'showSpeed'        => $params['show_speed'] ? 'true' : 'false',
				'rememberPosition' => $params['remember_position'] ? 'true' : 'false',
				'compactControls'  => $params['compact_controls'] ? 'true' : 'false',
			),
			$video['iframe']
		);
	}

	/**
	 * The resolved playback params for one playlist item, shared by the
	 * iframe URL and the Nahnu Player options.
	 *
	 * @param array $video
	 * @param bool  $force_autoplay
	 * @return array
	 */
	private static function playlist_embed_params( array $video, $force_autoplay = false ) {
		$settings = Nahnu_Video_Settings::get_all();

		$preload_override = ( ! empty( $video['post_id'] ) ) ? get_post_meta( $video['post_id'], '_nahnu_video_preload_override', true ) : '';
		$preload          = ( '' !== $preload_override ) ? (bool) $preload_override : (bool) $settings['preload'];

		$params = apply_filters(
			'nahnu_video_embed_params',
			array(
				'autoplay'          => $force_autoplay ? true : (bool) $settings['autoplay'],
				'preload'           => $preload,
				'loop'              => (bool) $settings['loop'],
				'muted'             => (bool) $settings['muted'],
				'responsive'        => (bool) $settings['responsive'],
				'chromecast'        => (bool) $settings['chromecast'],
				'disable_airplay'   => (bool) $settings['disable_airplay'],
				'show_speed'        => (bool) $settings['show_speed'],
				'remember_position' => (bool) $settings['remember_position'],
				'compact_controls'  => (bool) $settings['compact_controls'],
			),
			$video,
			array( 'context' => 'playlist' )
		);

		return $params;
	}

	/**
	 * @param int $seconds
	 * @return string e.g. "3:12", "0:45"
	 */
	private static function format_duration( $seconds ) {
		$seconds = max( 0, (int) $seconds );
		$minutes = floor( $seconds / 60 );
		$remain  = $seconds % 60;
		return sprintf( '%d:%02d', $minutes, $remain );
	}

	/**
	 * The actual markup shared by both a standalone video and a grid
	 * item: a 16:9 landscape aspect-ratio box (CSS aspect-ratio
	 * property, not the older percentage padding-top hack, which could
	 * be squashed out of shape by a flex/grid parent).
	 *
	 * With Hover Preview off (default): nothing but a plain iframe.
	 * That is the entire thing, no cover, no overlay of any kind
	 * sitting on or near the iframe. Every earlier attempt at layering
	 * something on this live iframe ended up interfering with clicks
	 * actually reaching Bunny's own player controls.
	 *
	 * With Hover Preview on: a thumbnail image, a muted looping
	 * preview `<video>` that crossfades in on hover, and a play
	 * button, no iframe yet at all. hover-preview.js swaps this whole
	 * card out for the real iframe on click. The preview clip and the
	 * live iframe are never both on the page at the same time, which
	 * is what actually avoids the click-interference problem, a
	 * pointer-events:none layer sitting on TOP of an already-live
	 * iframe was tried and still caused problems; removing the iframe
	 * from the equation entirely until the click happens is what
	 * doesn't.
	 *
	 * @param array $video       Resolved video data from Nahnu_Video_Data::resolve_video().
	 * @param array $atts        Overlay attributes (empty array when called from a grid item).
	 * @param bool  $is_grid_item No note overlay in dense grids, to reduce clutter.
	 * @return string
	 */
	private static function build_video_markup( array $video, array $atts = array(), $is_grid_item = false ) {
		$settings = Nahnu_Video_Settings::get_all();

		$autoplay = isset( $atts['autoplay'] ) && null !== $atts['autoplay'] ? (bool) $atts['autoplay'] : (bool) $settings['autoplay'];

		// Preload resolution order: shortcode/block attribute, then a
		// per-video override saved from Video Control's edit modal, then
		// the site-wide setting.
		if ( isset( $atts['preload'] ) && null !== $atts['preload'] ) {
			$preload = (bool) $atts['preload'];
		} else {
			$preload_override = ( ! empty( $video['post_id'] ) ) ? get_post_meta( $video['post_id'], '_nahnu_video_preload_override', true ) : '';
			$preload           = ( '' !== $preload_override ) ? (bool) $preload_override : (bool) $settings['preload'];
		}

		// Label colors: shortcode/block attribute wins, then a per-video
		// override saved from Video Control's edit modal, then the
		// site-wide default from Settings.
		$label_bg = $atts['label_bg'] ?? '';
		if ( empty( $label_bg ) && ! empty( $video['post_id'] ) ) {
			$label_bg = get_post_meta( $video['post_id'], '_nahnu_video_label_bg_color', true );
		}
		if ( empty( $label_bg ) ) {
			$label_bg = $settings['label_bg_color'];
		}

		$label_color = $atts['label_color'] ?? '';
		if ( empty( $label_color ) && ! empty( $video['post_id'] ) ) {
			$label_color = get_post_meta( $video['post_id'], '_nahnu_video_label_text_color', true );
		}
		if ( empty( $label_color ) ) {
			$label_color = $settings['label_text_color'];
		}
		$atts['label_bg']    = $label_bg;
		$atts['label_color'] = $label_color;

		/**
		 * Filters the resolved embed params right before they're baked
		 * into the iframe's src, server-side.
		 *
		 * @param array $params {
		 *     @type bool $autoplay
		 *     @type bool $preload
		 *     @type bool $loop
		 *     @type bool $muted
		 *     @type bool $responsive
		 *     @type bool $chromecast
		 *     @type bool $disable_airplay
		 *     @type bool $show_speed
		 *     @type bool $remember_position
		 *     @type bool $compact_controls
		 * }
		 * @param array $video Resolved video data.
		 * @param array $atts  Render attributes.
		 */
		$params = apply_filters(
			'nahnu_video_embed_params',
			array(
				'autoplay'          => $autoplay,
				'preload'           => $preload,
				'loop'              => (bool) $settings['loop'],
				'muted'             => (bool) $settings['muted'],
				'responsive'        => (bool) $settings['responsive'],
				'chromecast'        => (bool) $settings['chromecast'],
				'disable_airplay'   => (bool) $settings['disable_airplay'],
				'show_speed'        => (bool) $settings['show_speed'],
				'remember_position' => (bool) $settings['remember_position'],
				'compact_controls'  => (bool) $settings['compact_controls'],
			),
			$video,
			$atts
		);

		// Built once, server-side, exactly like the reference player
		// page's own signed-URL builder. No JavaScript ever touches
		// this; it's the iframe's real, final src from the moment the
		// page renders.
		$iframe_src = add_query_arg(
			array(
				'autoplay'         => $params['autoplay'] ? 'true' : 'false',
				'loop'             => $params['loop'] ? 'true' : 'false',
				'muted'            => $params['muted'] ? 'true' : 'false',
				'preload'          => $params['preload'] ? 'true' : 'false',
				'responsive'       => $params['responsive'] ? 'true' : 'false',
				'chromecast'       => $params['chromecast'] ? 'true' : 'false',
				'disableAirplay'   => $params['disable_airplay'] ? 'true' : 'false',
				'showSpeed'        => $params['show_speed'] ? 'true' : 'false',
				'rememberPosition' => $params['remember_position'] ? 'true' : 'false',
				'compactControls'  => $params['compact_controls'] ? 'true' : 'false',
			),
			$video['iframe']
		);

		// A second, click-only URL: the click that reveals this iframe
		// IS the user's play action, so it should actually start
		// playing rather than land on Bunny's own paused poster a
		// second time and need a second, separate click on Bunny's
		// internal play button. `autoplay` is Bunny's own documented
		// embed parameter (bunny.net/docs/stream/embedding), this
		// isn't a workaround or custom playback trigger of any kind,
		// it's the same parameter every other embed on this page
		// already uses, just forced true for this one case regardless
		// of the site-wide Autoplay setting, since a real click already
		// happened. The always-visible iframe path below (Hover
		// Preview off) is untouched and keeps following that setting
		// exactly as before.
		$iframe_src_on_click = add_query_arg( 'autoplay', 'true', $iframe_src );

		$wrapper_classes = array( 'nahnu-video-wrap' );
		if ( ! empty( $atts['class'] ) ) {
			$wrapper_classes[] = sanitize_html_class( $atts['class'] );
		}

		$use_local_player = ( 'nahnu' === self::player_mode( $atts ) ) && ! empty( $video['hls'] );
		$local_options    = $use_local_player ? self::local_player_options( $video, $params ) : array();
		if ( $use_local_player ) {
			self::ensure_local_player_assets();
		}

		// Both a real preview clip (preview_hq is generated for every
		// processed video, but resolve_video() still returns '' for
		// one that isn't found/synced) and a thumbnail to show before
		// the click have to exist, on top of the setting itself being
		// on, otherwise there's nothing to show but a blank card, so
		// this falls back to the plain-iframe-immediately behavior.
		$show_hover_preview = (bool) $settings['hover_preview']
			&& ! ( $use_local_player && self::is_editor_preview() ) // In the editor, the Nahnu Player itself is shown, ready to play.
			&& ! empty( $video['thumbnail'] )
			&& ( ! empty( $video['preview_hq_webm'] ) || ! empty( $video['preview_hq_mp4'] ) );

		if ( $show_hover_preview ) {
			$wrapper_classes[] = 'has-hover-preview';
		}

		ob_start();
		?>
		<div class="<?php echo esc_attr( implode( ' ', $wrapper_classes ) ); ?><?php echo ( $use_local_player && ! $show_hover_preview ) ? ' nahnu-local-player' : ''; ?><?php echo ( $use_local_player && $show_hover_preview ) ? ' nahnu-local-player-card' : ''; ?>" style="position:relative;aspect-ratio:16/9;width:100%;"
			<?php if ( $use_local_player ) : ?>
				data-nahnu-player="<?php echo esc_attr( wp_json_encode( $local_options ) ); ?>"
				data-error-text="<?php esc_attr_e( 'This video could not be played.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>"
			<?php endif; ?>
			<?php if ( $show_hover_preview && ! $use_local_player ) : ?>
				data-iframe-src="<?php echo esc_url( $iframe_src_on_click ); ?>"
				data-iframe-allow="accelerometer; gyroscope; autoplay; encrypted-media; picture-in-picture"
			<?php endif; ?>
		>
			<?php if ( $show_hover_preview ) : ?>
				<img class="nahnu-video-hover-cover" src="<?php echo esc_url( self::thumbnail_src( $video ) ); ?>" alt=""<?php if ( ! self::is_editor_preview() ) : ?> loading="lazy"<?php endif; ?>>
				<?php if ( ! self::is_editor_preview() ) : ?>
				<video class="nahnu-video-hover-preview" muted loop playsinline preload="none" aria-hidden="true" tabindex="-1">
					<?php if ( ! empty( $video['preview_hq_webm'] ) ) : ?>
						<source src="<?php echo esc_url( $video['preview_hq_webm'] ); ?>" type="video/webm">
					<?php endif; ?>
					<?php if ( ! empty( $video['preview_hq_mp4'] ) ) : ?>
						<source src="<?php echo esc_url( $video['preview_hq_mp4'] ); ?>" type="video/mp4">
					<?php endif; ?>
				</video>
				<?php endif; ?>
				<button type="button" class="nahnu-video-hover-play" aria-label="<?php esc_attr_e( 'Play video', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>">
					<?php if ( $use_local_player ) : ?>
						<svg width="18" height="18" viewBox="0 0 18 18" fill="currentColor" aria-hidden="true"><path d="M15.562 8.1 3.87.225C3.052-.337 2 .225 2 1.125v15.75c0 .9 1.052 1.462 1.87.9L15.563 9.9c.584-.45.584-1.35 0-1.8"/></svg>
					<?php else : ?>
						<svg width="22" height="22" viewBox="0 0 24 24" fill="#fff"><path d="M6 4l14 8-14 8V4z"/></svg>
					<?php endif; ?>
				</button>

			<?php elseif ( $use_local_player ) : ?>
				<?php self::local_video_tag( $local_options ); ?>
			<?php else : ?>
				<iframe src="<?php echo esc_url( $iframe_src ); ?>" loading="lazy" style="border:none;position:absolute;top:0;inset-inline-start:0;height:100%;width:100%;" allow="accelerometer; gyroscope; autoplay; encrypted-media; picture-in-picture;" allowfullscreen></iframe>
			<?php endif; ?>

			<?php if ( ! empty( $atts['label'] ) ) : ?>
				<span class="nahnu-video-label pos-<?php echo esc_attr( sanitize_html_class( $atts['label_position'] ) ); ?>" style="background:<?php echo esc_attr( $atts['label_bg'] ); ?>;color:<?php echo esc_attr( $atts['label_color'] ); ?>;">
					<?php echo esc_html( $atts['label'] ); ?>
				</span>
			<?php endif; ?>

			<?php if ( ! empty( $atts['note'] ) && ! $is_grid_item ) : ?>
				<span class="nahnu-video-note pos-<?php echo esc_attr( sanitize_html_class( $atts['note_position'] ) ); ?>">
					<?php echo esc_html( $atts['note'] ); ?>
				</span>
			<?php endif; ?>
		</div>
		<?php
		return trim( ob_get_clean() );
	}

	/**
	 * Shown in place of a video when the given ID/GUID doesn't resolve
	 * to anything.
	 *
	 * @param string $id_or_guid
	 * @return string
	 */
	private static function not_found_notice( $id_or_guid ) {
		return '<p class="nahnu-video-not-found">' .
			sprintf(
				/* translators: %s: the video ID or GUID that was used in the shortcode/block */
				esc_html__( 'Video "%s" could not be found.', 'nahnu-video-for-bunny-stream-bunny-net' ),
				esc_html( $id_or_guid )
			) .
			'</p>';
	}
}
