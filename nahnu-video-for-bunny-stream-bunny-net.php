<?php
/**
 * Plugin Name:       Nahnu Video For Bunny Stream (Bunny.net)
 * Plugin URI:        https://www.nahnuplugins.com/wordpress-plugins/
 * Description:       Add, organize, and embed Bunny Stream videos in WordPress with shortcodes and a block editor picker. A free Nahnu Plugins add-on for WP SuperDocs.
 * Version:           1.0.4
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Ja1me4
 * Author URI:        https://www.nahnuplugins.com/
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       nahnu-video-for-bunny-stream-bunny-net
 */

// No direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Core plugin constants. Every path/URL other files need flows from these,
 * so bumping the version or moving the plugin later only touches this block.
 */
define( 'NAHNU_VIDEO_VERSION', '1.0.4' );
define( 'NAHNU_VIDEO_FILE', __FILE__ );
define( 'NAHNU_VIDEO_PATH', plugin_dir_path( __FILE__ ) );
define( 'NAHNU_VIDEO_URL', plugin_dir_url( __FILE__ ) );
define( 'NAHNU_VIDEO_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Class autoloading.
 *
 * Phase 1 only ships two classes, but this keeps every later phase
 * (settings, shortcodes, blocks, list table) drop-in, no require_once
 * list to maintain by hand.
 *
 * File naming convention: class-nahnu-video-{name}.php in /includes,
 * mirroring WordPress core's own naming convention.
 */
spl_autoload_register(
	function ( $class_name ) {
		if ( strpos( $class_name, 'Nahnu_Video_' ) !== 0 ) {
			return;
		}

		$file_name = 'class-' . strtolower( str_replace( '_', '-', $class_name ) ) . '.php';
		$file_path = NAHNU_VIDEO_PATH . 'includes/' . $file_name;

		if ( file_exists( $file_path ) ) {
			require_once $file_path;
		}
	}
);

/**
 * Public procedural functions (nahnu_video_get_stats(), etc.) for other
 * plugins to call. Required directly rather than autoloaded since the
 * autoloader above only resolves class names, and these are functions,
 * loaded unconditionally on every request so they're always callable
 * the moment another plugin's code runs, not just after some later hook.
 */
require_once NAHNU_VIDEO_PATH . 'includes/nahnu-video-functions.php';

/**
 * Boot the plugin once all other plugins have loaded, so we don't
 * accidentally register anything before WordPress itself is ready.
 */
function nahnu_video_init() {
	// Load translations.
	load_plugin_textdomain( 'nahnu-video-for-bunny-stream-bunny-net', false, dirname( NAHNU_VIDEO_BASENAME ) . '/languages' );

	/*
	 * Needed on every kind of request (front end, REST, cron, admin).
	 */

	// Registers the nahnu_video CPT and its two taxonomies.
	Nahnu_Video_Post_Type::init();

	// Sync engine: manual "Sync Now" AJAX handler + WP-Cron auto-sync.
	Nahnu_Video_Sync::init();

	// [bunny_video] and [bunny_grid] shortcodes.
	Nahnu_Video_Shortcodes::init();

	// Play count / watch time statistics: Bunny refresh, storage, and
	// the public API (function + REST) for other plugins to consume.
	Nahnu_Video_Stats::init();

	// Block editor: "Nahnu Video" and "Nahnu Video Grid" blocks.
	Nahnu_Video_Blocks::init();

	// Integration API for other plugins: single-video import/refresh/
	// remove by GUID, encoding retries, and the Bunny webhook endpoint.
	Nahnu_Video_Integration::init();

	/*
	 * Dashboard only (wp-admin pages and admin-ajax). Visitors' page views,
	 * REST requests and cron never load or run any of these classes, which
	 * is most of the plugin's code.
	 */
	if ( is_admin() ) {
		// Settings admin screen (menu, form, Test Connection, Sync Now button).
		Nahnu_Video_Admin_Settings::init();

		// Video Control: fully custom-designed grid/table page that replaces
		// the native "All Videos" screen (see redirect_all_videos()).
		Nahnu_Video_Control_Page::init();

		// Inline category/tag chip editing (add/remove/create via AJAX).
		Nahnu_Video_Term_Manager::init();

		// "Usage" admin screen, shortcode reference and examples.
		Nahnu_Video_Admin_Docs::init();

		// Shortcode Generator: pick videos, set every option, live preview, copy.
		Nahnu_Video_Generator_Page::init();

		// "About" admin screen, who makes this plugin.
		Nahnu_Video_Admin_About::init();

		// Self-hosted thumbnails for the block editor preview (admin-ajax image endpoint).
		Nahnu_Video_Thumbnail_Cache::init();

		// One-time, dismissible invitation to join the Nahnu Plugins newsletter.
		// Nothing is sent unless an admin presses Join.
		Nahnu_Video_Newsletter::init();
	}

	/**
	 * Fires once Nahnu Video has fully loaded and every public function
	 * and integration hook is ready to use. Other plugins can hook here
	 * (or check function_exists( 'nahnu_video_api_version' )) instead of
	 * testing for each function separately.
	 *
	 * @param string $api_version Integration API version, e.g. "1.0".
	 */
	do_action( 'nahnu_video_loaded', Nahnu_Video_Integration::API_VERSION );
}
add_action( 'plugins_loaded', 'nahnu_video_init' );

/**
 * Activation: register the CPT/taxonomies immediately so their rewrite
 * rules exist, then flush. Flushing on every page load would be wasteful,
 * so this only happens once, on activation.
 */
function nahnu_video_activate() {
	Nahnu_Video_Post_Type::init();
	flush_rewrite_rules();

	// Seed default settings if this is a first-time install.
	if ( false === get_option( 'nahnu_video_settings' ) ) {
		add_option( 'nahnu_video_settings', Nahnu_Video_Settings::get_defaults() );
	}
}
register_activation_hook( __FILE__, 'nahnu_video_activate' );

/**
 * Deactivation: flush rewrite rules so the CPT's URLs don't 404 after
 * the plugin is turned off, and clear the cron event so a deactivated
 * plugin doesn't keep silently syncing in the background. Deliberately
 * does NOT delete any video/settings data. That belongs in
 * uninstall.php (Phase 7), which only runs on delete.
 */
function nahnu_video_deactivate() {
	$timestamp = wp_next_scheduled( Nahnu_Video_Sync::CRON_HOOK );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, Nahnu_Video_Sync::CRON_HOOK );
	}

	$stats_timestamp = wp_next_scheduled( Nahnu_Video_Stats::CRON_HOOK );
	if ( $stats_timestamp ) {
		wp_unschedule_event( $stats_timestamp, Nahnu_Video_Stats::CRON_HOOK );
	}
	wp_unschedule_hook( Nahnu_Video_Stats::BATCH_HOOK );
	delete_transient( Nahnu_Video_Sync::LOCK_KEY );

	Nahnu_Video_Integration::clear_retries();

	flush_rewrite_rules();
}
register_deactivation_hook( __FILE__, 'nahnu_video_deactivate' );
