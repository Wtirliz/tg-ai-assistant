<?php
/**
 * Removes plugin data when the plugin is deleted from wp-admin.
 *
 * @package TgAi
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

foreach ( array( 'tgai_subscribers', 'tgai_messages', 'tgai_queue', 'tgai_tickets' ) as $table ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

delete_option( 'tgai_settings' );
delete_option( 'tgai_db_version' );
delete_option( 'tgai_menu' );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%tgai\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
delete_post_meta_by_key( '_tgai_sent_at' );
delete_post_meta_by_key( '_tgai_sent_count' );
wp_clear_scheduled_hook( 'tgai_process_queue' );
