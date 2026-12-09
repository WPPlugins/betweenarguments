<?php
/**
 * Removes everything the plugin stored: settings, connections, cached limits, queue state,
 * results with posts and comments, and personal connections. Plugin tokens are revoked at
 * BetweenArguments on a best-effort basis so they do not linger in the account's connected apps.
 *
 * @package BetweenArguments
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! defined( 'BETWEENARGUMENTS_VERSION' ) ) {
	define( 'BETWEENARGUMENTS_VERSION', '0.1.0' );
}
require_once __DIR__ . '/includes/class-betweenarguments-text.php';
require_once __DIR__ . '/includes/class-betweenarguments-client.php';
require_once __DIR__ . '/includes/class-betweenarguments-credentials.php';

/**
 * Revokes a stored plugin token without waiting long for the answer.
 *
 * @param string $stored Stored (encrypted) token.
 */
function betweenarguments_uninstall_revoke( $stored ) {
	if ( ! is_string( $stored ) || '' === $stored ) {
		return;
	}
	$token = BetweenArguments_Credentials::decrypt( $stored );
	if ( 'plugin' === BetweenArguments_Credentials::kind( $token ) ) {
		$client = new BetweenArguments_Client( $token );
		$client->revoke( false );
	}
}

/**
 * Cleans one site.
 */
function betweenarguments_uninstall_site() {
	global $wpdb;

	betweenarguments_uninstall_revoke( get_option( 'betweenarguments_site_token', '' ) );

	foreach ( array( 'betweenarguments_settings', 'betweenarguments_site_token', 'betweenarguments_site_connection', 'betweenarguments_site_reconnect', 'betweenarguments_queue_lock', 'betweenarguments_queue_pause' ) as $option ) {
		delete_option( $option );
	}

	// Transients (cached limits, waits, connect requests, jobs) and job locks share the prefix.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- One-time cleanup on uninstall; no API deletes by prefix.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_betweenarguments_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_betweenarguments_' ) . '%',
			$wpdb->esc_like( 'betweenarguments_joblock_' ) . '%'
		)
	);
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_betweenarguments_' ) . '%' ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->commentmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_betweenarguments_' ) . '%' ) );
	// phpcs:enable

	wp_clear_scheduled_hook( 'betweenarguments_process_queue' );
	wp_unschedule_hook( 'betweenarguments_run_job' );
	wp_cache_flush();
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $betweenarguments_site_id ) {
		switch_to_blog( $betweenarguments_site_id );
		betweenarguments_uninstall_site();
		restore_current_blog();
	}
} else {
	betweenarguments_uninstall_site();
}

// Personal connections are user meta, shared by every site of a network.
$betweenarguments_users = get_users(
	array(
		'meta_key' => 'betweenarguments_token', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		'fields'   => 'ID',
		'blog_id'  => 0,
	)
);
foreach ( $betweenarguments_users as $betweenarguments_user_id ) {
	betweenarguments_uninstall_revoke( get_user_meta( $betweenarguments_user_id, 'betweenarguments_token', true ) );
}
foreach ( array( 'betweenarguments_token', 'betweenarguments_connection', 'betweenarguments_reconnect' ) as $betweenarguments_key ) {
	delete_metadata( 'user', 0, $betweenarguments_key, '', true );
}
