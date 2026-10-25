<?php
/**
 * Video Control, a fully custom-designed replacement for the native
 * "All Videos" screen, not styled after wp-admin's list table at all.
 *
 * Still lives under the Nahnu Video menu and the same edit.php?post_type=
 * URL people expect to click (see redirect_all_videos()), but everything
 * inside is this plugin's own design system: a card grid view and a
 * dense table view, both custom, switchable and remembered per-browser.
 *
 * Category/tag editing happens in a real modal here (not the inline
 * popover the old table-based screen used), opened from a card or row,
 * backed by the exact same AJAX endpoints as before
 * (class-nahnu-video-term-manager.php), just with a more visible UI.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nahnu_Video_Control_Page {

	const PAGE_SLUG = 'nahnu-video-control';
	const PER_PAGE  = 28;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ) );
		add_action( 'load-edit.php', array( __CLASS__, 'redirect_all_videos' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'wp_ajax_nahnu_video_set_preload', array( __CLASS__, 'ajax_set_preload' ) );
		add_action( 'wp_ajax_nahnu_video_control_search', array( __CLASS__, 'ajax_search' ) );
	}

	/**
	 * Registered with a null parent so it doesn't create a second,
	 * confusing menu entry next to "All Videos". It's reached via the
	 * redirect below, not a menu click of its own.
	 */
	public static function register_page() {
		add_submenu_page(
			null, // phpcs:ignore -- intentional: hidden from the menu, reached only via redirect_all_videos().
			__( 'Video Control', 'nahnu-video-for-bunny-stream-bunny-net' ),
			__( 'Video Control', 'nahnu-video-for-bunny-stream-bunny-net' ),
			'edit_posts',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Sends anyone clicking "All Videos" in the WP menu straight to this
	 * custom page instead, from the user's perspective, "All Videos"
	 * simply IS this screen now, even though WordPress still owns the
	 * underlying edit.php route (needed for things this page doesn't
	 * reimplement, like the single-post editor).
	 */
	public static function redirect_all_videos() {
		$requested_post_type = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : '';
		if ( $requested_post_type !== Nahnu_Video_Post_Type::POST_TYPE ) {
			return;
		}
		if ( isset( $_GET['page'] ) ) {
			return; // Already on a sub-page (e.g. Settings, Usage), don't touch it.
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'post_type' => Nahnu_Video_Post_Type::POST_TYPE,
					'page'      => self::PAGE_SLUG,
				),
				admin_url( 'edit.php' )
			)
		);
		exit;
	}

	/**
	 * @param string $hook_suffix
	 */
	public static function enqueue_assets( $hook_suffix ) {
		if ( strpos( $hook_suffix, self::PAGE_SLUG ) === false ) {
			return;
		}

		wp_enqueue_style(
			'nahnu-video-control',
			NAHNU_VIDEO_URL . 'assets/css/video-control.css',
			array(),
			nahnu_video_asset_version( 'assets/css/video-control.css' )
		);

		wp_enqueue_script(
			'nahnu-video-control',
			NAHNU_VIDEO_URL . 'assets/js/video-control.js',
			array(),
			nahnu_video_asset_version( 'assets/js/video-control.js' ),
			true
		);

		wp_localize_script(
			'nahnu-video-control',
			'NahnuVideoControl',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'termsNonce'   => wp_create_nonce( Nahnu_Video_Term_Manager::NONCE_ACTION ),
				'statsNonce'   => wp_create_nonce( 'nahnu_video_stats' ),
				'preloadNonce' => wp_create_nonce( 'nahnu_video_preload' ),
				'searchNonce'  => wp_create_nonce( 'nahnu_video_control_search' ),
				'i18n'         => array(
					'addPlaceholder' => __( 'Type to search or add…', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'genericError'   => __( 'Something went wrong. Try again.', 'nahnu-video-for-bunny-stream-bunny-net' ),
				),
			)
		);
	}

	/**
	 * AJAX: saves a per-video override from the edit modal. Handles
	 * three distinct meta fields through one whitelisted endpoint rather
	 * than one AJAX action per field, since they all follow the exact
	/**
	 * AJAX: saves a per-video override from the edit modal, preload,
	 * or a label color. '' means "inherit the site-wide setting."
	 */
	public static function ajax_set_preload() {
		check_ajax_referer( 'nahnu_video_preload', 'nonce' );

		$post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
		$field   = isset( $_POST['field'] ) ? sanitize_key( $_POST['field'] ) : 'preload';
		$value   = isset( $_POST['value'] ) ? sanitize_text_field( wp_unslash( $_POST['value'] ) ) : '';

		$allowed_fields = array(
			'preload'    => '_nahnu_video_preload_override',
			'label_bg'   => '_nahnu_video_label_bg_color',
			'label_text' => '_nahnu_video_label_text_color',
		);

		if ( ! $post_id || ! isset( $allowed_fields[ $field ] ) || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to edit this video.', 'nahnu-video-for-bunny-stream-bunny-net' ) ), 403 );
		}

		$meta_key = $allowed_fields[ $field ];

		if ( '' === $value ) {
			delete_post_meta( $post_id, $meta_key );
		} elseif ( 'preload' === $field ) {
			update_post_meta( $post_id, $meta_key, ( '1' === $value ) ? '1' : '0' );
		} else {
			$color = sanitize_hex_color( $value );
			if ( ! $color ) {
				wp_send_json_error( array( 'message' => __( 'Invalid color.', 'nahnu-video-for-bunny-stream-bunny-net' ) ) );
			}
			update_post_meta( $post_id, $meta_key, $color );
		}

		wp_send_json_success();
	}

	/**
	 * Builds the full data package used by both the grid card and the
	 * table row for one video, one query, one shared shape, so the two
	 * views can never show inconsistent data for the same video.
	 *
	 * @param int $post_id
	 * @return array
	 */
	private static function get_video_data( $post_id ) {
		$guid     = get_post_meta( $post_id, Nahnu_Video_Sync::META_GUID, true );
		$api      = new Nahnu_Video_Bunny_API();
		$thumb_fn = get_post_meta( $post_id, Nahnu_Video_Sync::META_THUMBNAIL_FILENAME, true );
		$urls     = $guid ? $api->get_cdn_urls( $guid, $thumb_fn ?: 'thumbnail.jpg' ) : array();
		$stats = Nahnu_Video_Stats::get_stats( $post_id );

		$categories = wp_get_post_terms( $post_id, Nahnu_Video_Post_Type::TAX_CATEGORY );
		$tags       = wp_get_post_terms( $post_id, Nahnu_Video_Post_Type::TAX_TAG );

		$preload_override = get_post_meta( $post_id, '_nahnu_video_preload_override', true );
		$label_bg         = get_post_meta( $post_id, '_nahnu_video_label_bg_color', true );
		$label_text       = get_post_meta( $post_id, '_nahnu_video_label_text_color', true );

		return array(
			'post_id'      => $post_id,
			'title'        => get_the_title( $post_id ),
			'guid'         => $guid,
			'thumbnail'    => $urls['thumbnail'] ?? '',
			'preview_webm' => $urls['preview_hq_webm'] ?? '',
			'preview_mp4'  => $urls['preview_hq_mp4'] ?? '',
			'duration'     => (int) get_post_meta( $post_id, Nahnu_Video_Sync::META_DURATION, true ),
			'categories'   => is_wp_error( $categories ) ? array() : $categories,
			'tags'         => is_wp_error( $tags ) ? array() : $tags,
			'play_count'   => is_wp_error( $stats ) ? 0 : $stats['play_count'],
			'watch_time'   => is_wp_error( $stats ) ? '0m' : $stats['watch_time_human'],
			'preload'      => $preload_override, // '', '1', or '0'.
			'label_bg'     => $label_bg,
			'label_text'   => $label_text,
		);
	}

	/**
	 * Shared query builder for the current filters, used by both the
	 * initial page load and the live-search AJAX handler, so the two
	 * can never quietly return different results for the same filters.
	 *
	 * @param string $search
	 * @param string $category
	 * @param string $tag
	 * @param int    $paged
	 * @return array{query: WP_Query, videos: array}
	 */
	private static function query_videos( $search, $category, $tag, $paged ) {
		$query_args = array(
			'post_type'      => Nahnu_Video_Post_Type::POST_TYPE,
			'post_status'    => 'any',
			'posts_per_page' => self::PER_PAGE,
			'paged'          => max( 1, (int) $paged ),
			's'              => $search,
		);
		$tax_query = array();
		if ( $category ) {
			$tax_query[] = array( 'taxonomy' => Nahnu_Video_Post_Type::TAX_CATEGORY, 'field' => 'slug', 'terms' => $category );
		}
		if ( $tag ) {
			$tax_query[] = array( 'taxonomy' => Nahnu_Video_Post_Type::TAX_TAG, 'field' => 'slug', 'terms' => $tag );
		}
		if ( $tax_query ) {
			$query_args['tax_query'] = $tax_query; // phpcs:ignore
		}

		$query  = new WP_Query( $query_args );
		$videos = array_map( array( __CLASS__, 'get_video_data' ), wp_list_pluck( $query->posts, 'ID' ) );

		return array(
			'query'  => $query,
			'videos' => $videos,
		);
	}

	/**
	 * AJAX: live search/filter/pagination. Returns exactly the same
	 * markup render_page() would have produced for these filters
	 * (#nahnu-vc-results' contents), by calling the same
	 * render_results() method, so the AJAX path can never drift from a
	 * full page load of the same URL.
	 */
	public static function ajax_search() {
		check_ajax_referer( 'nahnu_video_control_search', 'nonce' );

		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'nahnu-video-for-bunny-stream-bunny-net' ) ), 403 );
		}

		$search   = isset( $_POST['s'] ) ? sanitize_text_field( wp_unslash( $_POST['s'] ) ) : '';
		$category = isset( $_POST['category'] ) ? sanitize_title( wp_unslash( $_POST['category'] ) ) : '';
		$tag      = isset( $_POST['tag'] ) ? sanitize_title( wp_unslash( $_POST['tag'] ) ) : '';
		$paged    = isset( $_POST['paged'] ) ? max( 1, (int) $_POST['paged'] ) : 1;

		$result   = self::query_videos( $search, $category, $tag, $paged );
		$base_url = admin_url( 'edit.php?post_type=' . Nahnu_Video_Post_Type::POST_TYPE . '&page=' . self::PAGE_SLUG );
		if ( $search ) {
			$base_url = add_query_arg( 's', rawurlencode( $search ), $base_url );
		}
		if ( $category ) {
			$base_url = add_query_arg( 'category', $category, $base_url );
		}
		if ( $tag ) {
			$base_url = add_query_arg( 'tag', $tag, $base_url );
		}

		ob_start();
		self::render_results( $result['query'], $result['videos'], $paged, $base_url );
		$html = ob_get_clean();

		wp_send_json_success(
			array(
				'html'  => $html,
				'count' => sprintf(
					/* translators: %d: number of videos matching the current search/filters. */
					_n( '%d video', '%d videos', $result['query']->found_posts, 'nahnu-video-for-bunny-stream-bunny-net' ),
					$result['query']->found_posts
				),
			)
		);
	}

	/**
	 * @param int    $seconds
	 * @return string
	 */
	private static function format_duration( $seconds ) {
		$mins = floor( $seconds / 60 );
		$secs = $seconds % 60;
		return sprintf( '%d:%02d', $mins, $secs );
	}

	public static function render_page() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$search   = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$category = isset( $_GET['category'] ) ? sanitize_title( wp_unslash( $_GET['category'] ) ) : '';
		$tag      = isset( $_GET['tag'] ) ? sanitize_title( wp_unslash( $_GET['tag'] ) ) : '';
		$paged    = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;

		$result = self::query_videos( $search, $category, $tag, $paged );
		$query  = $result['query'];
		$videos = $result['videos'];

		$all_categories = get_terms( array( 'taxonomy' => Nahnu_Video_Post_Type::TAX_CATEGORY, 'hide_empty' => false ) );
		$all_tags       = get_terms( array( 'taxonomy' => Nahnu_Video_Post_Type::TAX_TAG, 'hide_empty' => false ) );
		$all_categories = is_wp_error( $all_categories ) ? array() : $all_categories;
		$all_tags       = is_wp_error( $all_tags ) ? array() : $all_tags;

		$base_url = remove_query_arg( 'paged' );
		?>
		<div class="nahnu-vc" id="nahnu-vc-root">

			<div class="nahnu-vc-topbar">
				<div class="nahnu-vc-title">
					<h1><?php esc_html_e( 'Videos', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h1>
					<span class="nahnu-vc-count"><?php echo esc_html( sprintf( _n( '%d video', '%d videos', $query->found_posts, 'nahnu-video-for-bunny-stream-bunny-net' ), $query->found_posts ) ); ?></span>
				</div>

				<div class="nahnu-vc-view-toggle" role="tablist">
					<button type="button" class="nahnu-vc-view-btn" data-view="grid" role="tab"><?php esc_html_e( 'Grid', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
					<button type="button" class="nahnu-vc-view-btn" data-view="table" role="tab"><?php esc_html_e( 'Table', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
				</div>
			</div>

			<form class="nahnu-vc-filters" method="get">
				<input type="hidden" name="post_type" value="<?php echo esc_attr( Nahnu_Video_Post_Type::POST_TYPE ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>">
				<input type="text" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search videos…', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>" class="nahnu-vc-search" autocomplete="off">

				<select name="category">
					<option value=""><?php esc_html_e( 'All categories', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
					<?php foreach ( $all_categories as $term ) : ?>
						<option value="<?php echo esc_attr( $term->slug ); ?>" <?php selected( $category, $term->slug ); ?>><?php echo esc_html( $term->name ); ?></option>
					<?php endforeach; ?>
				</select>

				<select name="tag">
					<option value=""><?php esc_html_e( 'All tags', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
					<?php foreach ( $all_tags as $term ) : ?>
						<option value="<?php echo esc_attr( $term->slug ); ?>" <?php selected( $tag, $term->slug ); ?>><?php echo esc_html( $term->name ); ?></option>
					<?php endforeach; ?>
				</select>

				<button type="submit" class="nahnu-vc-btn nahnu-vc-btn-secondary"><?php esc_html_e( 'Filter', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
				<?php if ( $search || $category || $tag ) : ?>
					<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . Nahnu_Video_Post_Type::POST_TYPE . '&page=' . self::PAGE_SLUG ) ); ?>" class="nahnu-vc-clear"><?php esc_html_e( 'Clear', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></a>
				<?php endif; ?>
			</form>

			<div id="nahnu-vc-results">
				<?php self::render_results( $query, $videos, $paged, $base_url ); ?>
			</div>

			<?php self::render_modal(); ?>
		</div>
		<?php
	}

	/**
	 * Everything that changes when the search/filters/page change:
	 * empty state, or the grid + table + pagination. Rendered by both
	 * a full page load and the live-search AJAX handler from the exact
	 * same markup, this is the piece that gets swapped into
	 * #nahnu-vc-results on every live search/filter/pagination action.
	 *
	 * @param WP_Query $query
	 * @param array    $videos
	 * @param int      $paged
	 * @param string   $base_url
	 */
	private static function render_results( WP_Query $query, array $videos, $paged, $base_url ) {
		if ( empty( $videos ) ) :
			?>
			<div class="nahnu-vc-empty">
				<p><?php esc_html_e( 'No videos found. Sync your Bunny library from Settings, or adjust your filters.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
			</div>
			<?php
			return;
		endif;
		?>
		<div class="nahnu-vc-grid" data-nahnu-view-panel="grid">
			<?php foreach ( $videos as $video ) : ?>
				<?php self::render_card( $video ); ?>
			<?php endforeach; ?>
		</div>

		<div class="nahnu-vc-table-wrap" data-nahnu-view-panel="table">
			<table class="nahnu-vc-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Video', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></th>
						<th><?php esc_html_e( 'Category', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></th>
						<th><?php esc_html_e( 'Tags', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></th>
						<th><?php esc_html_e( 'Duration', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></th>
						<th><?php esc_html_e( 'Stats', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></th>
						<th><?php esc_html_e( 'Shortcode', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></th>
						<th></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $videos as $video ) : ?>
						<?php self::render_row( $video ); ?>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>

		<?php self::render_pagination( $query->max_num_pages, $paged, $base_url ); ?>
		<?php
	}

	/**
	 * The exact set of SVG tags/attributes icon_svg() below ever
	 * builds. wp_kses() strips SVG tags under its own default list, so
	 * this explicit allowlist is required for the icons to render at
	 * all, not just for passing an automated scan.
	 *
	 * @return array
	 */
	private static function allowed_svg_html() {
		return array(
			'svg'    => array(
				'width'   => true,
				'height'  => true,
				'viewbox' => true,
				'fill'    => true,
				'stroke'  => true,
				'stroke-width'    => true,
				'stroke-linecap'  => true,
				'stroke-linejoin' => true,
			),
			'rect'   => array(
				'x'      => true,
				'y'      => true,
				'width'  => true,
				'height' => true,
				'rx'     => true,
			),
			'path'   => array( 'd' => true ),
			'circle' => array(
				'cx' => true,
				'cy' => true,
				'r'  => true,
			),
		);
	}

	/**
	 * Small inline icon set used across the cards/rows, stroke-based,
	 * currentColor, so they inherit whatever text color surrounds them
	 * without needing separate light/dark variants. Echoes directly
	 * (see allowed_svg_html() above for why) rather than returning a
	 * string for the caller to echo.
	 *
	 * @param string $name 'film' | 'eye' | 'clock' | 'copy'
	 */
	private static function icon_svg( $name ) {
		$icons = array(
			'film'  => '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M9 5v14M15 5v14M3 10h4M3 14h4M17 10h4M17 14h4"/></svg>',
			'eye'   => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7Z"/><circle cx="12" cy="12" r="3"/></svg>',
			'clock' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 3"/></svg>',
			'copy'  => '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>',
		);
		echo wp_kses( $icons[ $name ] ?? '', self::allowed_svg_html() );
	}

	/**
	 * @param array $video
	 */
	private static function render_card( array $video ) {
		$shortcode = sprintf( '[bunny_video id="%d"]', $video['post_id'] );
		?>
		<div class="nahnu-vc-card" data-video='<?php echo esc_attr( wp_json_encode( self::to_modal_json( $video ) ) ); ?>'>
			<div class="nahnu-vc-thumb"
				<?php if ( $video['preview_webm'] ) : ?>data-preview-webm="<?php echo esc_url( $video['preview_webm'] ); ?>"<?php endif; ?>
				<?php if ( $video['preview_mp4'] ) : ?>data-preview-mp4="<?php echo esc_url( $video['preview_mp4'] ); ?>"<?php endif; ?>>
				<?php if ( $video['thumbnail'] ) : ?>
					<img class="nahnu-vc-thumb-img" src="<?php echo esc_url( $video['thumbnail'] ); ?>" alt="" loading="lazy">
				<?php else : ?>
					<div class="nahnu-vc-thumb-empty"><?php self::icon_svg( 'film' ); ?></div>
				<?php endif; ?>
				<?php if ( $video['duration'] ) : ?>
					<span class="nahnu-vc-duration-badge"><?php echo esc_html( self::format_duration( $video['duration'] ) ); ?></span>
				<?php endif; ?>
			</div>

			<div class="nahnu-vc-card-body">
				<div class="nahnu-vc-card-title"><?php echo esc_html( $video['title'] ); ?></div>

				<div class="nahnu-vc-card-terms">
					<?php foreach ( $video['categories'] as $term ) : ?>
						<span class="nahnu-vc-chip nahnu-vc-chip-cat"><?php echo esc_html( $term->name ); ?></span>
					<?php endforeach; ?>
					<?php foreach ( $video['tags'] as $term ) : ?>
						<span class="nahnu-vc-chip"><?php echo esc_html( $term->name ); ?></span>
					<?php endforeach; ?>
					<?php if ( empty( $video['categories'] ) && empty( $video['tags'] ) ) : ?>
						<span class="nahnu-vc-chip-empty"><?php esc_html_e( 'No tags yet', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></span>
					<?php endif; ?>
				</div>

				<div class="nahnu-vc-card-stats">
					<span><?php self::icon_svg( 'eye' ); ?> <?php echo esc_html( number_format_i18n( $video['play_count'] ) ); ?></span>
					<span><?php self::icon_svg( 'clock' ); ?> <?php echo esc_html( $video['watch_time'] ); ?></span>
				</div>

				<div class="nahnu-vc-card-footer">
					<div class="nahnu-vc-shortcode">
						<code><?php echo esc_html( $shortcode ); ?></code>
						<button type="button" class="nahnu-vc-icon-btn nahnu-copy-btn" data-copy="<?php echo esc_attr( $shortcode ); ?>" title="<?php esc_attr_e( 'Copy shortcode', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>"><?php self::icon_svg( 'copy' ); ?></button>
					</div>
					<button type="button" class="nahnu-vc-btn nahnu-vc-btn-small nahnu-vc-edit-btn"><?php esc_html_e( 'Edit', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * @param array $video
	 */
	private static function render_row( array $video ) {
		$shortcode = sprintf( '[bunny_video id="%d"]', $video['post_id'] );
		?>
		<tr data-video='<?php echo esc_attr( wp_json_encode( self::to_modal_json( $video ) ) ); ?>'>
			<td>
				<div class="nahnu-vc-row-video">
					<div class="nahnu-vc-row-thumb"
						<?php if ( $video['preview_webm'] ) : ?>data-preview-webm="<?php echo esc_url( $video['preview_webm'] ); ?>"<?php endif; ?>
						<?php if ( $video['preview_mp4'] ) : ?>data-preview-mp4="<?php echo esc_url( $video['preview_mp4'] ); ?>"<?php endif; ?>>
						<?php if ( $video['thumbnail'] ) : ?>
							<img src="<?php echo esc_url( $video['thumbnail'] ); ?>" alt="" loading="lazy">
						<?php endif; ?>
					</div>
					<span class="nahnu-vc-row-title"><?php echo esc_html( $video['title'] ); ?></span>
				</div>
			</td>
			<td>
				<?php foreach ( $video['categories'] as $term ) : ?>
					<span class="nahnu-vc-chip nahnu-vc-chip-cat"><?php echo esc_html( $term->name ); ?></span>
				<?php endforeach; ?>
			</td>
			<td>
				<?php foreach ( $video['tags'] as $term ) : ?>
					<span class="nahnu-vc-chip"><?php echo esc_html( $term->name ); ?></span>
				<?php endforeach; ?>
			</td>
			<td><?php echo $video['duration'] ? esc_html( self::format_duration( $video['duration'] ) ) : '-'; ?></td>
			<td class="nahnu-vc-row-stats">
				<div><?php echo esc_html( number_format_i18n( $video['play_count'] ) ); ?> <?php esc_html_e( 'plays', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></div>
				<div><?php echo esc_html( $video['watch_time'] ); ?> <?php esc_html_e( 'watched', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></div>
			</td>
			<td>
				<div class="nahnu-vc-shortcode">
					<code><?php echo esc_html( $shortcode ); ?></code>
					<button type="button" class="nahnu-vc-icon-btn nahnu-copy-btn" data-copy="<?php echo esc_attr( $shortcode ); ?>" title="<?php esc_attr_e( 'Copy shortcode', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>"><?php self::icon_svg( 'copy' ); ?></button>
				</div>
			</td>
			<td>
				<button type="button" class="nahnu-vc-btn nahnu-vc-btn-small nahnu-vc-edit-btn"><?php esc_html_e( 'Edit', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
			</td>
		</tr>
		<?php
	}

	/**
	 * Trims a video's data down to what the JS modal actually needs,
	 * serialized once per card/row into a data-video attribute so
	 * opening the modal is instant, no AJAX round trip just to populate it.
	 *
	 * @param array $video
	 * @return array
	 */
	private static function to_modal_json( array $video ) {
		return array(
			'postId'     => $video['post_id'],
			'title'      => $video['title'],
			'categories' => array_map(
				function ( $t ) {
					return array( 'id' => $t->term_id, 'name' => $t->name );
				},
				$video['categories']
			),
			'tags'       => array_map(
				function ( $t ) {
					return array( 'id' => $t->term_id, 'name' => $t->name );
				},
				$video['tags']
			),
			'preload'    => $video['preload'],
			'labelBg'    => $video['label_bg'],
			'labelText'  => $video['label_text'],
		);
	}

	/**
	 * The one reusable modal for editing a video's category/tag/label
	 * colors, populated by JS from a card/row's data-video attribute
	 * when "Edit" is clicked, rather than one modal instance per video.
	 */
	private static function render_modal() {
		?>
		<div class="nahnu-vc-modal-overlay" id="nahnu-vc-modal" hidden>
			<div class="nahnu-vc-modal" role="dialog" aria-modal="true" aria-labelledby="nahnu-vc-modal-title">
				<div class="nahnu-vc-modal-header">
					<h2 id="nahnu-vc-modal-title"><?php esc_html_e( 'Edit Video', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
					<button type="button" class="nahnu-vc-modal-close" aria-label="<?php esc_attr_e( 'Close', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>">&times;</button>
				</div>

				<div class="nahnu-vc-modal-body">
					<div class="nahnu-vc-modal-section">
						<label><?php esc_html_e( 'Category', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<div class="nahnu-vc-term-editor" data-taxonomy="<?php echo esc_attr( Nahnu_Video_Post_Type::TAX_CATEGORY ); ?>">
							<div class="nahnu-vc-tag-list"></div>
						</div>
					</div>

					<div class="nahnu-vc-modal-section">
						<label><?php esc_html_e( 'Tags', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<div class="nahnu-vc-term-editor" data-taxonomy="<?php echo esc_attr( Nahnu_Video_Post_Type::TAX_TAG ); ?>">
							<div class="nahnu-vc-tag-list"></div>
						</div>
					</div>

					<div class="nahnu-vc-modal-section">
						<label for="nahnu-vc-preload-select"><?php esc_html_e( 'Preload this video', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<select id="nahnu-vc-preload-select">
							<option value=""><?php esc_html_e( 'Use site default', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
							<option value="1"><?php esc_html_e( 'On', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
							<option value="0"><?php esc_html_e( 'Off', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
						</select>
						<span class="nahnu-vc-inline-status" id="nahnu-vc-preload-status"></span>
					</div>

					<div class="nahnu-vc-modal-section">
						<label><?php esc_html_e( 'Label colors', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<p class="nahnu-vc-modal-hint"><?php esc_html_e( 'Used by [bunny_video]\'s "label" badge (e.g. "NEW"). Leave on default to use the site-wide brand color.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
						<div class="nahnu-vc-color-row">
							<span><?php esc_html_e( 'Background', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></span>
							<input type="color" id="nahnu-vc-label-bg" value="<?php echo esc_attr( Nahnu_Video_Settings::get( 'label_bg_color', '#4a7c3f' ) ); ?>">
							<button type="button" class="nahnu-vc-reset-color" data-field="label_bg"><?php esc_html_e( 'Reset', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
						</div>
						<div class="nahnu-vc-color-row">
							<span><?php esc_html_e( 'Text', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></span>
							<input type="color" id="nahnu-vc-label-text" value="<?php echo esc_attr( Nahnu_Video_Settings::get( 'label_text_color', '#ffffff' ) ); ?>">
							<button type="button" class="nahnu-vc-reset-color" data-field="label_text"><?php esc_html_e( 'Reset', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
						</div>
						<span class="nahnu-vc-inline-status" id="nahnu-vc-label-color-status"></span>
					</div>
				</div>

				<div class="nahnu-vc-modal-footer">
					<button type="button" class="nahnu-vc-btn nahnu-vc-btn-secondary nahnu-vc-modal-close"><?php esc_html_e( 'Done', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * @param int    $max_pages
	 * @param int    $current
	 * @param string $base_url
	 */
	private static function render_pagination( $max_pages, $current, $base_url ) {
		if ( $max_pages <= 1 ) {
			return;
		}
		?>
		<div class="nahnu-vc-pagination">
			<?php for ( $i = 1; $i <= $max_pages; $i++ ) : ?>
				<a href="<?php echo esc_url( add_query_arg( 'paged', $i, $base_url ) ); ?>" class="nahnu-vc-page-link <?php echo ( $i === $current ) ? 'is-current' : ''; ?>"><?php echo esc_html( $i ); ?></a>
			<?php endfor; ?>
		</div>
		<?php
	}
}
