<?php
/**
 * Settings admin screen.
 *
 * Lives under the "Nahnu Video" CPT menu (added automatically by
 * show_in_menu => true on the post type) as a "Settings" submenu page,
 * matching the mockup layout: Nahnu Video > All Videos / Add New /
 * Categories / Tags / Settings.
 *
 * Uses the standard Settings API (register_setting + settings_fields)
 * rather than a hand-rolled form, so nonce verification, capability
 * checks, and the "Settings saved" notice are all handled by WordPress
 * core instead of custom code we'd have to maintain and audit ourselves.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nahnu_Video_Admin_Settings {

	/** Slug for this settings page, used in the menu, form action, and asset registration checks. */
	const PAGE_SLUG = 'nahnu-video-settings';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_setting' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'wp_ajax_nahnu_video_test_connection', array( __CLASS__, 'ajax_test_connection' ) );
		add_action( 'admin_post_nahnu_video_regenerate_webhook', array( __CLASS__, 'handle_regenerate_webhook' ) );
	}

	/**
	 * Adds "Settings" under the Nahnu Video CPT menu.
	 */
	public static function register_menu() {
		add_submenu_page(
			'edit.php?post_type=' . Nahnu_Video_Post_Type::POST_TYPE,
			__( 'Nahnu Video Settings', 'nahnu-video-for-bunny-stream-bunny-net' ),
			__( 'Settings', 'nahnu-video-for-bunny-stream-bunny-net' ),
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Registers the single settings option with the Settings API, routing
	 * every save through sanitize_settings() so the option in the database
	 * can never end up with an unexpected shape or type, no matter what
	 * arrives in $_POST.
	 */
	public static function register_setting() {
		register_setting(
			'nahnu_video_settings_group',
			Nahnu_Video_Settings::OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_settings' ),
				'default'           => Nahnu_Video_Settings::get_defaults(),
			)
		);
	}

	/**
	 * Sanitize + validate every field on save. Runs the result through
	 * wp_parse_args against the defaults afterward so any field a future
	 * version adds is guaranteed to exist, and so an old saved option
	 * missing a newer key never produces a PHP notice elsewhere.
	 *
	 * @param array $input Raw $_POST values for this option.
	 * @return array
	 */
	public static function sanitize_settings( $input ) {
		$input = is_array( $input ) ? $input : array();
		$clean = array();

		$clean['library_id'] = sanitize_text_field( $input['library_id'] ?? '' );
		$clean['pull_zone']  = Nahnu_Video_Settings::normalize_pull_zone( $input['pull_zone'] ?? '' );

		// Same mask-preserve handling as api_key just above, and for
		// the same reason: render_page() shows a masked placeholder
		// for this field too, so an unchanged submission must not
		// overwrite a previously saved key with blank text.
		$posted_token_key = trim( $input['cdn_token_auth_key'] ?? '' );
		if ( '' !== $posted_token_key && self::MASK_PLACEHOLDER !== $posted_token_key ) {
			$clean['cdn_token_auth_key'] = sanitize_text_field( $posted_token_key );
		} else {
			$clean['cdn_token_auth_key'] = Nahnu_Video_Settings::get( 'cdn_token_auth_key', '' );
		}

		// Preserve the existing API key if the field was left untouched,
		// the render_page() method outputs a masked placeholder rather
		// than the real key, so an empty/unchanged submission must NOT
		// overwrite a previously saved key with blank text.
		$posted_key = trim( $input['api_key'] ?? '' );
		if ( '' !== $posted_key && self::MASK_PLACEHOLDER !== $posted_key ) {
			$clean['api_key'] = sanitize_text_field( $posted_key );
		} else {
			$clean['api_key'] = Nahnu_Video_Settings::get( 'api_key', '' );
		}

		$clean['autoplay']          = ! empty( $input['autoplay'] );
		$clean['loop']              = ! empty( $input['loop'] );
		$clean['muted']             = ! empty( $input['muted'] );
		$clean['preload']           = ! empty( $input['preload'] );
		$clean['responsive']        = ! empty( $input['responsive'] );
		$clean['chromecast']        = ! empty( $input['chromecast'] );
		$clean['disable_airplay']   = ! empty( $input['disable_airplay'] );
		$clean['show_speed']        = ! empty( $input['show_speed'] );
		$clean['remember_position'] = ! empty( $input['remember_position'] );
		$clean['compact_controls']  = ! empty( $input['compact_controls'] );
		$clean['hover_preview']     = ! empty( $input['hover_preview'] );

		$clean['label_bg_color']   = self::sanitize_hex_color( $input['label_bg_color'] ?? '', '#4a7c3f' );
		$clean['label_text_color'] = self::sanitize_hex_color( $input['label_text_color'] ?? '', '#ffffff' );
		$clean['delete_data_on_uninstall'] = ! empty( $input['delete_data_on_uninstall'] );

		$columns                  = isset( $input['default_columns'] ) ? (int) $input['default_columns'] : 3;
		$clean['default_columns'] = min( 6, max( 1, $columns ) );

		$columns_tablet                  = isset( $input['default_columns_tablet'] ) ? (int) $input['default_columns_tablet'] : 2;
		$clean['default_columns_tablet'] = min( 6, max( 1, $columns_tablet ) );

		$columns_mobile                  = isset( $input['default_columns_mobile'] ) ? (int) $input['default_columns_mobile'] : 1;
		$clean['default_columns_mobile'] = min( 6, max( 1, $columns_mobile ) );

		$auto_sync          = $input['auto_sync'] ?? 'off';
		$clean['auto_sync'] = array_key_exists( $auto_sync, array( 'off' => 1 ) + Nahnu_Video_Sync::SCHEDULE_MAP ) ? $auto_sync : 'off';

		// Not user-editable via this form, preserve whatever the sync
		// engine last wrote so saving Settings never blanks it out.
		$clean['last_synced'] = Nahnu_Video_Settings::get( 'last_synced', '' );

		add_settings_error(
			Nahnu_Video_Settings::OPTION_KEY,
			'nahnu_video_settings_saved',
			__( 'Settings saved.', 'nahnu-video-for-bunny-stream-bunny-net' ),
			'success'
		);

		return wp_parse_args( $clean, Nahnu_Video_Settings::get_defaults() );
	}

	/** Placeholder shown for a saved API key instead of the real value. */
	const MASK_PLACEHOLDER = '__nahnu_video_unchanged__';

	/**
	 * Validates a hex color from a <input type="color"> field (browsers
	 * always submit these as "#rrggbb", but never trust that blindly
	 * from raw $_POST) and falls back to a safe default if it's missing
	 * or malformed rather than saving garbage into the option.
	 *
	 * @param string $value
	 * @param string $fallback
	 * @return string
	 */
	private static function sanitize_hex_color( $value, $fallback ) {
		$sanitized = sanitize_hex_color( $value );
		return $sanitized ? $sanitized : $fallback;
	}

	/**
	 * Only load our admin JS/CSS on this specific settings page, never
	 * globally, so this plugin can't slow down or visually collide with
	 * every other admin screen on the site.
	 *
	 * @param string $hook_suffix
	 */
	public static function enqueue_assets( $hook_suffix ) {
		if ( strpos( $hook_suffix, self::PAGE_SLUG ) === false ) {
			return;
		}

		wp_enqueue_style(
			'nahnu-video-admin',
			NAHNU_VIDEO_URL . 'assets/css/admin.css',
			array(),
			NAHNU_VIDEO_VERSION
		);

		wp_enqueue_script(
			'nahnu-video-admin-settings',
			NAHNU_VIDEO_URL . 'assets/js/admin-settings.js',
			array(),
			NAHNU_VIDEO_VERSION,
			true
		);

		wp_localize_script(
			'nahnu-video-admin-settings',
			'NahnuVideoAdmin',
			array(
				'ajaxUrl'          => admin_url( 'admin-ajax.php' ),
				'testNonce'        => wp_create_nonce( 'nahnu_video_test_connection' ),
				'syncNonce'        => wp_create_nonce( 'nahnu_video_sync' ),
				'statsNonce'       => wp_create_nonce( 'nahnu_video_stats' ),
				'i18n'             => array(
					'testing'      => __( 'Testing…', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'syncing'      => __( 'Syncing…', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'refreshing'   => __( 'Refreshing…', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'connected'    => __( 'Connected', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'disconnected' => __( 'Connection failed', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'syncDone'     => __( 'Sync complete', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'statsDone'    => __( 'Stats refreshed', 'nahnu-video-for-bunny-stream-bunny-net' ),
				),
			)
		);
	}

	/**
	 * AJAX: validates whatever credentials are currently typed in the
	 * form (not necessarily saved yet), so "Test Connection" gives an
	 * honest answer before the user commits by clicking Save.
	 */
	public static function ajax_test_connection() {
		check_ajax_referer( 'nahnu_video_test_connection', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'nahnu-video-for-bunny-stream-bunny-net' ) ), 403 );
		}

		$library_id = isset( $_POST['library_id'] ) ? sanitize_text_field( wp_unslash( $_POST['library_id'] ) ) : '';
		$api_key    = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';

		// If the masked placeholder came back untouched, fall back to the
		// already-saved key so testing works without retyping it.
		if ( '' === $api_key || self::MASK_PLACEHOLDER === $api_key ) {
			$api_key = Nahnu_Video_Settings::get( 'api_key', '' );
		}

		$api    = new Nahnu_Video_Bunny_API( $library_id, $api_key );
		$result = $api->test_connection();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array( 'message' => __( 'Connection successful.', 'nahnu-video-for-bunny-stream-bunny-net' ) ) );
	}

	/**
	 * Renders the Settings page itself, the four cards from the mockup
	 * (API Connection, Playback & Preview Defaults, Default Grid Layout,
	 * Library Sync), all inside one form that saves as a single option.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings   = Nahnu_Video_Settings::get_all();
		$has_key    = ! empty( $settings['api_key'] );
		$has_token_key = ! empty( $settings['cdn_token_auth_key'] );
		$last_sync  = $settings['last_synced'] ? human_time_diff( strtotime( $settings['last_synced'] ), current_time( 'timestamp' ) ) . ' ' . __( 'ago', 'nahnu-video-for-bunny-stream-bunny-net' ) : __( 'Never', 'nahnu-video-for-bunny-stream-bunny-net' );
		?>
		<div class="wrap nahnu-video-settings">
			<div class="nahnu-page-title-row">
				<h1><?php esc_html_e( 'Nahnu Video Settings', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h1>
				<span id="nahnu-connection-status" class="nahnu-status-pill <?php echo esc_attr( $has_key ? 'is-connected' : 'is-disconnected' ); ?>">
					<?php echo $has_key ? esc_html__( 'Connected', 'nahnu-video-for-bunny-stream-bunny-net' ) : esc_html__( 'Not connected', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>
				</span>
			</div>
			<p class="description"><?php esc_html_e( 'Connect your Bunny Stream library and set the defaults new videos and shortcodes will use.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>

			<?php settings_errors( Nahnu_Video_Settings::OPTION_KEY ); ?>

			<div class="nahnu-settings-shell">
				<nav class="nahnu-settings-nav" aria-label="<?php esc_attr_e( 'Settings sections', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>">
					<a href="#section-api"><?php esc_html_e( 'API Connection', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></a>
					<a href="#section-player"><?php esc_html_e( 'Player Parameters', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></a>
					<a href="#section-hover"><?php esc_html_e( 'Hover Preview', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></a>
					<a href="#section-brand"><?php esc_html_e( 'Label Colors', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></a>
					<a href="#section-grid"><?php esc_html_e( 'Default Grid Layout', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></a>
					<a href="#section-sync"><?php esc_html_e( 'Library Sync', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></a>
					<a href="#section-stats"><?php esc_html_e( 'Statistics', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></a>
					<a href="#section-webhook"><?php esc_html_e( 'Bunny Webhook', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></a>
					<a href="#section-advanced"><?php esc_html_e( 'Advanced', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></a>
				</nav>

				<div class="nahnu-settings-main">

			<form method="post" action="options.php">
				<?php settings_fields( 'nahnu_video_settings_group' ); ?>
				<?php $opt = Nahnu_Video_Settings::OPTION_KEY; ?>
				<?php // Preserve the Advanced card's own setting since it lives in a separate <form> below. ?>
				<input type="hidden" name="<?php echo esc_attr( $opt ); ?>[delete_data_on_uninstall]" value="<?php echo $settings['delete_data_on_uninstall'] ? '1' : '0'; ?>">

				<!-- API Connection -->
				<div class="nahnu-card" id="section-api">
					<h2><?php esc_html_e( 'API Connection', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
					<p class="nahnu-card-desc"><?php esc_html_e( 'Found in your Bunny dashboard under Stream → your library → API.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>

					<div class="nahnu-row">
						<label for="library_id"><?php esc_html_e( 'Library ID', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<div class="nahnu-field">
							<input type="text" id="library_id" name="<?php echo esc_attr( $opt ); ?>[library_id]" value="<?php echo esc_attr( $settings['library_id'] ); ?>">
						</div>
					</div>

					<div class="nahnu-row">
						<label for="api_key"><?php esc_html_e( 'Stream API Key', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<div class="nahnu-field">
							<input type="password" id="api_key" name="<?php echo esc_attr( $opt ); ?>[api_key]"
								value="<?php echo $has_key ? esc_attr( self::MASK_PLACEHOLDER ) : ''; ?>"
								autocomplete="new-password">
							<p class="description"><?php esc_html_e( 'Sent as the AccessKey header on every request. Leave unchanged to keep your saved key.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
						</div>
					</div>

					<div class="nahnu-row">
						<label for="pull_zone"><?php esc_html_e( 'Pull Zone', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<div class="nahnu-field">
							<input type="text" id="pull_zone" name="<?php echo esc_attr( $opt ); ?>[pull_zone]" value="<?php echo esc_attr( $settings['pull_zone'] ); ?>" placeholder="vz-yourzone-123">
							<p class="description"><?php esc_html_e( 'Just the zone name shown on your Bunny library\'s Pull Zone card (e.g. "vz-yourzone-123"), not the full domain. We add ".b-cdn.net" automatically.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
						</div>
					</div>

					<div class="nahnu-row">
						<label for="cdn_token_auth_key"><?php esc_html_e( 'Token Authentication Key', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<div class="nahnu-field">
							<input type="password" id="cdn_token_auth_key" name="<?php echo esc_attr( $opt ); ?>[cdn_token_auth_key]"
								value="<?php echo $has_token_key ? esc_attr( self::MASK_PLACEHOLDER ) : ''; ?>"
								autocomplete="new-password">
							<p class="description"><?php esc_html_e( 'Optional. Only needed if your Pull Zone has "Block Direct URL File Access" or Token Authentication turned on in Bunny → Pull Zone → Security. Find the security key there, not on the Stream library\'s API page (it\'s a different key). Leave blank to keep thumbnail/preview/hover-preview URLs unsigned, as before. Leave unchanged to keep your saved key.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
						</div>
					</div>

					<div class="nahnu-row">
						<label></label>
						<div class="nahnu-field">
							<button type="button" id="nahnu-test-connection" class="button"><?php esc_html_e( 'Test Connection', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
							<span id="nahnu-test-result" class="nahnu-inline-result"></span>
						</div>
					</div>
				</div>

				<!-- Bunny embed player parameters -->
				<div class="nahnu-card" id="section-player">
					<h2><?php esc_html_e( 'Bunny Player Parameters', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
					<p class="nahnu-card-desc">
						<?php esc_html_e( 'These map directly to the embed URL parameters Bunny\'s player documents. The player\'s own accent color is a library-wide setting in your Bunny dashboard, not something this plugin controls. See Label Colors below for what this plugin does style itself.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>
					</p>

					<div class="nahnu-row">
						<label><?php esc_html_e( 'Autoplay', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<div class="nahnu-field">
							<label class="nahnu-toggle-row">
								<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[autoplay]" value="1" <?php checked( $settings['autoplay'] ); ?>>
								<span class="nahnu-toggle-visual"></span>
								<?php esc_html_e( 'Start playing automatically as soon as the embed loads', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Off by default. Most browsers block autoplay with sound anyway, so Bunny\'s own player is usually a better first impression: its own thumbnail, its own play button, one click to start.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
						</div>
					</div>

					<div class="nahnu-row">
						<label><?php esc_html_e( 'Loop', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<div class="nahnu-field">
							<label class="nahnu-toggle-row">
								<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[loop]" value="1" <?php checked( $settings['loop'] ); ?>>
								<span class="nahnu-toggle-visual"></span>
								<?php esc_html_e( 'Restart automatically when a video finishes', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>
							</label>
						</div>
					</div>

					<div class="nahnu-row">
						<label><?php esc_html_e( 'Start muted', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<div class="nahnu-field">
							<label class="nahnu-toggle-row">
								<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[muted]" value="1" <?php checked( $settings['muted'] ); ?>>
								<span class="nahnu-toggle-visual"></span>
								<?php esc_html_e( 'Video starts with sound off (viewers can unmute)', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>
							</label>
						</div>
					</div>

					<div class="nahnu-row">
						<label><?php esc_html_e( 'Preload', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<div class="nahnu-field">
							<label class="nahnu-toggle-row">
								<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[preload]" value="1" <?php checked( $settings['preload'] ); ?>>
								<span class="nahnu-toggle-visual"></span>
								<?php esc_html_e( 'Start buffering the video before the viewer clicks play', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Faster playback start, at the cost of loading video data for embeds that might never be clicked. Can be overridden per video in Video Control.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
						</div>
					</div>

					<div class="nahnu-row">
						<label><?php esc_html_e( 'Responsive sizing', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<div class="nahnu-field">
							<label class="nahnu-toggle-row">
								<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[responsive]" value="1" <?php checked( $settings['responsive'] ); ?>>
								<span class="nahnu-toggle-visual"></span>
								<?php esc_html_e( "Let Bunny's player fill and resize with its container", 'nahnu-video-for-bunny-stream-bunny-net' ); ?>
							</label>
						</div>
					</div>

					<div class="nahnu-row">
						<label><?php esc_html_e( 'Chromecast', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<div class="nahnu-field">
							<label class="nahnu-toggle-row">
								<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[chromecast]" value="1" <?php checked( $settings['chromecast'] ); ?>>
								<span class="nahnu-toggle-visual"></span>
								<?php esc_html_e( 'Show the Chromecast button in the player', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>
							</label>
						</div>
					</div>

					<div class="nahnu-row">
						<label><?php esc_html_e( 'AirPlay', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<div class="nahnu-field">
							<label class="nahnu-toggle-row">
								<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[disable_airplay]" value="1" <?php checked( $settings['disable_airplay'] ); ?>>
								<span class="nahnu-toggle-visual"></span>
								<?php esc_html_e( 'Disable AirPlay support', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>
							</label>
						</div>
					</div>

					<div class="nahnu-row">
						<label><?php esc_html_e( 'Speed control', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<div class="nahnu-field">
							<label class="nahnu-toggle-row">
								<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[show_speed]" value="1" <?php checked( $settings['show_speed'] ); ?>>
								<span class="nahnu-toggle-visual"></span>
								<?php esc_html_e( 'Let viewers change playback speed', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>
							</label>
						</div>
					</div>

					<div class="nahnu-row">
						<label><?php esc_html_e( 'Remember position', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<div class="nahnu-field">
							<label class="nahnu-toggle-row">
								<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[remember_position]" value="1" <?php checked( $settings['remember_position'] ); ?>>
								<span class="nahnu-toggle-visual"></span>
								<?php esc_html_e( "Resume where a viewer's browser left off last time", 'nahnu-video-for-bunny-stream-bunny-net' ); ?>
							</label>
						</div>
					</div>

					<div class="nahnu-row">
						<label><?php esc_html_e( 'Compact controls', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<div class="nahnu-field">
							<label class="nahnu-toggle-row">
								<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[compact_controls]" value="1" <?php checked( $settings['compact_controls'] ); ?>>
								<span class="nahnu-toggle-visual"></span>
								<?php esc_html_e( 'A more streamlined control bar, good for small embeds', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>
							</label>
						</div>
					</div>
				</div>

				<!-- Hover preview -->
				<div class="nahnu-card" id="section-hover">
					<h2><?php esc_html_e( 'Hover Preview', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
					<p class="nahnu-card-desc">
						<?php esc_html_e( 'Not a Bunny player parameter, this plugin\'s own front-end behavior for [bunny_video] and [bunny_grid]: a short, silent, looping clip plays over the thumbnail when a visitor hovers it, before they click, the way YouTube/Vimeo thumbnails do. Uses Bunny\'s own preview_hq.webm/mp4 files, generated automatically for every video, with nothing extra to configure on Bunny\'s side.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>
					</p>

					<div class="nahnu-row">
						<label><?php esc_html_e( 'Preview on hover', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<div class="nahnu-field">
							<label class="nahnu-toggle-row">
								<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[hover_preview]" value="1" <?php checked( $settings['hover_preview'] ); ?>>
								<span class="nahnu-toggle-visual"></span>
								<?php esc_html_e( 'Play a short preview clip when a visitor hovers the video thumbnail', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Off by default. The preview layer never intercepts clicks, so it\'s always safe to click straight through to Bunny\'s player underneath, even while a preview is playing.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
						</div>
					</div>
				</div>

				<!-- Brand & label colors -->
				<div class="nahnu-card" id="section-brand">
					<h2><?php esc_html_e( 'Label Colors', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
					<p class="nahnu-card-desc"><?php esc_html_e( 'Applied to the [bunny_video] "label" corner badge (e.g. "NEW"), the only overlay this plugin renders directly. Bunny\'s own player chrome isn\'t controllable through this plugin.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>

					<div class="nahnu-row">
						<label for="label_bg_color"><?php esc_html_e( 'Label background', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<div class="nahnu-field">
							<input type="color" id="label_bg_color" name="<?php echo esc_attr( $opt ); ?>[label_bg_color]" value="<?php echo esc_attr( $settings['label_bg_color'] ); ?>">
							<p class="description"><?php esc_html_e( 'Default background color for the [bunny_video] "label" corner badge (e.g. "NEW"). Overridable per video.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
						</div>
					</div>


					<div class="nahnu-row">
						<label for="label_text_color"><?php esc_html_e( 'Label text', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<div class="nahnu-field">
							<input type="color" id="label_text_color" name="<?php echo esc_attr( $opt ); ?>[label_text_color]" value="<?php echo esc_attr( $settings['label_text_color'] ); ?>">
						</div>
					</div>
				</div>

				<!-- Default Grid Layout -->
				<div class="nahnu-card" id="section-grid">
					<h2><?php esc_html_e( 'Default Grid Layout', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
					<p class="nahnu-card-desc"><?php esc_html_e( 'Starting column counts for [bunny_grid] at each breakpoint, used whenever a shortcode/block doesn\'t set its own.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>

					<div class="nahnu-row">
						<label><?php esc_html_e( 'Desktop columns', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<div class="nahnu-field">
							<div class="nahnu-col-picker">
								<?php for ( $i = 1; $i <= 6; $i++ ) : ?>
									<label class="nahnu-col-swatch <?php echo ( (int) $settings['default_columns'] === $i ) ? 'is-selected' : ''; ?>">
										<input type="radio" name="<?php echo esc_attr( $opt ); ?>[default_columns]" value="<?php echo esc_attr( $i ); ?>" <?php checked( (int) $settings['default_columns'], $i ); ?>>
										<?php echo esc_html( $i ); ?>
									</label>
								<?php endfor; ?>
							</div>
							<p class="description"><?php esc_html_e( 'Screens wider than 782px.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
						</div>
					</div>

					<div class="nahnu-row">
						<label><?php esc_html_e( 'Tablet columns', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<div class="nahnu-field">
							<div class="nahnu-col-picker">
								<?php for ( $i = 1; $i <= 6; $i++ ) : ?>
									<label class="nahnu-col-swatch <?php echo ( (int) $settings['default_columns_tablet'] === $i ) ? 'is-selected' : ''; ?>">
										<input type="radio" name="<?php echo esc_attr( $opt ); ?>[default_columns_tablet]" value="<?php echo esc_attr( $i ); ?>" <?php checked( (int) $settings['default_columns_tablet'], $i ); ?>>
										<?php echo esc_html( $i ); ?>
									</label>
								<?php endfor; ?>
							</div>
							<p class="description"><?php esc_html_e( '481px to 782px.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
						</div>
					</div>

					<div class="nahnu-row">
						<label><?php esc_html_e( 'Mobile columns', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<div class="nahnu-field">
							<div class="nahnu-col-picker">
								<?php for ( $i = 1; $i <= 6; $i++ ) : ?>
									<label class="nahnu-col-swatch <?php echo ( (int) $settings['default_columns_mobile'] === $i ) ? 'is-selected' : ''; ?>">
										<input type="radio" name="<?php echo esc_attr( $opt ); ?>[default_columns_mobile]" value="<?php echo esc_attr( $i ); ?>" <?php checked( (int) $settings['default_columns_mobile'], $i ); ?>>
										<?php echo esc_html( $i ); ?>
									</label>
								<?php endfor; ?>
							</div>
							<p class="description"><?php esc_html_e( '480px and narrower.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
						</div>
					</div>
				</div>

				<!-- Library Sync -->
				<div class="nahnu-card" id="section-sync">
					<h2><?php esc_html_e( 'Library Sync', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
					<p class="nahnu-card-desc"><?php esc_html_e( 'Pull videos in from Bunny so they can be tagged, categorized, and embedded here.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>

					<div class="nahnu-sync-status">
						<span id="nahnu-last-synced">
							<?php
							printf(
								/* translators: %s: human-readable time since last sync, e.g. "12 minutes ago" */
								esc_html__( 'Last synced: %s', 'nahnu-video-for-bunny-stream-bunny-net' ),
								esc_html( $last_sync )
							);
							?>
						</span>
					</div>

					<div class="nahnu-row">
						<label for="auto_sync"><?php esc_html_e( 'Auto-sync', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
						<div class="nahnu-field">
							<select id="auto_sync" name="<?php echo esc_attr( $opt ); ?>[auto_sync]">
								<option value="off" <?php selected( $settings['auto_sync'], 'off' ); ?>><?php esc_html_e( 'Off (import manually)', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
								<option value="15min" <?php selected( $settings['auto_sync'], '15min' ); ?>><?php esc_html_e( 'Every 15 minutes', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
								<option value="hourly" <?php selected( $settings['auto_sync'], 'hourly' ); ?>><?php esc_html_e( 'Hourly', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
								<option value="daily" <?php selected( $settings['auto_sync'], 'daily' ); ?>><?php esc_html_e( 'Daily', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'If this is off, WordPress only picks up changes made in Bunny\'s dashboard when you click "Sync Now" yourself.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
						</div>
					</div>

					<div class="nahnu-row">
						<label></label>
						<div class="nahnu-field">
							<button type="button" id="nahnu-sync-now" class="button button-primary"><?php esc_html_e( 'Sync Now', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
							<span id="nahnu-sync-result" class="nahnu-inline-result"></span>
							<p class="description">
								<?php esc_html_e( 'Sync pulls in new videos, but it also refreshes everything about videos you\'ve already synced: title, duration, view count, and the cover photo/thumbnail. Click it again any time you change something for a video directly in Bunny\'s dashboard (a new title, a different cover photo, a new upload replacing an old one) so WordPress reflects it. WordPress never overwrites anything you\'ve set yourself here, like categories, tags, or an already-published/draft status. Videos you deleted in Bunny are moved to the Trash here (never deleted outright), so you can restore one if it was a mistake.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>
							</p>
						</div>
					</div>
				</div>

				<?php submit_button( __( 'Save Changes', 'nahnu-video-for-bunny-stream-bunny-net' ) ); ?>
			</form>

			<!-- Statistics, outside the main settings form since these
			     buttons trigger an action, not a value being saved. -->
			<div class="nahnu-card" id="section-stats">
				<h2><?php esc_html_e( 'Statistics', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
				<p class="nahnu-card-desc"><?php esc_html_e( 'Play counts update automatically with every sync. Watch time comes from a separate, heavier Bunny API call and refreshes once daily in the background. Use this to pull it sooner.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>

				<div class="nahnu-row">
					<label></label>
					<div class="nahnu-field">
						<button type="button" id="nahnu-refresh-all-stats" class="button"><?php esc_html_e( 'Refresh All Stats Now', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
						<span id="nahnu-stats-result" class="nahnu-inline-result"></span>
						<p class="description"><?php esc_html_e( 'On a large library this can take a little while, since it\'s one Bunny API call per video, run sequentially.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
					</div>
				</div>
			</div>

			<!-- Bunny webhook, outside the main form: nothing here is a saved
			     setting, and the only action (new key) has its own form. -->
			<div class="nahnu-card" id="section-webhook">
				<h2><?php esc_html_e( 'Bunny Webhook (optional)', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
				<p class="nahnu-card-desc"><?php esc_html_e( 'Paste this URL into Bunny under Stream → your library → API → Webhook URL. Bunny then tells WordPress the moment a video is uploaded, finishes encoding, or changes, so new videos and their thumbnails show up here within seconds instead of at the next sync.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>

				<?php
				$webhook_flag = 'nahnu_video_webhook_regenerated_' . get_current_user_id();
				$webhook_regenerated = (bool) get_transient( $webhook_flag );
				if ( $webhook_regenerated ) {
					delete_transient( $webhook_flag );
				}
				?>
				<?php if ( $webhook_regenerated ) : ?>
					<div class="notice notice-success inline"><p><?php esc_html_e( 'New webhook URL created. Update it in Bunny, the old one no longer works.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p></div>
				<?php endif; ?>

				<div class="nahnu-row">
					<label for="nahnu-webhook-url"><?php esc_html_e( 'Webhook URL', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
					<div class="nahnu-field">
						<input type="text" id="nahnu-webhook-url" class="large-text code" readonly value="<?php echo esc_attr( Nahnu_Video_Integration::webhook_url() ); ?>">
						<button type="button" class="button" id="nahnu-copy-webhook"><?php esc_html_e( 'Copy', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
						<span id="nahnu-webhook-copy-result" class="nahnu-inline-result"></span>
						<p class="description"><?php esc_html_e( 'The URL contains a secret key, so treat it like a password. Not required: without it, scheduled sync and the automatic "still encoding" checks still pick everything up, just less quickly.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
					</div>
				</div>

				<div class="nahnu-row">
					<label></label>
					<div class="nahnu-field">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="nahnu_video_regenerate_webhook">
							<?php wp_nonce_field( 'nahnu_video_regenerate_webhook' ); ?>
							<?php submit_button( __( 'Create New Webhook URL', 'nahnu-video-for-bunny-stream-bunny-net' ), 'secondary', 'submit', false ); ?>
						</form>
						<p class="description"><?php esc_html_e( 'Only needed if the URL was shared somewhere it shouldn\'t be. The current URL stops working immediately.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
					</div>
				</div>
			</div>

			<!-- Advanced / Uninstall, outside the main form on purpose: this
			     is intentionally not part of the same "Save Changes" flow as
			     everyday settings, to avoid someone toggling it by accident
			     while updating unrelated fields. -->
			<div class="nahnu-card nahnu-card-danger" id="section-advanced">
				<h2><?php esc_html_e( 'Advanced', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></h2>
				<p class="nahnu-card-desc"><?php esc_html_e( 'Controls what happens if this plugin is ever deleted (not just deactivated).', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
				<form method="post" action="options.php">
					<?php settings_fields( 'nahnu_video_settings_group' ); ?>
					<?php
					// Re-submit every other saved value unchanged so this
					// second, separate form doesn't reset the rest of the
					// option array back to defaults on submit.
					foreach ( $settings as $key => $value ) {
						if ( 'delete_data_on_uninstall' === $key || 'api_key' === $key || 'cdn_token_auth_key' === $key ) {
							continue;
						}
						if ( is_bool( $value ) ) {
							if ( $value ) {
								echo '<input type="hidden" name="' . esc_attr( $opt ) . '[' . esc_attr( $key ) . ']" value="1">';
							}
						} else {
							echo '<input type="hidden" name="' . esc_attr( $opt ) . '[' . esc_attr( $key ) . ']" value="' . esc_attr( $value ) . '">';
						}
					}
					?>
					<input type="hidden" name="<?php echo esc_attr( $opt ); ?>[api_key]" value="<?php echo esc_attr( self::MASK_PLACEHOLDER ); ?>">
					<input type="hidden" name="<?php echo esc_attr( $opt ); ?>[cdn_token_auth_key]" value="<?php echo esc_attr( self::MASK_PLACEHOLDER ); ?>">
					<label class="nahnu-toggle-row">
						<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[delete_data_on_uninstall]" value="1" <?php checked( $settings['delete_data_on_uninstall'] ); ?>>
						<span class="nahnu-toggle-visual"></span>
						<?php esc_html_e( 'Delete all synced videos, categories, tags, and settings when this plugin is deleted', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>
					</label>
					<p class="description"><?php esc_html_e( 'Off by default. Your Bunny Stream library itself is never affected either way. This only controls data stored in WordPress.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
					<?php submit_button( __( 'Save Advanced Setting', 'nahnu-video-for-bunny-stream-bunny-net' ), 'secondary' ); ?>
				</form>
			</div>

				</div><!-- .nahnu-settings-main -->
			</div><!-- .nahnu-settings-shell -->
		</div>
		<?php
	}

	/**
	 * Creates a new webhook secret (so any old webhook URL stops working)
	 * and goes back to the Settings page.
	 */
	public static function handle_regenerate_webhook() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'nahnu-video-for-bunny-stream-bunny-net' ), 403 );
		}
		check_admin_referer( 'nahnu_video_regenerate_webhook' );

		Nahnu_Video_Integration::regenerate_webhook_secret();

		// One-time "done" notice for this admin, shown on the next page load.
		set_transient( 'nahnu_video_webhook_regenerated_' . get_current_user_id(), 1, MINUTE_IN_SECONDS );

		wp_safe_redirect( admin_url( 'edit.php?post_type=' . Nahnu_Video_Post_Type::POST_TYPE . '&page=' . self::PAGE_SLUG ) . '#section-webhook' );
		exit;
	}
}
