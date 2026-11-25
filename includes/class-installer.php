<?php
/**
 * Database tables, default settings and cron schedule.
 *
 * @package TgAi
 */

namespace TgAi;

defined( 'ABSPATH' ) || exit;

final class Installer {

	public const CRON_HOOK = 'tgai_process_queue';

	/**
	 * Table names with the site prefix.
	 *
	 * @return array{subscribers:string,messages:string,queue:string,tickets:string}
	 */
	public static function tables(): array {
		global $wpdb;
		return array(
			'subscribers' => $wpdb->prefix . 'tgai_subscribers',
			'messages'    => $wpdb->prefix . 'tgai_messages',
			'queue'       => $wpdb->prefix . 'tgai_queue',
			'tickets'     => $wpdb->prefix . 'tgai_tickets',
		);
	}

	public static function activate(): void {
		self::create_tables();
		Settings::ensure_defaults();
		// The cron event itself is scheduled on the next `init` (see ensure_cron): during activation
		// our custom "every minute" schedule is not registered yet.
	}

	/**
	 * Makes sure the queue worker is scheduled. Runs on `init`.
	 */
	public static function ensure_cron(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'tgai_every_minute', self::CRON_HOOK );
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Runs on every load: upgrades the schema when TGAI_DB_VERSION changes.
	 */
	public static function maybe_upgrade(): void {
		if ( get_option( 'tgai_db_version' ) !== TGAI_DB_VERSION ) {
			self::create_tables();
		}
		// E.g. the plugin was copied in as already active and the activation hook never ran.
		if ( '' === Settings::webhook_secret() ) {
			Settings::ensure_defaults();
		}
	}

	private static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$t       = self::tables();
		$charset = $wpdb->get_charset_collate();

		// dbDelta is picky: two spaces before PRIMARY KEY, one field per line.
		dbDelta(
			"CREATE TABLE {$t['subscribers']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				user_id bigint(20) NOT NULL,
				chat_id bigint(20) NOT NULL,
				first_name varchar(255) NOT NULL DEFAULT '',
				username varchar(255) NOT NULL DEFAULT '',
				language_code varchar(16) NOT NULL DEFAULT '',
				status varchar(20) NOT NULL DEFAULT 'subscribed',
				created_at datetime NOT NULL,
				last_active_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY user_id (user_id),
				KEY status (status)
			) $charset;"
		);

		dbDelta(
			"CREATE TABLE {$t['messages']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				user_id bigint(20) NOT NULL,
				role varchar(16) NOT NULL,
				content longtext NOT NULL,
				tokens_in int(11) NOT NULL DEFAULT 0,
				tokens_out int(11) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY user_created (user_id,created_at)
			) $charset;"
		);

		dbDelta(
			"CREATE TABLE {$t['queue']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				broadcast_id varchar(40) NOT NULL,
				post_id bigint(20) unsigned NOT NULL DEFAULT 0,
				chat_id bigint(20) NOT NULL,
				message_id bigint(20) NOT NULL DEFAULT 0,
				payload longtext NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'pending',
				attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
				last_error varchar(255) NOT NULL DEFAULT '',
				available_at datetime NOT NULL,
				created_at datetime NOT NULL,
				sent_at datetime NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY status_available (status,available_at),
				KEY broadcast_id (broadcast_id),
				KEY post_id (post_id)
			) $charset;"
		);

		// Conversations handed over from the AI to a human manager.
		dbDelta(
			"CREATE TABLE {$t['tickets']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				user_id bigint(20) NOT NULL,
				chat_id bigint(20) NOT NULL,
				user_name varchar(255) NOT NULL DEFAULT '',
				status varchar(20) NOT NULL DEFAULT 'waiting',
				manager_id bigint(20) NOT NULL DEFAULT 0,
				manager_name varchar(255) NOT NULL DEFAULT '',
				group_id bigint(20) NOT NULL DEFAULT 0,
				thread_id bigint(20) NOT NULL DEFAULT 0,
				cards longtext NOT NULL,
				question text NOT NULL,
				busy_notified tinyint(1) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				taken_at datetime NULL DEFAULT NULL,
				closed_at datetime NULL DEFAULT NULL,
				last_activity_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY user_status (user_id,status),
				KEY group_thread (group_id,thread_id),
				KEY status (status)
			) $charset;"
		);

		update_option( 'tgai_db_version', TGAI_DB_VERSION, false );
	}
}
