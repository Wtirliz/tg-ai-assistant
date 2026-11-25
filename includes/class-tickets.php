<?php
/**
 * Storage for conversations handed over to a manager ("tickets").
 *
 * Statuses: waiting (no manager yet) → active (a manager took it) → closed.
 *
 * @package TgAi
 */

namespace TgAi;

defined( 'ABSPATH' ) || exit;

class Tickets {

	/**
	 * Resolved on use: the update handler builds this object on every update, even when live chat is off.
	 */
	private function table(): string {
		return Installer::tables()['tickets'];
	}

	/**
	 * @param array<string,mixed> $data user_id, chat_id, user_name, question, group_id
	 */
	public function create( array $data ): int {
		global $wpdb;
		$now = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			$this->table(),
			array(
				'user_id'          => (int) $data['user_id'],
				'chat_id'          => (int) $data['chat_id'],
				'user_name'        => mb_substr( (string) ( $data['user_name'] ?? '' ), 0, 255 ),
				'status'           => 'waiting',
				'group_id'         => (int) ( $data['group_id'] ?? 0 ),
				'cards'            => '[]',
				'question'         => mb_substr( (string) ( $data['question'] ?? '' ), 0, 2000 ),
				'created_at'       => $now,
				'last_activity_at' => $now,
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE id = %d", $id ), ARRAY_A );
		return $row ? self::cast( $row ) : null;
	}

	/**
	 * The user's ticket that is still waiting or active.
	 *
	 * @return array<string,mixed>|null
	 */
	public function open_for_user( int $user_id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$this->table()} WHERE user_id = %d AND status IN ('waiting','active') ORDER BY id DESC LIMIT 1", $user_id ),
			ARRAY_A
		);
		return $row ? self::cast( $row ) : null;
	}

	/**
	 * Ticket bound to a forum topic of the managers group.
	 *
	 * @return array<string,mixed>|null
	 */
	public function by_thread( int $group_id, int $thread_id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$this->table()} WHERE group_id = %d AND thread_id = %d ORDER BY id DESC LIMIT 1", $group_id, $thread_id ),
			ARRAY_A
		);
		return $row ? self::cast( $row ) : null;
	}

	/**
	 * @param array<string,mixed> $data
	 */
	public function update( int $id, array $data ): void {
		global $wpdb;
		if ( isset( $data['cards'] ) && is_array( $data['cards'] ) ) {
			$data['cards'] = (string) wp_json_encode( array_values( $data['cards'] ) );
		}
		$wpdb->update( $this->table(), $data, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function touch( int $id ): void {
		$this->update( $id, array( 'last_activity_at' => current_time( 'mysql', true ) ) );
	}

	/**
	 * Waiting tickets nobody took for $minutes, whose user was not told yet that managers are busy.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function unanswered( int $minutes ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$this->table()} WHERE status = 'waiting' AND busy_notified = 0 AND created_at < %s",
				gmdate( 'Y-m-d H:i:s', time() - $minutes * MINUTE_IN_SECONDS )
			),
			ARRAY_A
		);
		return array_map( array( self::class, 'cast' ), (array) $rows );
	}

	/**
	 * Open tickets without any message for $hours (a manager forgot to close it).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function idle( int $hours ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$this->table()} WHERE status IN ('waiting','active') AND last_activity_at < %s",
				gmdate( 'Y-m-d H:i:s', time() - $hours * HOUR_IN_SECONDS )
			),
			ARRAY_A
		);
		return array_map( array( self::class, 'cast' ), (array) $rows );
	}

	/**
	 * @return array{rows:array<int,array<string,mixed>>,total:int}
	 */
	public function query( string $status = '', int $per_page = 20, int $page = 1 ): array {
		global $wpdb;
		$where = in_array( $status, array( 'waiting', 'active', 'closed' ), true ) ? $wpdb->prepare( 'WHERE status = %s', $status ) : '';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table()} {$where}" );
		$rows  = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$this->table()} {$where} ORDER BY id DESC LIMIT %d OFFSET %d", $per_page, ( max( 1, $page ) - 1 ) * $per_page ),
			ARRAY_A
		);
		// phpcs:enable
		return array(
			'rows'  => array_map( array( self::class, 'cast' ), $rows ),
			'total' => $total,
		);
	}

	/**
	 * @return array<string,int>
	 */
	public function counts(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows   = (array) $wpdb->get_results( "SELECT status, COUNT(*) AS total FROM {$this->table()} GROUP BY status", ARRAY_A );
		$counts = array(
			'waiting' => 0,
			'active'  => 0,
			'closed'  => 0,
		);
		foreach ( $rows as $row ) {
			$counts[ (string) $row['status'] ] = (int) $row['total'];
		}
		return $counts;
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	public static function cast( array $row ): array {
		foreach ( array( 'id', 'user_id', 'chat_id', 'manager_id', 'group_id', 'thread_id', 'busy_notified' ) as $key ) {
			$row[ $key ] = (int) ( $row[ $key ] ?? 0 );
		}
		$cards        = json_decode( (string) ( $row['cards'] ?? '[]' ), true );
		$row['cards'] = is_array( $cards ) ? $cards : array();
		return $row;
	}
}
