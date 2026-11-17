<?php
/**
 * Uninstall handler for Clustova Commerce.
 *
 * @package ClustovaCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$clustova_options = array(
	'clustova_commerce_general',
	'clustova_feed_config',
	'clustova_health_score_settings',
	'clustova_acp_export_meta',
	'clustova_log_level',
	'clustova_encryption_key',
	'clustova_chatgpt_feed_settings',
	'clustova_chatgpt_feed_state',
	'clustova_chatgpt_feed_published',
	'clustova_chatgpt_feed_token',
	'clustova_chatgpt_feed_schedule',
	'clustova_chatgpt_feed_version',
	'clustova_chatgpt_feed_lock',
);

foreach ( $clustova_options as $clustova_option ) {
	delete_option( $clustova_option );
}

// Background work is scheduled exclusively via Action Scheduler (never WP-Cron),
// so it must be torn down with as_unschedule_all_actions.
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'clustova/acp_export' );
	as_unschedule_all_actions( 'clustova/full_feed_rebuild' );
	as_unschedule_all_actions( 'clustova/chatgpt_feed_start' );
	as_unschedule_all_actions( 'clustova/chatgpt_feed_batch' );
	as_unschedule_all_actions( 'clustova/chatgpt_feed_refresh' );
}

// Generated ChatGPT product feed files (and the retired ACP export files).
require_once ABSPATH . 'wp-admin/includes/file.php';
if ( WP_Filesystem() ) {
	global $wp_filesystem;
	$clustova_uploads = wp_upload_dir( null, false );
	$clustova_dir     = $clustova_uploads['basedir'] . '/clustova-commerce';
	if ( $wp_filesystem->is_dir( $clustova_dir . '/chatgpt-feed' ) ) {
		$wp_filesystem->rmdir( $clustova_dir . '/chatgpt-feed', true );
	}
	foreach ( array( 'acp-feed.jsonl', 'acp-feed.jsonl.gz' ) as $clustova_file ) {
		if ( $wp_filesystem->exists( $clustova_dir . '/' . $clustova_file ) ) {
			$wp_filesystem->delete( $clustova_dir . '/' . $clustova_file );
		}
	}
}

// One-time teardown of the plugin's transients and product meta. Direct,
// prepared queries are appropriate during uninstall — object caching does not
// apply to a one-shot deletion that runs as the plugin is removed.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
		'\_transient\_clustova\_%'
	)
);

$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
		'\_transient\_timeout\_clustova\_%'
	)
);

$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
		'\_clustova\_%'
	)
);
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

wp_cache_flush();
