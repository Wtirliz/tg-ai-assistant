<?php
/**
 * Conversation history per Telegram user, so the model remembers the last few messages.
 *
 * @package TgAi
 */

namespace TgAi;

defined( 'ABSPATH' ) || exit;

class Conversation {

	private string $table;

	public function __construct() {
		$this->table = Installer::tables()['messages'];
	}

	public function add( int $user_id, string $role, string $content, int $tokens_in = 0, int $tokens_out = 0 ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->table,
			array(
				'user_id'    => $user_id,
				'role'       => $role,
				'content'    => $content,
				'tokens_in'  => $tokens_in,
				'tokens_out' => $tokens_out,
				'created_at' => current_time( 'mysql', true ),
			)
		);
	}

	/**
	 * Last N messages, oldest first. Only the last 24 hours count as one conversation.
	 *
	 * @return array<int,array{role:string,content:string}>
	 */
	public function recent( int $user_id, int $limit ): array {
		global $wpdb;
		if ( $limit <= 0 ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT role, content FROM {$this->table}
				WHERE user_id = %d AND created_at > %s
				ORDER BY id DESC LIMIT %d",
				$user_id,
				gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
				$limit
			),
			ARRAY_A
		);

		return array_reverse( (array) $rows );
	}

	public function clear( int $user_id ): void {
		global $wpdb;
		$wpdb->delete( $this->table, array( 'user_id' => $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * AI usage for the admin dashboard.
	 *
	 * @return array{answers:int,tokens_in:int,tokens_out:int}
	 */
	public function stats( int $days = 30 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS answers, COALESCE(SUM(tokens_in),0) AS tokens_in, COALESCE(SUM(tokens_out),0) AS tokens_out
				FROM {$this->table} WHERE role = 'assistant' AND created_at > %s",
				gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS )
			),
			ARRAY_A
		);

		return array(
			'answers'    => (int) ( $row['answers'] ?? 0 ),
			'tokens_in'  => (int) ( $row['tokens_in'] ?? 0 ),
			'tokens_out' => (int) ( $row['tokens_out'] ?? 0 ),
		);
	}
}
