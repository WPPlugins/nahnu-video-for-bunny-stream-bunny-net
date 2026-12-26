<?php
/**
 * Fires only when the plugin is deleted from the Plugins screen, never
 * on deactivation. WordPress guarantees WP_UNINSTALL_PLUGIN is defined
 * when this file is legitimately invoked by core; if it isn't, someone
 * is trying to load this file directly, so bail immediately.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// This file runs standalone (WordPress does not load the rest of the
// plugin first), so pull in just the two class files whose constants
// and post-type/taxonomy slugs are needed below, not the full
// autoloader, which would register hooks we don't want firing here.
require_once __DIR__ . '/includes/class-nahnu-video-post-type.php';
require_once __DIR__ . '/includes/class-nahnu-video-sync.php';
require_once __DIR__ . '/includes/class-nahnu-video-stats.php';
require_once __DIR__ . '/includes/class-nahnu-video-integration.php';
require_once __DIR__ . '/includes/class-nahnu-video-thumbnail-cache.php';

// Always safe to do regardless of the opt-in setting below: clear the
// cron events so nothing keeps firing for a plugin that no longer
// exists on disk.
$timestamp = wp_next_scheduled( Nahnu_Video_Sync::CRON_HOOK );
if ( $timestamp ) {
	wp_unschedule_event( $timestamp, Nahnu_Video_Sync::CRON_HOOK );
}
$stats_timestamp = wp_next_scheduled( Nahnu_Video_Stats::CRON_HOOK );
if ( $stats_timestamp ) {
	wp_unschedule_event( $stats_timestamp, Nahnu_Video_Stats::CRON_HOOK );
}
Nahnu_Video_Integration::clear_retries();
wp_unschedule_hook( Nahnu_Video_Stats::BATCH_HOOK );
delete_transient( Nahnu_Video_Sync::LOCK_KEY );

// The webhook secret is a plugin internal, not site content, so it's
// always removed. A reinstall just gets a new webhook URL. (Import locks
// delete themselves within a second of being created, so there's nothing
// to clean up for those.)
delete_option( Nahnu_Video_Integration::WEBHOOK_SECRET_OPTION );

// The newsletter invitation answer (joined / no thanks) is a plugin
// internal too, so a reinstall starts fresh.
delete_option( 'nahnu_video_newsletter' );

$settings = get_option( 'nahnu_video_settings', array() );
$should_delete_data = ! empty( $settings['delete_data_on_uninstall'] );

if ( ! $should_delete_data ) {
	// Default, safe path: leave every synced video, category, tag, and
	// setting exactly as it was. A site owner who reinstalls the plugin
	// later gets their library back untouched. Only the plugin's own
	// option row for settings is left in place too, deliberately.
	// Nothing destructive happens without explicit opt-in.
	return;
}

// Opt-in destructive path, the site owner explicitly checked "Delete
// all synced videos, categories, tags, and settings" in Settings.
$video_posts = get_posts(
	array(
		'post_type'      => Nahnu_Video_Post_Type::POST_TYPE,
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
	)
);

foreach ( $video_posts as $post_id ) {
	wp_delete_post( $post_id, true ); // true = bypass Trash, delete for real.
}

foreach ( array( Nahnu_Video_Post_Type::TAX_CATEGORY, Nahnu_Video_Post_Type::TAX_TAG ) as $taxonomy ) {
	$terms = get_terms(
		array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => false,
			'fields'     => 'ids',
		)
	);
	if ( ! is_wp_error( $terms ) ) {
		foreach ( $terms as $term_id ) {
			wp_delete_term( $term_id, $taxonomy );
		}
	}
}

delete_option( 'nahnu_video_settings' );

// The editor's locally cached thumbnail copies (wp-content/uploads/nahnu-video-thumbs).
Nahnu_Video_Thumbnail_Cache::clear_all();

// No manual multisite loop here: when this plugin is network-activated,
// WordPress core already calls this same uninstall.php once per site,
// switching blog context for each call, looping over get_sites()
// ourselves on top of that would double-process every site.
