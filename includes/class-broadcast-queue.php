<?php
/**
 * Broadcast delivery queue.
 *
 * Broadcasts are never sent inside the request that created them: every subscriber gets a row
 * in the queue, and WP-Cron sends them in small batches. This keeps webhook responses fast,
 * respects Telegram rate limits (429 + retry_after) and retries temporary failures.
 *
 * @package TgAi
 */

namespace TgAi;

use WP_Error;

defined( 'ABSPATH' ) || exit;

class Broadcast_Queue {

	public const BATCH_SIZE   = 25;
	public const MAX_ATTEMPTS = 3;

	private string $table;

	public function __construct( private ?Telegram_Client $telegram = null, private ?Subscribers $subscribers = null ) {
		$this->table       = Installer::tables()['queue'];
		$this->telegram    = $telegram ?? new Telegram_Client();
		$this->subscribers = $subscribers ?? new Subscribers();
	}

	/**
	 * Queues a plain text message for every active subscriber.
	 *
	 * @param int $post_id Set when the message announces a post, so it can be replaced later.
	 * @return int Number of queued deliveries.
	 */
	public function enqueue_text( string $text, int $post_id = 0, bool $html = false ): int {
		return $this->enqueue( array( 'type' => 'text', 'text' => $text, 'html' => $html ), $post_id );
	}

	/**
	 * Sends (or re-sends) a post announcement.
	 *
	 * On a repeated send the previous announcement is removed from every chat first:
	 * its pending deliveries are cancelled and its delivered messages are queued for deletion.
	 * Deletions are queued before the new messages, so subscribers never see two copies.
	 *
	 * @param string $image_path Local image file; when set, the post goes out as a photo with a caption.
	 * @return array{queued:int,deleted:int,cancelled:int}
	 */
	public function resend_post( int $post_id, string $text, string $image_path = '' ): array {
		global $wpdb;

		// 1. Not delivered yet: just cancel.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$cancelled = (int) $wpdb->query(
			$wpdb->prepare( "UPDATE {$this->table} SET status = 'cancelled' WHERE post_id = %d AND status = 'pending' AND message_id = 0 AND payload NOT LIKE %s", $post_id, '%"type":"delete"%' )
		);

		// 2. Delivered: delete the old message in every chat.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$sent = $wpdb->get_results(
			$wpdb->prepare( "SELECT id, chat_id, message_id FROM {$this->table} WHERE post_id = %d AND status = 'sent' AND message_id > 0", $post_id ),
			ARRAY_A
		);

		$now = current_time( 'mysql', true );
		foreach ( (array) $sent as $row ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$this->table,
				array(
					'broadcast_id' => 'delete-' . $post_id,
					'post_id'      => $post_id,
					'chat_id'      => (int) $row['chat_id'],
					'payload'      => (string) wp_json_encode( array( 'type' => 'delete', 'message_id' => (int) $row['message_id'] ) ),
					'status'       => 'pending',
					'attempts'     => 0,
					'available_at' => $now,
					'created_at'   => $now,
				)
			);
			// Mark the old delivery as replaced, so the next re-send does not delete it again.
			$this->update_row( (int) $row['id'], array( 'status' => 'replaced' ) );
		}

		if ( $sent ) {
			$this->kick();
		}

		// 3. The new announcement for all current subscribers.
		$queued = '' !== $image_path
			? $this->enqueue( array( 'type' => 'photo', 'path' => $image_path, 'caption' => $text, 'html' => true ), $post_id )
			: $this->enqueue_text( $text, $post_id, true );

		Logger::log( 'post_resent', array( 'post_id' => $post_id, 'queued' => $queued, 'deleted' => count( (array) $sent ), 'cancelled' => $cancelled ) );

		return array(
			'queued'    => $queued,
			'deleted'   => count( (array) $sent ),
			'cancelled' => $cancelled,
		);
	}

	/**
	 * Queues a copy of an existing Telegram message (any type: text, photo, video, document).
	 */
	public function enqueue_copy( int $from_chat_id, int $message_id ): int {
		return $this->enqueue(
			array(
				'type'         => 'copy',
				'from_chat_id' => $from_chat_id,
				'message_id'   => $message_id,
			),
			0,
			self::copy_id( $from_chat_id, $message_id )
		);
	}

	/**
	 * The admin edited a message that was broadcast: update every delivered copy.
	 * Copies still waiting in the queue need nothing: copyMessage takes the current version.
	 *
	 * @param array<string,mixed> $edited The edited Telegram message.
	 * @return int How many chats will be updated (0 = this message was not a broadcast).
	 */
	public function edit_copies( int $from_chat_id, array $edited ): int {
		$message_id = (int) ( $edited['message_id'] ?? 0 );
		$payload    = array(
			'type'              => 'edit',
			'from_chat_id'      => $from_chat_id,
			'source_message_id' => $message_id,
		) + self::edit_content( $edited );

		$count = 0;
		foreach ( $this->delivered_copies( $from_chat_id, $message_id ) as $row ) {
			$this->insert_job(
				'edit-' . $from_chat_id . '-' . $message_id,
				(int) $row['chat_id'],
				$payload + array(
					'message_id' => (int) $row['message_id'],
					'copy_row'   => (int) $row['id'],
				)
			);
			++$count;
		}
		if ( $count ) {
			$this->kick();
		}
		return $count;
	}

	/**
	 * What changed in the admin's message, in the form the edit methods take.
	 *
	 * @param array<string,mixed> $m
	 * @return array<string,mixed>
	 */
	private static function edit_content( array $m ): array {
		if ( isset( $m['text'] ) ) {
			return array(
				'kind'     => 'text',
				'text'     => (string) $m['text'],
				'entities' => (array) ( $m['entities'] ?? array() ),
			);
		}

		$media = null;
		if ( ! empty( $m['photo'] ) ) {
			$largest = end( $m['photo'] );
			$media   = array( 'type' => 'photo', 'media' => (string) ( $largest['file_id'] ?? '' ) );
		} else {
			foreach ( array( 'video', 'animation', 'document', 'audio' ) as $type ) {
				if ( ! empty( $m[ $type ]['file_id'] ) ) {
					$media = array( 'type' => $type, 'media' => (string) $m[ $type ]['file_id'] );
					break;
				}
			}
		}

		if ( ! $media ) {
			// Voice, sticker, poll...: cannot be edited in place, the copy is replaced.
			return array( 'kind' => 'replace' );
		}

		$media['caption'] = (string) ( $m['caption'] ?? '' );
		if ( ! empty( $m['caption_entities'] ) ) {
			$media['caption_entities'] = (array) $m['caption_entities'];
		}
		return array(
			'kind'  => 'media',
			'media' => $media,
		);
	}

	/**
	 * Removes a broadcast message from every chat. Telegram lets bots delete only messages
	 * younger than 48 hours; older ones end up as "failed" with the reason in last_error.
	 *
	 * @return int How many chats lose the message (delivered + still waiting).
	 */
	public function delete_copies( int $from_chat_id, int $message_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$cancelled = (int) $wpdb->query(
			$wpdb->prepare( "UPDATE {$this->table} SET status = 'cancelled' WHERE broadcast_id = %s AND status = 'pending'", self::copy_id( $from_chat_id, $message_id ) )
		);

		$count = 0;
		foreach ( $this->delivered_copies( $from_chat_id, $message_id ) as $row ) {
			$this->insert_job( 'delete-copy-' . $from_chat_id . '-' . $message_id, (int) $row['chat_id'], array( 'type' => 'delete', 'message_id' => (int) $row['message_id'] ) );
			$this->update_row( (int) $row['id'], array( 'status' => 'deleted' ) );
			++$count;
		}
		if ( $count ) {
			$this->kick();
		}
		return $count + $cancelled;
	}

	private static function copy_id( int $from_chat_id, int $message_id ): string {
		return 'copy-' . $from_chat_id . '-' . $message_id;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private function delivered_copies( int $from_chat_id, int $message_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, chat_id, message_id FROM {$this->table} WHERE broadcast_id = %s AND status = 'sent' AND message_id > 0",
				self::copy_id( $from_chat_id, $message_id )
			),
			ARRAY_A
		);
	}

	/**
	 * @param array<string,mixed> $payload
	 */
	private function insert_job( string $broadcast_id, int $chat_id, array $payload ): void {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->table,
			array(
				'broadcast_id' => $broadcast_id,
				'post_id'      => 0,
				'chat_id'      => $chat_id,
				'payload'      => (string) wp_json_encode( $payload, JSON_UNESCAPED_UNICODE ),
				'status'       => 'pending',
				'attempts'     => 0,
				'available_at' => $now,
				'created_at'   => $now,
			)
		);
	}

	/**
	 * @param array<string,mixed> $payload
	 */
	private function enqueue( array $payload, int $post_id = 0, string $broadcast_id = '' ): int {
		global $wpdb;

		$chat_ids     = $this->subscribers->active_chat_ids();
		$broadcast_id = '' !== $broadcast_id ? $broadcast_id : wp_generate_uuid4();
		$now          = current_time( 'mysql', true );
		$json         = (string) wp_json_encode( $payload, JSON_UNESCAPED_UNICODE );

		foreach ( $chat_ids as $chat_id ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$this->table,
				array(
					'broadcast_id' => $broadcast_id,
					'post_id'      => $post_id,
					'chat_id'      => $chat_id,
					'payload'      => $json,
					'status'       => 'pending',
					'attempts'     => 0,
					'available_at' => $now,
					'created_at'   => $now,
				)
			);
		}

		Logger::log( 'broadcast_queued', array( 'broadcast_id' => $broadcast_id, 'type' => $payload['type'], 'count' => count( $chat_ids ) ) );

		if ( $chat_ids ) {
			$this->kick();
		}

		return count( $chat_ids );
	}

	/**
	 * Asks WP-Cron to start right away instead of waiting for the next minute.
	 */
	private function kick(): void {
		if ( ! wp_next_scheduled( 'tgai_process_queue_now' ) ) {
			wp_schedule_single_event( time(), 'tgai_process_queue_now' );
		}
	}

	/**
	 * Sends one batch. Called by WP-Cron every minute and by `wp tgai queue run`.
	 *
	 * @return array{sent:int,failed:int,retry:int}
	 */
	public function process( int $batch_size = self::BATCH_SIZE ): array {
		global $wpdb;

		$stats = array(
			'sent'   => 0,
			'failed' => 0,
			'retry'  => 0,
		);

		// A lock prevents two cron runs from sending the same rows twice.
		if ( get_transient( 'tgai_queue_lock' ) ) {
			return $stats;
		}
		set_transient( 'tgai_queue_lock', 1, 2 * MINUTE_IN_SECONDS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$this->table} WHERE status = 'pending' AND available_at <= %s ORDER BY id ASC LIMIT %d",
				current_time( 'mysql', true ),
				$batch_size
			),
			ARRAY_A
		);

		foreach ( (array) $rows as $row ) {
			$result = $this->deliver( (int) $row['chat_id'], (array) json_decode( (string) $row['payload'], true ) );

			if ( ! is_wp_error( $result ) ) {
				// Remember the Telegram message_id: it is needed to delete the message later.
				$this->update_row(
					(int) $row['id'],
					array(
						'status'     => 'sent',
						'sent_at'    => current_time( 'mysql', true ),
						'message_id' => is_array( $result ) ? (int) ( $result['message_id'] ?? 0 ) : 0,
					)
				);
				++$stats['sent'];
				usleep( 40000 ); // ~25 messages per second, below the Telegram limit of 30.
				continue;
			}

			$data        = (array) $result->get_error_data();
			$error_code  = (int) ( $data['error_code'] ?? 0 );
			$retry_after = (int) ( $data['retry_after'] ?? 0 );
			$attempts    = (int) $row['attempts'] + 1;

			// 403: the user blocked the bot. No point retrying, unsubscribe them.
			if ( 403 === $error_code ) {
				$this->subscribers->unsubscribe_chat( (int) $row['chat_id'] );
				$this->fail( (int) $row['id'], $attempts, $result->get_error_message() );
				++$stats['failed'];
				continue;
			}

			// 400: the request itself is wrong (e.g. a message older than 48 hours cannot be deleted).
			// Retrying will not help.
			if ( 400 === $error_code ) {
				$this->fail( (int) $row['id'], $attempts, $result->get_error_message() );
				++$stats['failed'];
				continue;
			}

			// 429: Telegram asks us to slow down. Postpone this row and stop the batch.
			if ( 429 === $error_code ) {
				$this->postpone( (int) $row['id'], $attempts - 1, max( $retry_after, 5 ), $result->get_error_message() );
				++$stats['retry'];
				break;
			}

			if ( $attempts >= self::MAX_ATTEMPTS ) {
				$this->fail( (int) $row['id'], $attempts, $result->get_error_message() );
				++$stats['failed'];
			} else {
				// Exponential backoff: 1, 2, 4 minutes.
				$this->postpone( (int) $row['id'], $attempts, 60 * ( 2 ** ( $attempts - 1 ) ), $result->get_error_message() );
				++$stats['retry'];
			}
		}

		delete_transient( 'tgai_queue_lock' );

		if ( array_sum( $stats ) > 0 ) {
			Logger::log( 'queue_processed', $stats );
		}

		return $stats;
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return mixed|WP_Error
	 */
	private function deliver( int $chat_id, array $payload ) {
		switch ( $payload['type'] ?? '' ) {
			case 'text':
				return $this->deliver_text( $chat_id, (string) ( $payload['text'] ?? '' ), ! empty( $payload['html'] ) );
			case 'copy':
				return $this->telegram->copy_message( $chat_id, (int) $payload['from_chat_id'], (int) $payload['message_id'] );
			case 'delete':
				return $this->telegram->delete_message( $chat_id, (int) $payload['message_id'] );
			case 'edit':
				return $this->deliver_edit( $chat_id, $payload );
			case 'photo':
				return $this->deliver_photo( $chat_id, (string) ( $payload['path'] ?? '' ), (string) ( $payload['caption'] ?? '' ), ! empty( $payload['html'] ) );
			default:
				return new WP_Error( 'tgai_bad_payload', 'Unknown payload type' );
		}
	}

	/**
	 * New text or caption for a delivered copy. The admin's formatting comes as Telegram entities.
	 *
	 * @param array<string,mixed> $payload
	 * @return mixed|WP_Error
	 */
	private function deliver_edit( int $chat_id, array $payload ) {
		$params = array(
			'chat_id'    => $chat_id,
			'message_id' => (int) $payload['message_id'],
		);

		$result = null;
		if ( 'text' === ( $payload['kind'] ?? '' ) ) {
			$params['text'] = (string) $payload['text'];
			if ( ! empty( $payload['entities'] ) ) {
				$params['entities'] = (array) $payload['entities'];
			}
			$result = $this->telegram->request( 'editMessageText', $params );
		} elseif ( 'media' === ( $payload['kind'] ?? '' ) ) {
			// Replaces the photo/file and its caption at once.
			$params['media'] = (array) $payload['media'];
			$result          = $this->telegram->request( 'editMessageMedia', $params );
		}

		if ( is_wp_error( $result ) && str_contains( $result->get_error_message(), 'message is not modified' ) ) {
			return true;
		}

		// Telegram cannot turn a text message into a photo (or edit a voice message):
		// delete the old copy and send the new version in its place.
		if ( null === $result || self::is_bad_request( $result ) ) {
			return $this->replace_copy( $chat_id, $payload );
		}

		return $result;
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return mixed|WP_Error
	 */
	private function replace_copy( int $chat_id, array $payload ) {
		$deleted = $this->telegram->delete_message( $chat_id, (int) $payload['message_id'] );
		if ( is_wp_error( $deleted ) ) {
			return $deleted; // Older than 48 hours: leave the old copy rather than send a duplicate.
		}

		$copy = $this->telegram->copy_message( $chat_id, (int) $payload['from_chat_id'], (int) $payload['source_message_id'] );
		if ( ! is_wp_error( $copy ) && is_array( $copy ) && ! empty( $payload['copy_row'] ) ) {
			// Later edits and /delete must target the new message.
			$this->update_row( (int) $payload['copy_row'], array( 'message_id' => (int) ( $copy['message_id'] ?? 0 ) ) );
		}
		return $copy;
	}

	/**
	 * Formatted text; if Telegram rejects the markup ("can't parse entities"), send it as plain text.
	 *
	 * @return mixed|WP_Error
	 */
	private function deliver_text( int $chat_id, string $text, bool $html ) {
		if ( ! $html ) {
			return $this->telegram->send_message( $chat_id, $text );
		}

		$result = $this->telegram->send_message( $chat_id, $text, array( 'parse_mode' => 'HTML' ) );
		if ( self::is_bad_request( $result ) ) {
			Logger::log( 'html_fallback_to_plain', array( 'error' => $result->get_error_message() ) );
			return $this->telegram->send_message( $chat_id, Telegram_Html::to_text( $text ) );
		}
		return $result;
	}

	/**
	 * The file is uploaded to Telegram only once. Telegram returns a file_id, and every next
	 * subscriber gets the photo by that id: fast, and no repeated uploads of the same file.
	 * If the photo is rejected, the subscriber still gets the post as text.
	 *
	 * @return mixed|WP_Error
	 */
	private function deliver_photo( int $chat_id, string $path, string $caption, bool $html = false ) {
		$cache_key = 'tgai_fid_' . md5( $path . '|' . ( is_readable( $path ) ? (string) filesize( $path ) : '' ) );
		$file_id   = (string) get_transient( $cache_key );
		$photo     = '' !== $file_id ? $file_id : $path;

		$result = $this->telegram->send_photo( $chat_id, $photo, $caption, $html ? 'HTML' : '' );

		// The markup may be the problem: try the same photo with a plain caption.
		if ( $html && self::is_bad_request( $result ) ) {
			$result = $this->telegram->send_photo( $chat_id, $photo, Telegram_Html::to_text( $caption ) );
		}

		// The image itself is the problem: send the post as text.
		if ( self::is_bad_request( $result ) ) {
			Logger::log( 'photo_fallback_to_text', array( 'path' => basename( $path ), 'error' => $result->get_error_message() ) );
			return $this->deliver_text( $chat_id, $caption, $html );
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( '' === $file_id && is_array( $result ) && ! empty( $result['photo'] ) ) {
			$largest = end( $result['photo'] );
			set_transient( $cache_key, (string) ( $largest['file_id'] ?? '' ), WEEK_IN_SECONDS );
		}

		return $result;
	}

	/**
	 * @param mixed $result
	 */
	private static function is_bad_request( $result ): bool {
		return is_wp_error( $result ) && 400 === (int) ( ( (array) $result->get_error_data() )['error_code'] ?? 0 );
	}

	/**
	 * @param array<string,mixed> $data
	 */
	private function update_row( int $id, array $data ): void {
		global $wpdb;
		$wpdb->update( $this->table, $data, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function fail( int $id, int $attempts, string $error ): void {
		$this->update_row(
			$id,
			array(
				'status'     => 'failed',
				'attempts'   => $attempts,
				'last_error' => mb_substr( $error, 0, 255 ),
			)
		);
	}

	private function postpone( int $id, int $attempts, int $seconds, string $error ): void {
		$this->update_row(
			$id,
			array(
				'attempts'     => $attempts,
				'available_at' => gmdate( 'Y-m-d H:i:s', time() + $seconds ),
				'last_error'   => mb_substr( $error, 0, 255 ),
			)
		);
	}

	/**
	 * @return array<string,int>
	 */
	public function counts(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows   = $wpdb->get_results( "SELECT status, COUNT(*) AS total FROM {$this->table} GROUP BY status", ARRAY_A );
		$counts = array(
			'pending' => 0,
			'sent'    => 0,
			'failed'  => 0,
		);
		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row['status'] ] = (int) $row['total'];
		}
		return $counts;
	}
}
