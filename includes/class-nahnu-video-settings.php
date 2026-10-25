<?php
/**
 * Settings storage.
 *
 * Phase 1 only defines the shape of the settings array and a getter,
 * enough for the API wrapper and activation hook to have something real
 * to read. The actual Settings admin page (register_setting, sanitize
 * callbacks, the form from the mockup) is built in Phase 3. Defining
 * the schema now means Phase 3 is just UI, no data-model changes.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nahnu_Video_Settings {

	/** Single option row holding all plugin settings as an array. */
	const OPTION_KEY = 'nahnu_video_settings';

	/**
	 * In-memory cache for get_all(), populated on first read per
	 * request. Avoids rebuilding the defaults array and re-running the
	 * nahnu_video_default_settings filter on every single call,
	 * meaningful because get_all() runs once per video during grid
	 * rendering (via Nahnu_Video_Render::build_video_markup()), not just
	 * once per page. get_option() itself is already cheap (WP caches
	 * the option after its first DB read), so this only saves redundant
	 * CPU work, not queries, still worth avoiding N times over.
	 */
	private static $cache = null;

	/**
	 * Default values, used to seed the option on activation and as a
	 * fallback for any key a future version adds (so upgrades never
	 * hit an undefined-index notice).
	 *
	 * @return array
	 */
	public static function get_defaults() {
		$defaults = array(
			'library_id'        => '',
			'api_key'           => '',
			'pull_zone'         => '',
			// The security key from Bunny → Pull Zone → Security →
			// Token Authentication (a Pull Zone secret, NOT the Stream
			// API key above). Empty by default, every CDN URL this
			// plugin builds stays plain and unsigned until a key is
			// saved here. See Nahnu_Video_Bunny_API::sign_cdn_urls().
			'cdn_token_auth_key' => '',
			// Player Branding (Settings → Player Branding): colors for the
			// Nahnu Player, written into its CSS variables. Empty means
			// "use the player's own default".
			'player_key_color'     => '',
			'captions_font_color'  => '',
			'captions_background'  => '',
			// The following map directly to Bunny's own documented embed
			// URL query parameters (bunny.net/docs/stream/embedding,
			// verified directly against their current parameter table,
			// these are the only playback behaviors actually controllable
			// from outside Bunny's player chrome).
			'autoplay'          => false,
			'loop'              => false,
			'muted'             => false,
			'preload'           => false,
			'responsive'        => true,
			'chromecast'        => true,
			'disable_airplay'   => false,
			'show_speed'        => false,
			'remember_position' => false,
			'compact_controls'  => false,
			// Not a Bunny embed parameter either. This plugin's own
			// front-end behavior, matching the click-to-play card
			// pattern used elsewhere for video cards (thumbnail +
			// silent hover-preview clip + play button; the actual
			// live embed only loads once clicked), off by default,
			// same iframe-immediately behavior as before until
			// someone opts in.
			'hover_preview'     => false,
			// Which player renders videos: 'nahnu' (the Nahnu Player, the
			// default: Plyr + hls.js rendered on the page, colored from
			// Player Branding) or 'bunny' (Bunny's own iframe embed).
			// Overridable per shortcode/block with player="".
			'player_mode'       => 'nahnu',
			// Chromecast in the Nahnu Player. Off by default because turning
			// it on makes visitors' browsers load Google's Cast script from
			// www.gstatic.com (see Nahnu_Video_Render::ensure_local_player_assets()).
			// Unrelated to 'chromecast' above, which is Bunny's iframe player.
			'nahnu_cast'        => false,
			// Block editor thumbnail diagnostics notice. Off by default:
			// a troubleshooting aid only, see Settings → Block Editor.
			'editor_diagnostics' => false,
			// The block editor's live preview always uses the Nahnu Player
			// (it works better inside the editor). When true, the preview
			// uses Bunny's iframe player instead, for debugging / plugin
			// development. The published page is never affected.
			'editor_bunny_player' => false,
			'player_control_color' => '#ffffff',
			// Not a Bunny embed parameter: this plugin's own overlay
			// styling for the [bunny_video] "label" badge.
			'label_bg_color'    => '#4a7c3f',
			'label_text_color'  => '#ffffff',
			'default_columns'   => 3,
			'default_columns_tablet' => 2,
			'default_columns_mobile' => 1,
			'auto_sync'         => 'off', // off | 15min | hourly | daily
			'last_synced'       => '',
			// Off by default, on purpose: deleting the plugin should never
			// silently destroy a video library and its tags/categories
			// unless the site owner has explicitly opted in. See uninstall.php.
			'delete_data_on_uninstall' => false,
		);

		/**
		 * Filters this plugin's default settings, the hook point for a
		 * theme or companion plugin to pre-seed different defaults (e.g.
		 * a starter theme shipping its own brand color) rather than the
		 * ones a site owner would otherwise have to change by hand after
		 * activation. Runs every time defaults are read, not just once
		 * on activation, get_all()'s wp_parse_args() means a filtered-in
		 * key here only takes effect for a setting that hasn't been
		 * explicitly saved yet.
		 *
		 * @param array $defaults
		 */
		return apply_filters( 'nahnu_video_default_settings', $defaults );
	}

	/**
	 * Fetch all settings, merged over the defaults so a partially-saved
	 * or pre-upgrade option array never returns a missing key.
	 *
	 * @return array
	 */
	public static function get_all() {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$saved       = get_option( self::OPTION_KEY, array() );
		self::$cache = wp_parse_args( $saved, self::get_defaults() );
		return self::$cache;
	}

	/**
	 * Fetch a single setting by key.
	 *
	 * @param string $key
	 * @param mixed  $fallback Used only if the key doesn't exist even in defaults.
	 * @return mixed
	 */
	public static function get( $key, $fallback = null ) {
		$settings = self::get_all();
		return array_key_exists( $key, $settings ) ? $settings[ $key ] : $fallback;
	}

	/**
	 * Accepts whatever ends up in the pull_zone setting, just the zone
	 * name (the intended value), a full correct/typo'd hostname, or a
	 * pasted URL, and reduces it to the bare zone name.
	 *
	 * Called both when Settings is saved (Nahnu_Video_Admin_Settings)
	 * and every time a CDN URL is built (Nahnu_Video_Bunny_API), so a
	 * value saved before this normalization existed self-heals on the
	 * next page load rather than requiring the user to re-save Settings.
	 *
	 * @param string $raw
	 * @return string
	 */
	public static function normalize_pull_zone( $raw ) {
		$value = trim( (string) $raw );

		// Strip a pasted protocol and any path/trailing slash.
		$value = preg_replace( '#^https?://#i', '', $value );
		$value = rtrim( $value, '/' );
		$value = strtok( $value, '/' ); // Drop anything after the host, if a full URL was pasted.

		// Strip a full hostname suffix, correct or the ".b.cdn.net" typo,
		// down to just the zone name, get_cdn_urls() adds ".b-cdn.net" back.
		$value = preg_replace( '#\.b[.-]cdn\.net$#i', '', $value );

		return sanitize_text_field( $value );
	}

	/**
	 * Update one or more settings at once, merging with existing values
	 * so a partial update (e.g. just 'last_synced' after a sync run)
	 * never clobbers the rest of the saved settings.
	 *
	 * @param array $changes
	 * @return bool
	 */
	public static function update( array $changes ) {
		$current     = self::get_all();
		$updated     = array_merge( $current, $changes );
		$result      = update_option( self::OPTION_KEY, $updated );
		self::$cache = $updated; // Keep the in-memory cache correct for any later read in this same request.
		return $result;
	}
}
