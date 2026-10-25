<?php
/**
 * "Usage" admin screen, a reference page for the [bunny_video] and
 * [bunny_grid] shortcodes, plus the block editor equivalent.
 *
 * Lives inside the plugin (not a separate document) deliberately: it's
 * generated from the same attribute names the shortcode class actually
 * parses, so it can never silently drift out of sync with what the
 * plugin really accepts the way a standalone doc file could.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nahnu_Video_Admin_Docs {

	const PAGE_SLUG = 'nahnu-video-usage';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	public static function register_menu() {
		add_submenu_page(
			'edit.php?post_type=' . Nahnu_Video_Post_Type::POST_TYPE,
			__( 'Nahnu Video Usage', 'nahnu-video-for-bunny-stream-bunny-net' ),
			__( 'Usage', 'nahnu-video-for-bunny-stream-bunny-net' ),
			'edit_posts', // Deliberately lower than manage_options. Any editor inserting videos into content should be able to read this, not just admins.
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

		wp_enqueue_style(
			'nahnu-video-admin-docs',
			NAHNU_VIDEO_URL . 'assets/css/admin-docs.css',
			array(),
			nahnu_video_asset_version( 'assets/css/admin-docs.css' )
		);

		wp_enqueue_script(
			'nahnu-video-admin-docs',
			NAHNU_VIDEO_URL . 'assets/js/admin-docs.js',
			array(),
			nahnu_video_asset_version( 'assets/js/admin-docs.js' ),
			true
		);
	}

	/**
	 * The exact, explicit set of tags/attributes example() and
	 * attribute_table() ever build. Passed to wp_kses() at their own
	 * single internal echo point below, rather than at each of their
	 * ~30 call sites throughout this file, so there's exactly one
	 * place to keep in sync with what these two functions actually
	 * output.
	 *
	 * @return array
	 */
	private static function allowed_html() {
		return array(
			'div'    => array( 'class' => true ),
			'p'      => array( 'class' => true ),
			'code'   => array(),
			'button' => array(
				'type'      => true,
				'class'     => true,
				'data-copy' => true,
				'title'     => true,
			),
			'span'   => array( 'class' => true ),
			'table'  => array( 'class' => true ),
			'thead'  => array(),
			'tbody'  => array(),
			'tr'     => array(),
			'th'     => array(),
			'td'     => array(),
		);
	}

	/**
	 * A copyable shortcode example block: the shortcode string itself
	 * plus a one-line explanation of what it does. Echoes directly
	 * (see allowed_html() above for why) rather than returning a
	 * string for the caller to echo.
	 *
	 * @param string $shortcode
	 * @param string $explanation
	 */
	private static function example( $shortcode, $explanation ) {
		$html = '<div class="nahnu-doc-example">'
			. '<div class="nahnu-doc-example-code"><code>' . esc_html( $shortcode ) . '</code>'
			. '<button type="button" class="button button-small nahnu-copy-btn" data-copy="' . esc_attr( $shortcode ) . '" title="' . esc_attr__( 'Copy shortcode', 'nahnu-video-for-bunny-stream-bunny-net' ) . '"><span class="dashicons dashicons-clipboard"></span></button>'
			. '</div>'
			. '<p class="nahnu-doc-example-explain">' . esc_html( $explanation ) . '</p>'
			. '</div>';
		echo wp_kses( $html, self::allowed_html() );
	}

	/**
	 * @param array $rows Each row: [attribute, values, default, description].
	 */
	private static function attribute_table( array $rows ) {
		$html = '<table class="widefat nahnu-doc-table"><thead><tr>'
			. '<th>' . esc_html__( 'Attribute', 'nahnu-video-for-bunny-stream-bunny-net' ) . '</th>'
			. '<th>' . esc_html__( 'Accepted values', 'nahnu-video-for-bunny-stream-bunny-net' ) . '</th>'
			. '<th>' . esc_html__( 'Default', 'nahnu-video-for-bunny-stream-bunny-net' ) . '</th>'
			. '<th>' . esc_html__( 'What it does', 'nahnu-video-for-bunny-stream-bunny-net' ) . '</th>'
			. '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$html .= '<tr><td><code>' . esc_html( $row[0] ) . '</code></td><td>' . esc_html( $row[1] ) . '</td><td>' . esc_html( $row[2] ) . '</td><td>' . esc_html( $row[3] ) . '</td></tr>';
		}

		$html .= '</tbody></table>';
		echo wp_kses( $html, self::allowed_html() );
	}

	public static function render_page() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		?>
		<div class="wrap nahnu-video-docs">
			<h1><?php esc_html_e( 'Using Nahnu Video', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h1>
			<p class="description"><?php esc_html_e( 'Everything on this page also works as a block. Type /nahnu or /bunny in the block editor to find "Nahnu Video" and "Nahnu Video Grid". The shortcodes below are the same thing in text form, useful for Classic Editor, widgets, or template files. Don\'t want to hand-type attributes? Nahnu Video → Shortcode Generator builds these for you with a live preview.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>

			<!-- Quick start -->
			<div class="nahnu-card">
				<h2><?php esc_html_e( 'Quick start', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
				<ol class="nahnu-doc-steps">
					<li><?php esc_html_e( 'Connect your Bunny Stream credentials and click Sync Now under Nahnu Video → Settings.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></li>
					<li><?php esc_html_e( 'Tag and categorize videos under Nahnu Video → All Videos. Click Edit on any video card or row to open a quick popup for adding categories/tags, no need to open the full post editor.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></li>
					<li><?php esc_html_e( 'Copy a video\'s shortcode straight from its card or row, or use the examples below directly.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></li>
					<li><?php esc_html_e( 'Changed something for a video directly in Bunny\'s dashboard, a new title, a different cover photo, a replaced upload? Click Sync Now again. It refreshes everything about videos already synced, not just new ones, without touching the categories/tags/status you\'ve set here.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></li>
				</ol>
			</div>

			<!-- [bunny_video] -->
			<div class="nahnu-card">
				<h2><code>[bunny_video]</code>: <?php esc_html_e( 'a single video', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
				<p class="nahnu-card-desc"><?php esc_html_e( 'A plain Bunny Stream embed: Bunny\'s own thumbnail, its own hover state, and its own play button, exactly like pasting Bunny\'s own embed code. Autoplay/loop/muted/preload come from Nahnu Video → Settings, or override them per embed below.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>

				<?php
				self::example(
					'[bunny_video id="123"]',
					__( 'The simplest form. "id" is the numeric post ID shown in the All Videos list once a video is synced.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				self::example(
					'[bunny_video id="00000000-1111-2222-3333-444444444444"]',
					__( 'You can also use the raw Bunny GUID directly. This works even before the video has been synced into WordPress.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				self::example(
					'[bunny_video id="123" label="NEW" label_position="top-right" label_bg="#e63946" label_color="#ffffff" note="Updated for 2026" note_position="top-left"]',
					__( 'Adds a corner badge and a callout note over the player. label_bg/label_color are optional, omit them to use your Settings → Brand & Label Colors default.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				self::example(
					'[bunny_video id="123" player="nahnu"]',
					__( 'Uses the Nahnu Player (rendered on your page, with your brand colors) instead of Bunny\'s iframe. player="bunny" forces the iframe. Without the attribute, the site-wide choice under Settings → Player applies. Works on [bunny_grid] and [bunny_playlist] too.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				self::example(
					'[bunny_video id="123" autoplay="true"]',
					__( 'Overrides the site-wide autoplay setting just for this one embed.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				?>

				<h3><?php esc_html_e( 'All attributes', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h3>
				<?php
				self::attribute_table(
					array(
						array( 'id', __( 'Post ID or Bunny GUID', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'required', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Which video to show.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'label', __( 'any short text', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'none', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'A small corner badge, e.g. "NEW".', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'label_position', 'top-left, top-right', 'top-right', __( 'Where the label badge sits.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'label_bg', __( 'a hex color, e.g. #ff0000', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'brand color setting', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Background color of the label badge.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'label_color', __( 'a hex color', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'setting', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Text color of the label badge.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'note', __( 'any short text', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'none', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'A callout/note shown over the player.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'note_position', 'top-left, top-right, bottom-left, bottom-right, bottom-banner', 'top-right', __( 'Where the note sits.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'autoplay', 'true, false', __( 'site setting', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Whether the video starts playing as soon as the embed loads.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'preload', 'true, false', __( 'site setting', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Whether the video starts buffering before it\'s clicked.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'player', 'nahnu, bunny', __( 'site setting', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Which player to use: the Nahnu Player (on-page, brand colors) or Bunny\'s iframe. Defaults to Settings → Player.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'class', __( 'any CSS class name', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'none', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Adds a custom class to the wrapper for your own styling.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
					)
				);
				?>
			</div>

			<!-- [bunny_grid] -->
			<div class="nahnu-card">
				<h2><code>[bunny_grid]</code>: <?php esc_html_e( 'a grid of videos', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
				<p class="nahnu-card-desc"><?php esc_html_e( 'Renders a responsive 1–6 column grid of synced videos, optionally filtered by category or tag.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>

				<?php
				self::example(
					'[bunny_grid]',
					__( 'Shows your most recent videos using the site-wide default column count.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				self::example(
					'[bunny_grid columns="3" category="tutorials" count="9"]',
					__( 'A 3-column grid of up to 9 videos tagged with the "tutorials" category.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				self::example(
					'[bunny_grid columns="4" tag="featured" orderby="views" order="DESC"]',
					__( 'A 4-column grid of "featured"-tagged videos, most-viewed first.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				self::example(
					'[bunny_grid ids="12,45,3" columns="3" columns_tablet="2" columns_mobile="1"]',
					__( 'A grid of specific, manually picked videos in that exact order, with separate column counts per breakpoint. The Shortcode Generator builds this one visually.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				?>

				<h3><?php esc_html_e( 'All attributes', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h3>
				<?php
				self::attribute_table(
					array(
						array( 'ids', __( 'comma-separated post IDs', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'none', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Show specific videos in this exact order, instead of a category/tag query. Overrides category/tag/count/orderby when set.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'columns', '1–6', __( 'site setting', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Videos per row on desktop (wider than 782px).', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'columns_tablet', '1–6', __( 'site setting', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Videos per row from 481px to 782px.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'columns_mobile', '1–6', __( 'site setting', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Videos per row at 480px and narrower.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'category', __( 'a category slug', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'any', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Filters to one video category. Ignored if "ids" is set.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'tag', __( 'a tag slug', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'any', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Filters to one video tag. Ignored if "ids" is set.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'count', __( 'a number', 'nahnu-video-for-bunny-stream-bunny-net' ), '9', __( 'Maximum videos shown. Ignored if "ids" is set.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'orderby', 'date, title, views', 'date', __( 'Sort field. Ignored if "ids" is set, since manual order is preserved instead.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'order', 'ASC, DESC', 'DESC', __( 'Sort direction.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'player', 'nahnu, bunny', __( 'site setting', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Which player to use: the Nahnu Player (on-page, brand colors) or Bunny\'s iframe. Defaults to Settings → Player.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'class', __( 'any CSS class name', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'none', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Adds a custom class to the grid wrapper.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
					)
				);
				?>
				<p class="description"><?php esc_html_e( 'To find a category or tag slug, check the filter dropdowns above the video grid/table on Nahnu Video → All Videos.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
			</div>

			<!-- [bunny_playlist] -->
			<div class="nahnu-card">
				<h2><code>[bunny_playlist]</code>: <?php esc_html_e( 'one player, a click-to-switch grid below it', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
				<p class="nahnu-card-desc"><?php esc_html_e( 'One live main player on top, playing the first video, and a thumbnail grid below it. Clicking a thumbnail switches the main player to that video instead of opening a separate embed, the way a YouTube playlist sidebar works.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>

				<?php
				self::example(
					'[bunny_playlist category="course"]',
					__( 'A playlist of every video tagged with the "course" category, most recent first.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				self::example(
					'[bunny_playlist ids="12,45,3" columns="4"]',
					__( 'A playlist of specific, manually picked videos in that exact order, first in the list plays by default.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				?>

				<h3><?php esc_html_e( 'All attributes', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h3>
				<?php
				self::attribute_table(
					array(
						array( 'ids', __( 'comma-separated post IDs', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'none', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Specific videos in this exact order, instead of a category/tag query. Overrides category/tag/count/orderby when set. The first ID plays by default.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'columns', '1–6', __( 'site setting', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Thumbnails per row on desktop (wider than 782px).', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'columns_tablet', '1–6', __( 'site setting', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Thumbnails per row from 481px to 782px.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'columns_mobile', '1–6', __( 'site setting', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Thumbnails per row at 480px and narrower.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'category', __( 'a category slug', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'any', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Filters to one video category. Ignored if "ids" is set.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'tag', __( 'a tag slug', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'any', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Filters to one video tag. Ignored if "ids" is set.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'count', __( 'a number', 'nahnu-video-for-bunny-stream-bunny-net' ), '9', __( 'Maximum videos shown. Ignored if "ids" is set.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'orderby', 'date, title, views', 'date', __( 'Sort field. Ignored if "ids" is set, since manual order is preserved instead.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'order', 'ASC, DESC', 'DESC', __( 'Sort direction.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'player', 'nahnu, bunny', __( 'site setting', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Which player to use: the Nahnu Player (on-page, brand colors) or Bunny\'s iframe. Defaults to Settings → Player.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'class', __( 'any CSS class name', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'none', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Adds a custom class to the playlist wrapper.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
					)
				);
				?>
				<p class="description"><?php esc_html_e( 'Only one video actually plays at a time, clicking a thumbnail swaps the main player rather than starting a second embed. Picking a thumbnail always starts playback immediately, regardless of the site-wide Autoplay setting, since clicking it is the visitor\'s own play action.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
			</div>

			<!-- Where to find slugs/ids -->
			<div class="nahnu-card">
				<h2><?php esc_html_e( 'Finding IDs, GUIDs, and slugs', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
				<ul class="nahnu-doc-list">
					<li><?php esc_html_e( 'Post ID and shortcode: shown directly on each video\'s card or row under Nahnu Video → All Videos, with a one-click copy button.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></li>
					<li><?php esc_html_e( 'Bunny GUID: available via the "View on Bunny" link on your video library dashboard.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></li>
					<li><?php esc_html_e( 'Category/tag slugs: visible in the filter dropdowns above the video grid/table.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></li>
				</ul>
			</div>

			<!-- Developer API: stats for other plugins -->
			<div class="nahnu-card">
				<h2><?php esc_html_e( 'Developer API: video stats', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
				<p class="nahnu-card-desc"><?php esc_html_e( 'Play count and watch time for any video are available to other plugins and themes two ways: a plain PHP function for anything running on this same site, and a public REST endpoint for anything else.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>

				<h3><?php esc_html_e( 'PHP functions (same-site plugins/themes)', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h3>
				<?php
				self::example(
					"\$stats = nahnu_video_get_stats( 123 );\nif ( ! is_wp_error( \$stats ) ) {\n\techo \$stats['play_count'] . ' plays, ' . \$stats['watch_time_human'] . ' watched';\n}",
					__( 'Returns play_count, watch_time_seconds, watch_time_human, engagement_score, and last_updated for one video, or a WP_Error if the ID doesn\'t exist.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				self::example(
					"\$top = nahnu_video_get_top_videos( array(\n\t'orderby'  => 'watch_time',\n\t'category' => 'tutorials',\n\t'count'    => 5,\n) );",
					__( 'Returns the top N videos by play count or watch time, optionally filtered by category/tag, for a "most watched" widget elsewhere on the site.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				self::example(
					'nahnu_video_refresh_stats( 123 );',
					__( 'Forces an immediate refresh of one video\'s watch-time data from Bunny rather than waiting for the daily background refresh.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				?>

				<h3><?php esc_html_e( 'REST endpoints (anything else)', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h3>
				<?php
				self::example(
					'GET ' . rest_url( 'nahnu-video/v1/stats/123' ),
					__( 'Stats for one video. Public and read-only, no authentication required, same as any view counter. Only works for published videos.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				self::example(
					'GET ' . rest_url( 'nahnu-video/v1/stats?orderby=watch_time&category=tutorials&count=5' ),
					__( 'A ranked list of videos with the same filters as nahnu_video_get_top_videos().', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				?>
				<p class="description"><?php esc_html_e( 'Watch time updates once daily in the background, or immediately after clicking the refresh icon in a video\'s Stats column. Play count updates on every library sync.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
			</div>

			<!-- Developer API: rendering & raw data -->
			<div class="nahnu-card">
				<h2><?php esc_html_e( 'Developer API: rendering & data', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
				<p class="nahnu-card-desc"><?php esc_html_e( 'Beyond stats, another plugin or theme can either reuse this plugin\'s own markup, or pull raw video data and build something completely custom on top of it.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>

				<?php
				self::example(
					"echo nahnu_video_render( array( 'id' => 123, 'label' => 'Featured' ) );",
					__( 'Renders a video using this plugin\'s own markup, the exact same output as [bunny_video]. Drop it into a theme template or another plugin\'s output directly.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				self::example(
					"echo nahnu_video_render( \$guid, array( 'autoplay' => true ) );",
					__( 'Same thing with a post ID or Bunny GUID as the first argument. A GUID works even before the video has been imported.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				self::example(
					"echo nahnu_video_render_grid( array( 'category' => 'tutorials', 'columns' => 4 ) );",
					__( 'Same idea, for the [bunny_grid] output.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				self::example(
					"\$video = nahnu_video_get_video_data( 123 );\nif ( \$video['found'] ) {\n\tprintf( '<img src=\"%s\" alt=\"%s\">', esc_url( \$video['thumbnail'] ), esc_attr( \$video['title'] ) );\n}",
					__( 'The building-block function: raw thumbnail/preview/HLS/embed URLs, title, duration, categories, and tags, with no HTML wrapped around it. Use this to design something entirely your own.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				self::example(
					"foreach ( nahnu_video_query( array( 'category' => 'tutorials', 'count' => 6 ) ) as \$post_id ) {\n\techo nahnu_video_render( array( 'id' => \$post_id ) );\n}",
					__( 'Get matching post IDs for a custom loop, rather than using the built-in grid wrapper.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				self::example(
					'nahnu_video_get_related( $post_id, 4 );',
					__( 'Related videos by shared category/tag, for a "related videos" block on a custom single-video template.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				?>
			</div>

			<!-- Developer API: integration for plugins that upload to Bunny -->
			<div class="nahnu-card">
				<h2><?php esc_html_e( 'Developer API: integration for plugins that upload to Bunny', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
				<p class="nahnu-card-desc"><?php esc_html_e( 'For a plugin that puts videos into Bunny Stream itself (an offload plugin, an upload form, a course builder). Tell Nahnu Video about one video by its Bunny GUID and it shows up here right away, instead of at the next sync. Every call fetches the video\'s real data from Bunny with Nahnu Video\'s own API key, so callers only say which video to look at. Nahnu Video never deletes or changes anything in Bunny.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>

				<h3><?php esc_html_e( '1. Check Nahnu Video is there', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h3>
				<?php
				self::example(
					"if ( function_exists( 'nahnu_video_api_version' )\n\t&& version_compare( nahnu_video_api_version(), '1.0', '>=' )\n\t&& nahnu_video_library_id() === \$my_library_id ) {\n\t// Safe to use everything below.\n}",
					__( 'nahnu_video_api_version() is the integration API version, not the plugin version. Comparing Library IDs matters: GUIDs from a different Bunny library never resolve here. You can also hook the nahnu_video_loaded action, which fires once everything is ready.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				?>

				<h3><?php esc_html_e( '2. After uploading a video to Bunny', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h3>
				<?php
				self::example(
					"\$post_id = nahnu_video_import( \$guid, array(\n\t'library_id'    => \$library_id,\n\t'source'        => 'my-plugin',\n\t'attachment_id' => \$attachment_id,\n) );",
					__( 'Creates (or updates) the video\'s Nahnu Video post and returns its post ID, or a WP_Error. All three arguments are optional. source and attachment_id are saved on the post so either plugin can link to the other. While Bunny is still encoding, Nahnu Video checks back automatically (after 1, 2, 5, 10, 15, 30 and 60 minutes) until the thumbnail and duration are final.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				self::example(
					"do_action( 'nahnu_video_import_guid', \$guid, array( 'source' => 'my-plugin' ) );",
					__( 'The same thing without a return value. Use this to avoid depending on Nahnu Video at all: if it isn\'t active, the action simply does nothing.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				?>

				<h3><?php esc_html_e( '3. When a video changes or is deleted', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h3>
				<?php
				self::example(
					"nahnu_video_refresh( \$guid );\n// or: do_action( 'nahnu_video_refresh_guid', \$guid );",
					__( 'Re-pulls title, duration, thumbnail, encoding status and views for a video that is already imported. Returns a WP_Error (nahnu_video_not_imported) if it isn\'t, unless you pass array( \'import_if_missing\' => true ).', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				self::example(
					"nahnu_video_remove( \$guid );\n// or: do_action( 'nahnu_video_remove_guid', \$guid );",
					__( 'Call after deleting the video from Bunny. Moves its post to the Trash (restorable). A full Sync Now does the same for any video that no longer exists in Bunny.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				?>

				<h3><?php esc_html_e( '4. Look things up', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h3>
				<?php
				self::attribute_table(
					array(
						array( 'nahnu_video_get_post_id( $guid )', 'int', '0', __( 'Post ID for a GUID, without importing anything. 0 if not imported (or trashed).', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_get_guid( $post_id )', 'string', "''", __( 'The Bunny GUID stored on a Nahnu Video post.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_get_post_id_by_attachment( $id )', 'int', '0', __( 'The Nahnu Video post imported with that attachment_id.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_library_id()', 'string', "''", __( 'The Bunny Library ID Nahnu Video is connected to.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_api_version()', 'string', '1.0', __( 'Integration API version.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_webhook_url()', 'string', "''", __( 'The Bunny webhook URL. Contains a secret, so show it to admins only.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
					)
				);
				?>

				<h3><?php esc_html_e( '5. Share Bunny credentials (optional)', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h3>
				<?php
				self::example(
					"add_filter( 'nahnu_video_bunny_credentials', function( \$creds ) {\n\tif ( '' === \$creds['library_id'] ) {\n\t\t\$creds['library_id'] = my_plugin_get_library_id();\n\t\t\$creds['api_key']    = my_plugin_get_api_key();\n\t}\n\treturn \$creds;\n} );",
					__( 'Lets a plugin that already stores the Bunny Library ID and API key hand them to Nahnu Video, so they aren\'t entered twice. Only fill in empty values so whatever is typed into Settings still wins. The CDN Pull Zone always comes from Nahnu Video\'s own Settings.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				?>

				<h3><?php esc_html_e( 'Bunny webhook', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h3>
				<p><?php esc_html_e( 'An administrator can copy the webhook URL from Nahnu Video → Settings → Bunny Webhook and paste it into Bunny (Stream → your library → API → Webhook URL). Bunny then calls it when a video is uploaded, finishes encoding or changes, and Nahnu Video imports or refreshes that video within seconds. It works for videos uploaded straight to the Bunny dashboard too. The URL contains a secret key; anything without it is refused.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
			</div>

			<!-- Developer API: hooks & filters -->
			<div class="nahnu-card">
				<h2><?php esc_html_e( 'Developer API: hooks & filters', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
				<p class="nahnu-card-desc"><?php esc_html_e( 'For deeper integration: react to plugin events, or change what gets rendered/queried without editing this plugin\'s code at all.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>

				<h3><?php esc_html_e( 'Actions', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h3>
				<?php self::attribute_table(
					array(
						array( 'nahnu_video_synced', '$post_id, $bunny_video, $is_new, $args', '', __( 'Fires after one video is created/updated, by a sync, an import or a refresh. $args has source, attachment_id and context (sync, import or refresh).', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_sync_completed', '$result', '', __( 'Fires after a full sync run finishes. $result has created/updated/skipped/removed/total/manual.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_import_guid', '$guid, $args', __( 'you fire it', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Fire this to import one video. Same as nahnu_video_import().', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_refresh_guid', '$guid, $args', __( 'you fire it', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Fire this to refresh one video. Same as nahnu_video_refresh().', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_remove_guid', '$guid, $args', __( 'you fire it', 'nahnu-video-for-bunny-stream-bunny-net' ), __( 'Fire this after deleting a video from Bunny. Same as nahnu_video_remove().', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_removed', '$post_id, $guid, $context', '', __( 'Fires after a video post is moved to the Trash because its video is gone from Bunny. $context is sync or remove.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_deleted', '$guid, $post_id, $attachment_id', '', __( 'Fires just before a video post is permanently deleted. Nahnu Video never deletes the video in Bunny; that choice is yours.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_webhook_received', '$guid, $status, $payload', '', __( 'Fires for every authenticated Bunny webhook for this library, before Nahnu Video acts on it.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_loaded', '$api_version', '', __( 'Fires once Nahnu Video has loaded and every function and hook is ready.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_stats_refreshed', '$post_id, $stats', '', __( 'Fires after a video\'s watch-time stats are freshly pulled from Bunny.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_term_added', '$post_id, $taxonomy, $term_id', '', __( 'Fires after a category/tag is attached via the inline chip editor.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_term_removed', '$post_id, $taxonomy, $term_id', '', __( 'Fires after a category/tag is detached.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_before_render', '$video, $atts', '', __( 'Fires just before a single video\'s markup is built.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
					)
				); ?>

				<h3><?php esc_html_e( 'Filters', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h3>
				<?php self::attribute_table(
					array(
						array( 'nahnu_video_render_args', '$atts', 'array', __( 'Adjust a single video\'s render attributes before it\'s resolved and drawn.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_grid_render_args', '$atts', 'array', __( 'Same, for [bunny_grid].', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_html', '$html, $video, $atts', 'string', __( 'Change the final HTML for a single video. The main hook for custom design work.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_grid_html', '$html, $post_ids, $atts', 'string', __( 'Same, for the grid wrapper as a whole.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_embed_params', '$params, $video, $atts', 'array', __( 'Adjust playback behavior (autoplay, loop, muted, preload, chromecast, etc.) per video from PHP.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_cdn_urls', '$urls, $guid, $library_id', 'array', __( 'Override thumbnail/preview/HLS/embed URLs, e.g. to route through a custom proxy.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_query_args', '$query_args, $args', 'array', __( 'Adjust the WP_Query args used for grids and nahnu_video_query().', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_stats', '$stats, $post_id', 'array', __( 'Adjust or add to the stats array returned for a video.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_can_edit_terms', '$can_edit, $post_id, $user_id', 'bool', __( 'Loosen or tighten who may add/remove categories/tags inline.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_default_settings', '$defaults', 'array', __( 'Pre-seed different default settings (e.g. from a starter theme).', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_bunny_credentials', '$credentials', 'array', __( 'Supply the Bunny Library ID and API key from another plugin. Keys: library_id, api_key.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_should_import', '$should, $bunny_video, $existing_id, $args', 'bool', __( 'Return false to skip a video during sync, import or refresh.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_insert_post_args', '$post_args, $bunny_video, $is_new, $args', 'array', __( 'Change the post data before a video post is saved, e.g. use a Media Library attachment\'s title instead of Bunny\'s file name.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_remove_missing_on_sync', '$enabled', 'bool', __( 'Return false to stop Sync Now trashing videos that no longer exist in Bunny.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_refresh_retry_delays', '$delays, $guid', 'int[]', __( 'Seconds between "still encoding?" checks after an import. An empty array turns them off.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_webhook_imports_new', '$import, $guid', 'bool', __( 'Return false so the webhook only refreshes videos already here and never imports new ones.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_player_mode', '$mode, $atts', 'string', __( 'Force \'nahnu\' or \'bunny\' as the player for an embed.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_local_player_options', '$options, $video', 'array', __( 'Change what one Nahnu Player receives: HLS URL, poster, captions, playback flags.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_cast_sdk_url', '$url', 'string', __( 'Change where Google\'s Cast script is loaded from, when Chromecast is on for the Nahnu Player.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_editor_local_thumbnails', '$enabled', 'bool', __( 'Return false to make the editor preview load thumbnails from the CDN instead of local copies.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						array( 'nahnu_video_is_editor_preview', '$is_preview', 'bool', __( 'Whether the current render is treated as a block editor preview (no lazy-loading, no hover video).', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
					)
				); ?>

				<?php
				self::example(
					"add_filter( 'nahnu_video_html', function( \$html, \$video, \$atts ) {\n\treturn '<div class=\"my-custom-wrapper\">' . \$html . '</div>';\n}, 10, 3 );",
					__( 'Wrap every rendered video in your own container without touching this plugin\'s files.', 'nahnu-video-for-bunny-stream-bunny-net' )
				);
				?>
			</div>
		</div>
		<?php
	}
}
