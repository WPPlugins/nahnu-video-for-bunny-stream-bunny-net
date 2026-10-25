<?php
/**
 * Shortcode Generator, pick a video (or videos, for a grid), set every
 * available option through real controls, see a live preview, and copy
 * the exact shortcode it produces.
 *
 * The live preview and the copied shortcode are guaranteed to match
 * because both are driven by the same parameter names this class's
 * AJAX handler feeds straight into Nahnu_Video_Render, there's no
 * separate "preview renderer" reimplementing the real one.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nahnu_Video_Generator_Page {

	const PAGE_SLUG = 'nahnu-video-generator';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'wp_ajax_nahnu_video_generator_preview', array( __CLASS__, 'ajax_preview' ) );
	}

	public static function register_menu() {
		add_submenu_page(
			'edit.php?post_type=' . Nahnu_Video_Post_Type::POST_TYPE,
			__( 'Shortcode Generator', 'nahnu-video-for-bunny-stream-bunny-net' ),
			__( 'Shortcode Generator', 'nahnu-video-for-bunny-stream-bunny-net' ),
			'edit_posts',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * @param string $hook_suffix
	 */
	public static function enqueue_assets( $hook_suffix ) {
		if ( strpos( $hook_suffix, self::PAGE_SLUG ) === false ) {
			return;
		}

		// Reuses Video Control's design system (.nahnu-vc-* classes) for
		// visual consistency between the two custom admin pages, plus a
		// small stylesheet of its own for the parts unique to this page.
		wp_enqueue_style( 'nahnu-video-control', NAHNU_VIDEO_URL . 'assets/css/video-control.css', array(), nahnu_video_asset_version( 'assets/css/video-control.css' ) );
		wp_enqueue_style( 'nahnu-video-generator', NAHNU_VIDEO_URL . 'assets/css/generator.css', array( 'nahnu-video-control' ), nahnu_video_asset_version( 'assets/css/generator.css' ) );

		// The live preview renders real [bunny_video]/[bunny_grid] output,
		// so it needs the actual front-end stylesheet to look right. No
		// script is needed, the embed is a plain iframe with nothing
		// layered on it.
		wp_enqueue_style( 'nahnu-video-frontend', NAHNU_VIDEO_URL . 'assets/css/frontend.css', array(), nahnu_video_asset_version( 'assets/css/frontend.css' ) );

		// The playlist preview is real [bunny_playlist] output too, so
		// its thumbnail click-to-switch needs the same script the
		// front end uses. render_video and render_grid's previews
		// still need no script at all, plain iframes.
		wp_enqueue_script( 'nahnu-video-playlist', NAHNU_VIDEO_URL . 'assets/js/playlist.js', array(), nahnu_video_asset_version( 'assets/js/playlist.js' ), true );

		wp_enqueue_script(
			'nahnu-video-generator',
			NAHNU_VIDEO_URL . 'assets/js/generator.js',
			array(),
			nahnu_video_asset_version( 'assets/js/generator.js' ),
			true
		);

		wp_localize_script(
			'nahnu-video-generator',
			'NahnuVideoGenerator',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'previewNonce' => wp_create_nonce( 'nahnu_video_generator_preview' ),
				'pickerNonce'  => wp_create_nonce( 'wp_rest' ),
				'restUrl'      => rest_url( 'nahnu-video/v1/picker' ),
				'defaults'     => array(
					'columns'       => (int) Nahnu_Video_Settings::get( 'default_columns', 3 ),
					'columnsTablet' => (int) Nahnu_Video_Settings::get( 'default_columns_tablet', 2 ),
					'columnsMobile' => (int) Nahnu_Video_Settings::get( 'default_columns_mobile', 1 ),
					'labelBg'       => Nahnu_Video_Settings::get( 'label_bg_color', '#4a7c3f' ),
					'labelText'     => Nahnu_Video_Settings::get( 'label_text_color', '#ffffff' ),
				),
				'i18n'         => array(
					'searchPlaceholder' => __( 'Search by title…', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'noResults'         => __( 'No videos found.', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'genericError'      => __( 'Something went wrong.', 'nahnu-video-for-bunny-stream-bunny-net' ),
				),
			)
		);
	}

	/**
	 * AJAX: renders exactly what the shortcode would produce, using the
	 * same Nahnu_Video_Render methods the real shortcodes call, so the
	 * preview can never drift from reality.
	 */
	public static function ajax_preview() {
		check_ajax_referer( 'nahnu_video_generator_preview', 'nonce' );

		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'nahnu-video-for-bunny-stream-bunny-net' ) ), 403 );
		}

		$type = isset( $_POST['type'] ) ? sanitize_key( $_POST['type'] ) : 'video';

		if ( 'grid' === $type ) {
			// No extra visibility check needed here: Nahnu_Video_Data's
			// query methods (query_videos()/get_videos_by_ids()) already
			// restrict to post_status => 'publish' regardless of who's
			// asking, so a grid preview can never surface an unpublished
			// video no matter what IDs are requested.
			$html = Nahnu_Video_Render::render_grid( self::sanitize_grid_params( $_POST ) );
		} elseif ( 'playlist' === $type ) {
			// Same reasoning as the grid branch above, applies equally
			// here since render_playlist() goes through the exact same
			// always-published Nahnu_Video_Data query methods.
			$html = Nahnu_Video_Render::render_playlist( self::sanitize_grid_params( $_POST ) );
		} else {
			$params = self::sanitize_video_params( $_POST );

			// Same reasoning as the picker (class-nahnu-video-blocks.php):
			// a specific, arbitrary post ID is user-supplied here, so
			// this has to check the target video's own visibility rather
			// than only the caller's blanket edit_posts capability,
			// otherwise any Contributor could preview any video still
			// pending review just by guessing/incrementing IDs.
			if ( ctype_digit( (string) $params['id'] ) ) {
				$target_post = get_post( (int) $params['id'] );
				$is_unpublished = $target_post && 'publish' !== $target_post->post_status;
				if ( $is_unpublished && ! current_user_can( 'edit_others_posts' ) ) {
					wp_send_json_error( array( 'message' => __( 'You do not have permission to preview this video.', 'nahnu-video-for-bunny-stream-bunny-net' ) ), 403 );
				}
			}

			$html = Nahnu_Video_Render::render_video( $params );
		}

		wp_send_json_success( array( 'html' => $html ) );
	}

	/**
	 * Shared sanitization for the single-video preview/shortcode params
	 *, deliberately mirrors class-nahnu-video-shortcodes.php's own
	 * sanitization exactly, since this endpoint's whole job is to
	 * preview what that shortcode would actually do.
	 *
	 * @param array $raw $_POST.
	 * @return array
	 */
	private static function sanitize_video_params( array $raw ) {
		return array(
			'id'             => isset( $raw['id'] ) ? sanitize_text_field( wp_unslash( $raw['id'] ) ) : '',
			'label'          => isset( $raw['label'] ) ? sanitize_text_field( wp_unslash( $raw['label'] ) ) : '',
			'label_position' => isset( $raw['label_position'] ) ? sanitize_key( $raw['label_position'] ) : 'top-right',
			'label_bg'       => isset( $raw['label_bg'] ) ? sanitize_hex_color( wp_unslash( $raw['label_bg'] ) ) : '',
			'label_color'    => isset( $raw['label_color'] ) ? sanitize_hex_color( wp_unslash( $raw['label_color'] ) ) : '',
			'note'           => isset( $raw['note'] ) ? sanitize_text_field( wp_unslash( $raw['note'] ) ) : '',
			'note_position'  => isset( $raw['note_position'] ) ? sanitize_key( $raw['note_position'] ) : 'top-right',
			'autoplay'       => self::tri_state( $raw['autoplay'] ?? '' ),
			'preload'        => self::tri_state( $raw['preload'] ?? '' ),
			'class'          => '',
			'player'         => isset( $raw['player'] ) ? sanitize_key( $raw['player'] ) : '',
		);
	}

	/**
	 * Shared sanitization for both [bunny_grid] and [bunny_playlist]
	 * preview/shortcode params, since both accept the exact same
	 * attribute shape (ids/category/tag/count/orderby/order/columns).
	 *
	 * @param array $raw $_POST.
	 * @return array
	 */
	private static function sanitize_grid_params( array $raw ) {
		return array(
			'ids'            => isset( $raw['ids'] ) ? preg_replace( '/[^0-9,]/', '', wp_unslash( $raw['ids'] ) ) : '',
			'category'       => isset( $raw['category'] ) ? sanitize_title( wp_unslash( $raw['category'] ) ) : '',
			'tag'            => isset( $raw['tag'] ) ? sanitize_title( wp_unslash( $raw['tag'] ) ) : '',
			'count'          => isset( $raw['count'] ) ? (int) $raw['count'] : 9,
			'orderby'        => isset( $raw['orderby'] ) ? sanitize_key( $raw['orderby'] ) : 'date',
			'order'          => isset( $raw['order'] ) && 'ASC' === strtoupper( wp_unslash( $raw['order'] ) ) ? 'ASC' : 'DESC',
			'columns'        => isset( $raw['columns'] ) ? (int) $raw['columns'] : Nahnu_Video_Settings::get( 'default_columns', 3 ),
			'columns_tablet' => isset( $raw['columns_tablet'] ) ? (int) $raw['columns_tablet'] : Nahnu_Video_Settings::get( 'default_columns_tablet', 2 ),
			'columns_mobile' => isset( $raw['columns_mobile'] ) ? (int) $raw['columns_mobile'] : Nahnu_Video_Settings::get( 'default_columns_mobile', 1 ),
		);
	}

	/**
	 * @param string $value
	 * @return bool|null
	 */
	private static function tri_state( $value ) {
		$value = sanitize_text_field( wp_unslash( $value ) );
		if ( '' === $value ) {
			return null;
		}
		return '1' === $value || 'true' === $value;
	}

	/**
	 * Small device icon set for the responsive column pickers,
	 * stroke-based SVG, currentColor, same authoring pattern as
	 * Nahnu_Video_Control_Page::icon_svg().
	 *
	 * @param string $type 'desktop' | 'tablet' | 'mobile'
	 * @return string Raw SVG markup (static, no user data, safe to echo directly).
	 */
	/**
	 * The exact set of SVG tags/attributes device_icon() below ever
	 * builds. wp_kses() strips SVG tags under its own default list, so
	 * this explicit allowlist is required for the icons to render at
	 * all, not just for passing an automated scan.
	 *
	 * @return array
	 */
	private static function allowed_svg_html() {
		return array(
			'svg'  => array(
				'width'   => true,
				'height'  => true,
				'viewbox' => true,
				'fill'    => true,
				'stroke'  => true,
				'stroke-width'    => true,
				'stroke-linecap'  => true,
				'stroke-linejoin' => true,
			),
			'rect' => array(
				'x'      => true,
				'y'      => true,
				'width'  => true,
				'height' => true,
				'rx'     => true,
			),
			'path' => array( 'd' => true ),
		);
	}

	/**
	 * Echoes directly (see allowed_svg_html() above for why) rather
	 * than returning a string for the caller to echo.
	 *
	 * @param string $type 'desktop' | 'tablet' | 'mobile'
	 */
	private static function device_icon( $type ) {
		$icons = array(
			'desktop' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="13" rx="1.5"/><path d="M8 20h8M12 17v3"/></svg>',
			'tablet'  => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="2" width="14" height="20" rx="2"/><path d="M11 18h2"/></svg>',
			'mobile'  => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="7" y="2" width="10" height="20" rx="2"/><path d="M11 18h2"/></svg>',
		);
		echo wp_kses( $icons[ $type ] ?? '', self::allowed_svg_html() );
	}

	public static function render_page() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$categories = get_terms( array( 'taxonomy' => Nahnu_Video_Post_Type::TAX_CATEGORY, 'hide_empty' => false ) );
		$tags       = get_terms( array( 'taxonomy' => Nahnu_Video_Post_Type::TAX_TAG, 'hide_empty' => false ) );
		$categories = is_wp_error( $categories ) ? array() : $categories;
		$tags       = is_wp_error( $tags ) ? array() : $tags;
		?>
		<div class="nahnu-vc nahnu-gen">
			<div class="nahnu-vc-topbar">
				<div class="nahnu-vc-title">
					<h1><?php esc_html_e( 'Shortcode Generator', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h1>
				</div>
			</div>

			<!-- ===================== SINGLE VIDEO ===================== -->
			<div class="nahnu-gen-card" id="nahnu-gen-video">
				<h2><?php esc_html_e( 'Single Video', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>

				<div class="nahnu-gen-layout">
					<div class="nahnu-gen-controls">
						<div class="nahnu-gen-field">
							<button type="button" class="nahnu-vc-btn" id="nahnu-gen-pick-video"><?php esc_html_e( 'Choose Video', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
							<span id="nahnu-gen-picked-title" class="nahnu-gen-picked-title"></span>
						</div>

						<div class="nahnu-gen-field">
							<label><?php esc_html_e( 'Label', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
							<input type="text" id="gen-label" placeholder="NEW">
						</div>
						<div class="nahnu-gen-field-row">
							<div class="nahnu-gen-field">
								<label><?php esc_html_e( 'Label position', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
								<select id="gen-label-position">
									<option value="top-right"><?php esc_html_e( 'Top right', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
									<option value="top-left"><?php esc_html_e( 'Top left', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
								</select>
							</div>
							<div class="nahnu-gen-field nahnu-gen-field-color">
								<label><?php esc_html_e( 'Background', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
								<input type="color" id="gen-label-bg">
							</div>
							<div class="nahnu-gen-field nahnu-gen-field-color">
								<label><?php esc_html_e( 'Text', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
								<input type="color" id="gen-label-color">
							</div>
						</div>

						<div class="nahnu-gen-field">
							<label><?php esc_html_e( 'Note', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
							<input type="text" id="gen-note" placeholder="<?php esc_attr_e( 'Updated for 2026', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>">
						</div>
						<div class="nahnu-gen-field">
							<label><?php esc_html_e( 'Note position', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
							<select id="gen-note-position">
								<option value="top-right"><?php esc_html_e( 'Top right', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
								<option value="top-left"><?php esc_html_e( 'Top left', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
								<option value="bottom-right"><?php esc_html_e( 'Bottom right', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
								<option value="bottom-left"><?php esc_html_e( 'Bottom left', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
								<option value="bottom-banner"><?php esc_html_e( 'Bottom banner', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
							</select>
						</div>

						<div class="nahnu-gen-field-row">
							<div class="nahnu-gen-field">
								<label><?php esc_html_e( 'Autoplay', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
								<select id="gen-autoplay">
									<option value=""><?php esc_html_e( 'Site default', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
									<option value="1"><?php esc_html_e( 'On', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
									<option value="0"><?php esc_html_e( 'Off', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
								</select>
							</div>
							<div class="nahnu-gen-field">
								<label><?php esc_html_e( 'Preload', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
								<select id="gen-preload">
									<option value=""><?php esc_html_e( 'Site default', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
									<option value="1"><?php esc_html_e( 'On', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
									<option value="0"><?php esc_html_e( 'Off', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
								</select>
							</div>
						</div>

						<div class="nahnu-gen-field-row">
							<div class="nahnu-gen-field">
								<label><?php esc_html_e( 'Player', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
								<select id="gen-player">
									<option value=""><?php esc_html_e( 'Site default', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
									<option value="bunny"><?php esc_html_e( 'Bunny player (iframe)', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
									<option value="nahnu"><?php esc_html_e( 'Nahnu Player (on-page, brand colors)', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
								</select>
							</div>
						</div>
					</div>

					<div class="nahnu-gen-preview-col">
						<h3><?php esc_html_e( 'Live preview', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h3>
						<div class="nahnu-gen-preview" id="nahnu-gen-video-preview">
							<p class="nahnu-gen-preview-placeholder"><?php esc_html_e( 'Choose a video to preview it here.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
						</div>
						<div class="nahnu-gen-output">
							<code id="nahnu-gen-video-shortcode">[bunny_video]</code>
							<button type="button" class="nahnu-vc-btn nahnu-vc-btn-small" id="nahnu-gen-copy-video"><?php esc_html_e( 'Copy Shortcode', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
						</div>
					</div>
				</div>
			</div>

			<!-- ===================== GRID ===================== -->
			<div class="nahnu-gen-card" id="nahnu-gen-grid">
				<h2><?php esc_html_e( 'Grid', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>

				<div class="nahnu-gen-mode-toggle">
					<button type="button" class="nahnu-vc-view-btn is-active" data-mode="filter"><?php esc_html_e( 'By category/tag', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
					<button type="button" class="nahnu-vc-view-btn" data-mode="manual"><?php esc_html_e( 'Pick specific videos', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
				</div>

				<div class="nahnu-gen-layout">
					<div class="nahnu-gen-controls">

						<div class="nahnu-gen-mode-panel" data-mode-panel="filter">
							<div class="nahnu-gen-field-row">
								<div class="nahnu-gen-field">
									<label><?php esc_html_e( 'Category', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
									<select id="gen-grid-category">
										<option value=""><?php esc_html_e( 'Any', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
										<?php foreach ( $categories as $term ) : ?>
											<option value="<?php echo esc_attr( $term->slug ); ?>"><?php echo esc_html( $term->name ); ?></option>
										<?php endforeach; ?>
									</select>
								</div>
								<div class="nahnu-gen-field">
									<label><?php esc_html_e( 'Tag', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
									<select id="gen-grid-tag">
										<option value=""><?php esc_html_e( 'Any', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
										<?php foreach ( $tags as $term ) : ?>
											<option value="<?php echo esc_attr( $term->slug ); ?>"><?php echo esc_html( $term->name ); ?></option>
										<?php endforeach; ?>
									</select>
								</div>
							</div>
							<div class="nahnu-gen-field-row">
								<div class="nahnu-gen-field">
									<label><?php esc_html_e( '# of videos', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
									<input type="number" id="gen-grid-count" value="9" min="1" max="60">
								</div>
								<div class="nahnu-gen-field">
									<label><?php esc_html_e( 'Order by', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
									<select id="gen-grid-orderby">
										<option value="date"><?php esc_html_e( 'Newest', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
										<option value="title"><?php esc_html_e( 'Title', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
										<option value="views"><?php esc_html_e( 'Most viewed', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
									</select>
								</div>
								<div class="nahnu-gen-field">
									<label><?php esc_html_e( 'Order', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
									<select id="gen-grid-order">
										<option value="DESC"><?php esc_html_e( 'Descending', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
										<option value="ASC"><?php esc_html_e( 'Ascending', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
									</select>
								</div>
							</div>
						</div>

						<div class="nahnu-gen-mode-panel" data-mode-panel="manual" hidden>
							<button type="button" class="nahnu-vc-btn" id="nahnu-gen-pick-videos"><?php esc_html_e( 'Add Videos', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
							<div class="nahnu-gen-picked-list" id="nahnu-gen-picked-list"></div>
						</div>

						<div class="nahnu-gen-field">
							<label><?php esc_html_e( 'Columns per row', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
							<div class="nahnu-gen-breakpoints">
								<div class="nahnu-gen-breakpoint-row">
									<span class="nahnu-gen-breakpoint-label"><?php self::device_icon( 'desktop' ); ?> <?php esc_html_e( 'Desktop', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></span>
									<div class="nahnu-vc-col-picker" data-group="grid" data-breakpoint="desktop"></div>
								</div>
								<div class="nahnu-gen-breakpoint-row">
									<span class="nahnu-gen-breakpoint-label"><?php self::device_icon( 'tablet' ); ?> <?php esc_html_e( 'Tablet', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></span>
									<div class="nahnu-vc-col-picker" data-group="grid" data-breakpoint="tablet"></div>
								</div>
								<div class="nahnu-gen-breakpoint-row">
									<span class="nahnu-gen-breakpoint-label"><?php self::device_icon( 'mobile' ); ?> <?php esc_html_e( 'Mobile', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></span>
									<div class="nahnu-vc-col-picker" data-group="grid" data-breakpoint="mobile"></div>
								</div>
							</div>
						</div>
					</div>

					<div class="nahnu-gen-preview-col">
						<h3><?php esc_html_e( 'Live preview', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h3>
						<p class="nahnu-gen-preview-hint"><?php esc_html_e( 'Resize your browser to see the tablet/mobile column counts kick in.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
						<div class="nahnu-gen-preview nahnu-gen-preview-grid" id="nahnu-gen-grid-preview">
							<p class="nahnu-gen-preview-placeholder"><?php esc_html_e( 'Pick a category/tag or add videos to preview the grid.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
						</div>
						<div class="nahnu-gen-output">
							<code id="nahnu-gen-grid-shortcode">[bunny_grid]</code>
							<button type="button" class="nahnu-vc-btn nahnu-vc-btn-small" id="nahnu-gen-copy-grid"><?php esc_html_e( 'Copy Shortcode', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
						</div>
					</div>
				</div>
			</div>

			<!-- ===================== PLAYLIST ===================== -->
			<div class="nahnu-gen-card" id="nahnu-gen-playlist">
				<h2><?php esc_html_e( 'Playlist', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
				<p class="nahnu-gen-card-desc"><?php esc_html_e( 'One live player on top, playing the first video. Clicking a thumbnail below it switches the player to that video, like a playlist.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>

				<div class="nahnu-gen-mode-toggle">
					<button type="button" class="nahnu-vc-view-btn is-active" data-playlist-mode="filter"><?php esc_html_e( 'By category/tag', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
					<button type="button" class="nahnu-vc-view-btn" data-playlist-mode="manual"><?php esc_html_e( 'Pick specific videos', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
				</div>

				<div class="nahnu-gen-layout">
					<div class="nahnu-gen-controls">

						<div class="nahnu-gen-mode-panel" data-playlist-mode-panel="filter">
							<div class="nahnu-gen-field-row">
								<div class="nahnu-gen-field">
									<label><?php esc_html_e( 'Category', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
									<select id="gen-playlist-category">
										<option value=""><?php esc_html_e( 'Any', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
										<?php foreach ( $categories as $term ) : ?>
											<option value="<?php echo esc_attr( $term->slug ); ?>"><?php echo esc_html( $term->name ); ?></option>
										<?php endforeach; ?>
									</select>
								</div>
								<div class="nahnu-gen-field">
									<label><?php esc_html_e( 'Tag', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
									<select id="gen-playlist-tag">
										<option value=""><?php esc_html_e( 'Any', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
										<?php foreach ( $tags as $term ) : ?>
											<option value="<?php echo esc_attr( $term->slug ); ?>"><?php echo esc_html( $term->name ); ?></option>
										<?php endforeach; ?>
									</select>
								</div>
							</div>
							<div class="nahnu-gen-field-row">
								<div class="nahnu-gen-field">
									<label><?php esc_html_e( '# of videos', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
									<input type="number" id="gen-playlist-count" value="9" min="1" max="60">
								</div>
								<div class="nahnu-gen-field">
									<label><?php esc_html_e( 'Order by', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
									<select id="gen-playlist-orderby">
										<option value="date"><?php esc_html_e( 'Newest', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
										<option value="title"><?php esc_html_e( 'Title', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
										<option value="views"><?php esc_html_e( 'Most viewed', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
									</select>
								</div>
								<div class="nahnu-gen-field">
									<label><?php esc_html_e( 'Order', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
									<select id="gen-playlist-order">
										<option value="DESC"><?php esc_html_e( 'Descending', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
										<option value="ASC"><?php esc_html_e( 'Ascending', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
									</select>
								</div>
							</div>
						</div>

						<div class="nahnu-gen-mode-panel" data-playlist-mode-panel="manual" hidden>
							<p class="description"><?php esc_html_e( 'The first video picked plays by default.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
							<button type="button" class="nahnu-vc-btn" id="nahnu-gen-pick-playlist-videos"><?php esc_html_e( 'Add Videos', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
							<div class="nahnu-gen-picked-list" id="nahnu-gen-playlist-picked-list"></div>
						</div>

						<div class="nahnu-gen-field">
							<label><?php esc_html_e( 'Thumbnails per row', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
							<div class="nahnu-gen-breakpoints">
								<div class="nahnu-gen-breakpoint-row">
									<span class="nahnu-gen-breakpoint-label"><?php self::device_icon( 'desktop' ); ?> <?php esc_html_e( 'Desktop', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></span>
									<div class="nahnu-vc-col-picker" data-group="playlist" data-breakpoint="desktop"></div>
								</div>
								<div class="nahnu-gen-breakpoint-row">
									<span class="nahnu-gen-breakpoint-label"><?php self::device_icon( 'tablet' ); ?> <?php esc_html_e( 'Tablet', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></span>
									<div class="nahnu-vc-col-picker" data-group="playlist" data-breakpoint="tablet"></div>
								</div>
								<div class="nahnu-gen-breakpoint-row">
									<span class="nahnu-gen-breakpoint-label"><?php self::device_icon( 'mobile' ); ?> <?php esc_html_e( 'Mobile', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></span>
									<div class="nahnu-vc-col-picker" data-group="playlist" data-breakpoint="mobile"></div>
								</div>
							</div>
						</div>
					</div>

					<div class="nahnu-gen-preview-col">
						<h3><?php esc_html_e( 'Live preview', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h3>
						<div class="nahnu-gen-preview" id="nahnu-gen-playlist-preview">
							<p class="nahnu-gen-preview-placeholder"><?php esc_html_e( 'Pick a category/tag or add videos to preview the playlist.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
						</div>
						<div class="nahnu-gen-output">
							<code id="nahnu-gen-playlist-shortcode">[bunny_playlist]</code>
							<button type="button" class="nahnu-vc-btn nahnu-vc-btn-small" id="nahnu-gen-copy-playlist"><?php esc_html_e( 'Copy Shortcode', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
						</div>
					</div>
				</div>
			</div>

			<!-- Shared video picker modal (single- and multi-select) -->
			<div class="nahnu-vc-modal-overlay" id="nahnu-gen-picker-modal" hidden>
				<div class="nahnu-vc-modal nahnu-gen-picker-dialog" role="dialog" aria-modal="true">
					<div class="nahnu-vc-modal-header">
						<h2><?php esc_html_e( 'Choose a Video', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
						<button type="button" class="nahnu-vc-modal-close" aria-label="<?php esc_attr_e( 'Close', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>">&times;</button>
					</div>
					<div class="nahnu-vc-modal-body">
						<input type="text" id="nahnu-gen-picker-search" placeholder="<?php esc_attr_e( 'Search by title…', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>" class="nahnu-vc-search" style="max-width:none;width:100%;margin-bottom:14px;">
						<div class="nahnu-gen-picker-grid" id="nahnu-gen-picker-grid"></div>
					</div>
					<div class="nahnu-vc-modal-footer">
						<button type="button" class="nahnu-vc-btn nahnu-vc-btn-secondary nahnu-vc-modal-close"><?php esc_html_e( 'Done', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
					</div>
				</div>
			</div>
		</div>
		<?php
	}
}
