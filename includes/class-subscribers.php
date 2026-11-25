<?php
/**
 * Subscribers repository (custom table).
 *
 * @package TgAi
 */

namespace TgAi;

defined( 'ABSPATH' ) || exit;

class Subscribers {

	private string $table;

	public function __construct() {
		$this->table = Installer::tables()['subscribers'];
	}

	/**
	 * Creates or updates a subscriber from a Telegram "from" object.
	 *
	 * @param array<string,mixed> $from
	 */
	public function touch( array $from, int $chat_id, ?string $status = null ): void {
		global $wpdb;

		$user_id = (int) ( $from['id'] ?? 0 );
		if ( $user_id <= 0 ) {
			return;
		}

		$now  = current_time( 'mysql', true );
		$data = array(
			'chat_id'        => $chat_id,
			'first_name'     => mb_substr( trim( (string) ( $from['first_name'] ?? '' ) . ' ' . (string) ( $from['last_name'] ?? '' ) ), 0, 255 ),
			'username'       => mb_substr( (string) ( $from['username'] ?? '' ), 0, 255 ),
			'language_code'  => mb_substr( (string) ( $from['language_code'] ?? '' ), 0, 16 ),
			'last_active_at' => $now,
		);
		if ( null !== $status ) {
			$data['status'] = $status;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$this->table} WHERE user_id = %d", $user_id ) );

		if ( $exists ) {
			$wpdb->update( $this->table, $data, array( 'id' => $exists ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return;
		}

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->table,
			$data + array(
				'user_id'    => $user_id,
				'status'     => $status ?? 'subscribed',
				'created_at' => $now,
			)
		);
	}

	public function set_status( int $user_id, string $status ): void {
		global $wpdb;
		$wpdb->update( $this->table, array( 'status' => $status ), array( 'user_id' => $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function unsubscribe_chat( int $chat_id ): void {
		global $wpdb;
		$wpdb->update( $this->table, array( 'status' => 'unsubscribed' ), array( 'chat_id' => $chat_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * @return int[]
	 */
	public function active_chat_ids(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ids = $wpdb->get_col( "SELECT chat_id FROM {$this->table} WHERE status = 'subscribed'" );
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * @return array<string,int>
	 */
	public function counts(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows   = $wpdb->get_results( "SELECT status, COUNT(*) AS total FROM {$this->table} GROUP BY status", ARRAY_A );
		$counts = array(
			'subscribed'   => 0,
			'unsubscribed' => 0,
		);
		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row['status'] ] = (int) $row['total'];
		}
		return $counts;
	}

	/**
	 * Page of subscribers for the admin list.
	 *
	 * @param array{search?:string,status?:string,per_page?:int,page?:int} $args
	 * @return array{rows:array<int,array<string,mixed>>,total:int}
	 */
	public function query( array $args = array() ): array {
		global $wpdb;

		$where  = array( '1=1' );
		$params = array();

		$status = (string) ( $args['status'] ?? '' );
		if ( in_array( $status, array( 'subscribed', 'unsubscribed' ), true ) ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		}

		$search = trim( (string) ( $args['search'] ?? '' ) );
		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( ltrim( $search, '@' ) ) . '%';
			$where[]  = '(first_name LIKE %s OR username LIKE %s OR CAST(user_id AS CHAR) LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$sql_where = implode( ' AND ', $where );
		$per_page  = max( 0, (int) ( $args['per_page'] ?? 20 ) );
		$page      = max( 1, (int) ( $args['page'] ?? 1 ) );

		$count_sql = "SELECT COUNT(*) FROM {$this->table} WHERE {$sql_where}";
		$list_sql  = "SELECT user_id, chat_id, first_name, username, language_code, status, created_at, last_active_at FROM {$this->table} WHERE {$sql_where} ORDER BY last_active_at DESC";
		if ( $per_page > 0 ) {
			$list_sql .= ' LIMIT ' . $per_page . ' OFFSET ' . ( ( $page - 1 ) * $per_page );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) $wpdb->get_var( $params ? $wpdb->prepare( $count_sql, $params ) : $count_sql );
		$rows  = (array) $wpdb->get_results( $params ? $wpdb->prepare( $list_sql, $params ) : $list_sql, ARRAY_A );
		// phpcs:enable

		return array(
			'rows'  => $rows,
			'total' => $total,
		);
	}
}
