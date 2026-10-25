<?php
/**
 * "About" admin screen, who makes this plugin, and how it relates to
 * WP SuperDocs. A simple, static content page: no settings, no forms,
 * nothing that needs saving.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nahnu_Video_Admin_About {

	const PAGE_SLUG = 'nahnu-video-about';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	public static function register_menu() {
		add_submenu_page(
			'edit.php?post_type=' . Nahnu_Video_Post_Type::POST_TYPE,
			__( 'About Nahnu Video', 'nahnu-video-for-bunny-stream-bunny-net' ),
			__( 'About', 'nahnu-video-for-bunny-stream-bunny-net' ),
			'edit_posts', // Same low bar as Usage. This is just information, not configuration.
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
			'nahnu-video-admin-about',
			NAHNU_VIDEO_URL . 'assets/css/admin-about.css',
			array(),
			nahnu_video_asset_version( 'assets/css/admin-about.css' )
		);
	}

	/**
	 * The exact set of tags/attributes link_tile() below ever builds,
	 * including the SVG icons passed into it. wp_kses() strips SVG
	 * tags under its own default list, so this explicit allowlist is
	 * required for the icons to render at all, not just to pass an
	 * automated scan.
	 *
	 * @return array
	 */
	private static function allowed_html() {
		return array(
			'a'      => array(
				'class'  => true,
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
			'span'   => array(
				'class'      => true,
				'aria-hidden' => true,
			),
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
			'circle' => array(
				'cx' => true,
				'cy' => true,
				'r'  => true,
			),
			'path'   => array( 'd' => true ),
		);
	}

	/**
	 * A single "link tile": icon, title, short line, arrow. Used for
	 * every entry in the Links card, so the markup for each one can
	 * never quietly drift out of sync with the others. Echoes directly
	 * (see allowed_html() above for why) rather than returning a
	 * string for the caller to echo.
	 *
	 * @param string $url
	 * @param string $title
	 * @param string $desc
	 * @param string $icon_svg Raw SVG markup, static and hand-authored, no user input.
	 */
	private static function link_tile( $url, $title, $desc, $icon_svg ) {
		$html = sprintf(
			'<a class="nahnu-about-tile" href="%1$s" target="_blank" rel="noopener noreferrer">
				<span class="nahnu-about-tile-icon">%2$s</span>
				<span class="nahnu-about-tile-text">
					<span class="nahnu-about-tile-title">%3$s</span>
					<span class="nahnu-about-tile-desc">%4$s</span>
				</span>
				<span class="nahnu-about-tile-arrow" aria-hidden="true">&#8594;</span>
			</a>',
			esc_url( $url ),
			$icon_svg, // Raw SVG markup, static and hand-authored, no user input; passes through the wp_kses() call below with everything else.
			esc_html( $title ),
			esc_html( $desc )
		);
		echo wp_kses( $html, self::allowed_html() );
	}

	public static function render_page() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$globe_icon = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.5 2.7 3.8 6 3.8 9s-1.3 6.3-3.8 9c-2.5-2.7-3.8-6-3.8-9s1.3-6.3 3.8-9z"/></svg>';
		$docs_icon  = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M7 3h8l5 5v13a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z"/><path d="M15 3v5h5M9 13h6M9 17h6M9 9h2"/></svg>';
		?>
		<div class="wrap nahnu-video-about">

			<div class="nahnu-about-hero">
				<div class="nahnu-about-hero-icon">
					<svg width="26" height="26" viewBox="0 0 24 24" fill="none"><rect x="2" y="5" width="20" height="14" rx="3" fill="#fff" fill-opacity="0.18"/><path d="M10 9.5l5 2.5-5 2.5v-5z" fill="#fff"/></svg>
				</div>
				<div class="nahnu-about-hero-text">
					<h1><?php esc_html_e( 'Nahnu Video For Bunny Stream (Bunny.net)', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h1>
					<p><?php esc_html_e( 'A free Nahnu Plugins add-on that embeds and organizes Bunny Stream video in WordPress.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
				</div>
				<span class="nahnu-about-version"><?php echo esc_html( 'v' . NAHNU_VIDEO_VERSION ); ?></span>
			</div>

			<div class="nahnu-about-disclaimer">
				<span class="nahnu-about-disclaimer-icon" aria-hidden="true">
					<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
				</span>
				<p>
					<strong><?php esc_html_e( 'Disclaimer:', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></strong>
					<?php esc_html_e( 'This is an independent, third-party plugin. It is not made by, affiliated with, endorsed by, or in any way officially connected to Bunny.net. "Bunny Stream" and "Bunny.net" are the trademarks of their own owner, referenced here only to describe what this plugin connects to.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>
				</p>
			</div>

			<div class="nahnu-about-grid">

				<div class="nahnu-card nahnu-about-card-main">
					<h2><?php esc_html_e( 'Made by Nahnu Plugins', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
					<p>
						<?php
						printf(
							/* translators: %s: linked "Nahnu Plugins" text. */
							esc_html__( 'This plugin is built and maintained by %s.', 'nahnu-video-for-bunny-stream-bunny-net' ),
							'<a href="https://www.nahnuplugins.com/" target="_blank" rel="noopener noreferrer">Nahnu Plugins</a>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static, hand-authored link, no user input.
						);
						?>
					</p>
					<p>
						<?php
						printf(
							/* translators: %s: linked "WP SuperDocs" text. */
							esc_html__( 'Nahnu Video started life as a feature planned for our documentation plugin, %s. Partway through building it, we decided it was more useful as its own free, standalone add-on on WordPress.org than as one feature bundled inside a bigger plugin, so instead of building it in, we split it out. That\'s also the plan for other WP SuperDocs features that stand on their own: free, independent add-ons rather than bundled extras.', 'nahnu-video-for-bunny-stream-bunny-net' ),
							'<a href="https://www.wpsuperdocs.com/" target="_blank" rel="noopener noreferrer">WP SuperDocs</a>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static, hand-authored link, no user input.
						);
						?>
					</p>
					<p class="nahnu-about-note">
						<?php esc_html_e( 'The two plugins are otherwise independent: Nahnu Video works completely on its own, with or without WP SuperDocs installed.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>
					</p>
				</div>

				<div class="nahnu-card nahnu-about-card-links">
					<h2><?php esc_html_e( 'Links', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
					<div class="nahnu-about-tiles">
						<?php
						self::link_tile(
							'https://www.nahnuplugins.com/',
							__( 'Nahnu Plugins', 'nahnu-video-for-bunny-stream-bunny-net' ),
							__( 'More free WordPress add-ons', 'nahnu-video-for-bunny-stream-bunny-net' ),
							$globe_icon
						);
						self::link_tile(
							'https://www.wpsuperdocs.com/',
							__( 'WP SuperDocs', 'nahnu-video-for-bunny-stream-bunny-net' ),
							__( 'The documentation plugin this grew out of', 'nahnu-video-for-bunny-stream-bunny-net' ),
							$docs_icon
						);
						?>
					</div>
				</div>

			</div>

			<div class="nahnu-card nahnu-about-card-limitations">
				<h2><?php esc_html_e( 'Known Limitations', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
				<ul class="nahnu-about-limitations-list">
					<li><?php esc_html_e( 'Block editor previews: in 1.0.0 and 1.0.1, thumbnails in the Nahnu Video / Grid (with Hover Preview on) and Playlist blocks could fail to load in the editor\'s live preview. From 1.0.2 the preview uses local copies of the thumbnails (wp-content/uploads/nahnu-video-thumbs) instead of the CDN, and an optional diagnostics notice (Settings → Block Editor) shows exactly why if one still fails. The published page was never affected.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></li>
					<li><?php esc_html_e( 'It needs direct access to the HLS stream, so Pull Zones with "Block Direct URL File Access" or Token Authentication on every path need the Bunny player. Bunny counts views through its own player, so Nahnu Player plays may not be counted. Chromecast in the Nahnu Player is an opt-in setting (Settings → Player) because it loads Google\'s Cast script from Google\'s server.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></li>
				</ul>
				<p class="nahnu-about-note">
					<?php esc_html_e( 'This is a free plugin maintained in our spare time, and the block editor is still newer ground for us than shortcodes. The front end has always worked well, so we\'re not worried about it; if you\'d like to help with the editor preview, turn on Settings → Block Editor → Preview diagnostics and send us what the notice shows.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>
				</p>
			</div>

		</div>
		<?php
	}
}
