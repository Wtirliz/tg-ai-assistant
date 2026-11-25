<?php
/**
 * Hands a conversation over from the AI to a human manager.
 *
 * Two modes:
 * - Managers group (recommended): a Telegram supergroup with topics. Every client gets its own
 *   topic; whatever managers write there goes to the client, and the client's replies land in
 *   the topic. Several managers see the whole history and can work with many clients at once.
 * - Private chats (fallback when no group is set): each manager gets a card with a "Take" button
 *   in the chat with the bot. The manager who took the ticket talks to the client right there.
 *
 * While a ticket is open the AI does not answer this user.
 *
 * @package TgAi
 */

namespace TgAi;

use WP_Error;

defined( 'ABSPATH' ) || exit;

class Handoff {

	/** Ticket a manager is talking to in private-chat mode. */
	private const FOCUS = 'tgai_focus_';

	private const CAPTION_TYPES = array( 'photo', 'video', 'document', 'audio', 'voice', 'animation' );
	private const CONTENT_TYPES = array( 'text', 'photo', 'video', 'document', 'audio', 'voice', 'video_note', 'sticker', 'animation', 'location', 'contact', 'venue' );

	public function __construct(
		private ?Telegram_Client $telegram = null,
		private ?Tickets $tickets = null,
		private ?Conversation $conversation = null
	) {
		$this->telegram     = $telegram ?? new Telegram_Client();
		$this->tickets      = $tickets ?? new Tickets();
		$this->conversation = $conversation ?? new Conversation();
	}

	/**
	 * Inline button shown under an AI answer.
	 *
	 * @return array<string,mixed>
	 */
	public static function button(): array {
		return Telegram_Client::inline_keyboard( array( array( Settings::text( 'handoff_button' ) => 'tgai:handoff' ) ) );
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function open_for_user( int $user_id ): ?array {
		return $this->tickets->open_for_user( $user_id );
	}

	// ------------------------------------------------------------------ client side

	/**
	 * The client asked for a manager.
	 *
	 * @param array<string,mixed> $from Telegram user.
	 */
	public function open( array $from, int $chat_id ): void {
		$user_id = (int) ( $from['id'] ?? 0 );

		if ( ! Settings::handoff_ready() ) {
			$this->telegram->send_message( $chat_id, Settings::text( 'error_message' ) );
			return;
		}

		if ( $this->tickets->open_for_user( $user_id ) ) {
			$this->telegram->send_message( $chat_id, Settings::text( 'handoff_waiting' ) );
			return;
		}

		$group = Settings::manager_group_id();
		$id    = $this->tickets->create(
			array(
				'user_id'   => $user_id,
				'chat_id'   => $chat_id,
				'user_name' => self::user_name( $from ),
				'question'  => $this->context_for_card( $user_id ),
				'group_id'  => $group,
			)
		);
		$ticket = (array) $this->tickets->find( $id );
		$cards  = array();

		if ( 0 !== $group ) {
			$thread = $this->telegram->create_forum_topic( $group, '💬 ' . $ticket['user_name'] . ' · #' . $id );

			if ( ! is_wp_error( $thread ) && $thread > 0 ) {
				$this->tickets->update( $id, array( 'thread_id' => $thread ) );
				$ticket['thread_id'] = $thread;

				$card = $this->telegram->send_message(
					$group,
					$this->card_text( $ticket, $group ),
					array(
						'parse_mode'        => 'HTML',
						'message_thread_id' => $thread,
						'reply_markup'      => $this->card_keyboard( $ticket ),
					)
				);
				if ( ! is_wp_error( $card ) ) {
					$cards[] = array( $group, (int) ( $card['message_id'] ?? 0 ) );
				}
			} else {
				// No topics, no admin rights, wrong ID... Fall back to private chats.
				Logger::log( 'handoff_group_failed', array( 'error' => is_wp_error( $thread ) ? $thread->get_error_message() : 'no thread id' ) );
				$this->tickets->update( $id, array( 'group_id' => 0 ) );
				$ticket['group_id'] = 0;
			}
		}

		if ( ! $cards ) {
			foreach ( Settings::manager_ids() as $manager_id ) {
				$card = $this->telegram->send_message(
					$manager_id,
					$this->card_text( $ticket, $manager_id ),
					array(
						'parse_mode'   => 'HTML',
						'reply_markup' => $this->card_keyboard( $ticket ),
					)
				);
				if ( ! is_wp_error( $card ) ) {
					$cards[] = array( $manager_id, (int) ( $card['message_id'] ?? 0 ) );
				}
			}
		}

		if ( ! $cards ) {
			$this->tickets->update(
				$id,
				array(
					'status'    => 'closed',
					'closed_at' => current_time( 'mysql', true ),
				)
			);
			$this->telegram->send_message( $chat_id, Settings::text( 'error_message' ) );
			return;
		}

		$this->tickets->update( $id, array( 'cards' => $cards ) );
		$this->telegram->send_message( $chat_id, Settings::text( 'handoff_waiting' ) );
	}

	/**
	 * A message from the client while a ticket is open: deliver it to the manager(s).
	 *
	 * @param array<string,mixed> $ticket
	 * @param array<string,mixed> $message
	 */
	public function relay_from_user( array $ticket, array $message ): void {
		$this->tickets->touch( (int) $ticket['id'] );

		if ( $ticket['group_id'] && $ticket['thread_id'] ) {
			// The topic belongs to this client, so no header is needed.
			$this->telegram->copy(
				(int) $ticket['group_id'],
				(int) $message['chat']['id'],
				(int) $message['message_id'],
				array( 'message_thread_id' => (int) $ticket['thread_id'] )
			);
			return;
		}

		$targets = 'active' === $ticket['status'] ? array( (int) $ticket['manager_id'] ) : Settings::manager_ids();
		foreach ( $targets as $target ) {
			$this->deliver( $target, $message, '💬 ' . $ticket['user_name'] . ' · #' . $ticket['id'] );
		}
	}

	// ------------------------------------------------------------------ manager side

	/**
	 * A message in the managers group.
	 *
	 * @param array<string,mixed> $message
	 */
	public function handle_group_message( array $message ): void {
		$group  = (int) ( $message['chat']['id'] ?? 0 );
		$thread = (int) ( $message['message_thread_id'] ?? 0 );
		$from   = (array) ( $message['from'] ?? array() );

		// Messages in "General" or from other bots are not client conversations.
		if ( 0 === $thread || empty( $message['is_topic_message'] ) || ! empty( $from['is_bot'] ) ) {
			return;
		}

		$ticket = $this->tickets->by_thread( $group, $thread );
		if ( ! $ticket ) {
			return;
		}

		$command = Update_Handler::command( trim( (string) ( $message['text'] ?? '' ) ) );
		if ( '/end' === $command ) {
			if ( 'closed' !== $ticket['status'] ) {
				$this->close( $ticket );
			}
			return;
		}

		if ( '' !== $command || ! self::has_content( $message ) ) {
			return;
		}

		if ( 'closed' === $ticket['status'] ) {
			$this->telegram->send_message(
				$group,
				__( 'This conversation is closed. The client can call a manager again from the bot.', 'tg-ai-assistant' ),
				array( 'message_thread_id' => $thread )
			);
			return;
		}

		// Writing in a waiting topic means taking it.
		if ( 'waiting' === $ticket['status'] ) {
			$ticket = $this->take( $ticket, $from );
		}

		$this->relay_to_user( $ticket, $message, $from );
	}

	/**
	 * A manager writes to the bot privately. Returns true when the message was consumed.
	 *
	 * @param array<string,mixed> $message
	 */
	public function handle_private_manager_message( array $message ): bool {
		$from    = (array) ( $message['from'] ?? array() );
		$user_id = (int) ( $from['id'] ?? 0 );
		$command = Update_Handler::command( trim( (string) ( $message['text'] ?? '' ) ) );
		$ticket  = $this->focus( $user_id );

		if ( '/end' === $command ) {
			if ( $ticket ) {
				$this->close( $ticket );
			} else {
				$this->telegram->send_message( $user_id, __( 'You have no active conversation with a client.', 'tg-ai-assistant' ) );
			}
			return true;
		}

		if ( '' !== $command || ! $ticket || ! self::has_content( $message ) ) {
			return false;
		}

		$this->relay_to_user( $ticket, $message, $from );
		return true;
	}

	/**
	 * Inline buttons: "Talk to a manager" (client), "Take" and "Close" (managers).
	 *
	 * @param array<string,mixed> $callback
	 */
	public function handle_callback( array $callback ): void {
		$callback_id = (string) ( $callback['id'] ?? '' );
		$data        = (string) ( $callback['data'] ?? '' );
		$from        = (array) ( $callback['from'] ?? array() );
		$chat_id     = (int) ( $callback['message']['chat']['id'] ?? 0 );

		if ( 'tgai:handoff' === $data ) {
			$this->telegram->answer_callback( $callback_id );
			$this->open( $from, $chat_id );
			return;
		}

		if ( ! preg_match( '/^tgai:(take|end):(\d+)$/', $data, $m ) ) {
			$this->telegram->answer_callback( $callback_id );
			return;
		}

		$ticket = $this->tickets->find( (int) $m[2] );
		if ( ! $ticket ) {
			$this->telegram->answer_callback( $callback_id, __( 'Conversation not found.', 'tg-ai-assistant' ) );
			return;
		}

		// Anyone in the managers group is a manager; in private chats only listed managers are.
		$allowed = ( $ticket['group_id'] && $chat_id === $ticket['group_id'] ) || Settings::is_manager( (int) ( $from['id'] ?? 0 ) );
		if ( ! $allowed ) {
			$this->telegram->answer_callback( $callback_id, __( 'Only managers can do this.', 'tg-ai-assistant' ), true );
			return;
		}

		if ( 'closed' === $ticket['status'] ) {
			$this->telegram->answer_callback( $callback_id, __( 'This conversation is already closed.', 'tg-ai-assistant' ) );
			$this->refresh_cards( $ticket );
			return;
		}

		if ( 'end' === $m[1] ) {
			$this->close( $ticket );
			$this->telegram->answer_callback( $callback_id, __( 'Conversation closed.', 'tg-ai-assistant' ) );
			return;
		}

		if ( 'active' === $ticket['status'] ) {
			/* translators: %s: manager name */
			$this->telegram->answer_callback( $callback_id, sprintf( __( '%s is already talking to this client.', 'tg-ai-assistant' ), $ticket['manager_name'] ), true );
			return;
		}

		$this->take( $ticket, $from );
		$this->telegram->answer_callback( $callback_id, __( 'The client is yours. Write your reply.', 'tg-ai-assistant' ) );
	}

	/**
	 * @param array<string,mixed> $ticket
	 * @param array<string,mixed> $manager Telegram user.
	 * @return array<string,mixed> Updated ticket.
	 */
	public function take( array $ticket, array $manager ): array {
		$manager_id = (int) ( $manager['id'] ?? 0 );
		$name       = self::first_name( $manager );
		$now        = current_time( 'mysql', true );

		$this->tickets->update(
			(int) $ticket['id'],
			array(
				'status'           => 'active',
				'manager_id'       => $manager_id,
				'manager_name'     => $name,
				'taken_at'         => $now,
				'last_activity_at' => $now,
			)
		);
		$ticket = (array) $this->tickets->find( (int) $ticket['id'] );

		if ( ! $ticket['thread_id'] ) {
			// Private mode: what this manager writes to the bot now goes to this client.
			set_transient( self::FOCUS . $manager_id, (int) $ticket['id'], DAY_IN_SECONDS );
		}

		$this->telegram->send_message( (int) $ticket['chat_id'], str_replace( '{name}', $name, Settings::text( 'handoff_joined' ) ) );
		$this->refresh_cards( $ticket );

		return $ticket;
	}

	/**
	 * @param array<string,mixed> $ticket
	 */
	public function close( array $ticket, bool $auto = false ): void {
		$this->tickets->update(
			(int) $ticket['id'],
			array(
				'status'    => 'closed',
				'closed_at' => current_time( 'mysql', true ),
			)
		);
		$ticket = (array) $this->tickets->find( (int) $ticket['id'] );

		$this->telegram->send_message(
			(int) $ticket['chat_id'],
			Settings::text( 'handoff_closed' ),
			array( 'reply_markup' => Update_Handler::menu_keyboard( (int) $ticket['user_id'] ) )
		);
		$this->refresh_cards( $ticket );

		if ( $ticket['group_id'] && $ticket['thread_id'] ) {
			$this->telegram->send_message(
				(int) $ticket['group_id'],
				$auto ? __( 'Closed automatically: no messages for a long time.', 'tg-ai-assistant' ) : __( 'Conversation closed. The AI answers the client again.', 'tg-ai-assistant' ),
				array( 'message_thread_id' => (int) $ticket['thread_id'] )
			);
			$this->telegram->close_forum_topic( (int) $ticket['group_id'], (int) $ticket['thread_id'], '✅ ' . $ticket['user_name'] . ' · #' . $ticket['id'] );
		}

		foreach ( $ticket['cards'] as $card ) {
			if ( (int) get_transient( self::FOCUS . (int) $card[0] ) === (int) $ticket['id'] ) {
				delete_transient( self::FOCUS . (int) $card[0] );
			}
		}
	}

	/**
	 * Cron / poll loop: tell clients when nobody answers, close forgotten conversations.
	 */
	public function maintenance(): void {
		if ( get_transient( 'tgai_handoff_maintenance' ) ) {
			return;
		}
		set_transient( 'tgai_handoff_maintenance', 1, MINUTE_IN_SECONDS );

		$wait = (int) Settings::get( 'handoff_wait_minutes' );
		if ( $wait > 0 ) {
			foreach ( $this->tickets->unanswered( $wait ) as $ticket ) {
				$this->tickets->update( (int) $ticket['id'], array( 'busy_notified' => 1 ) );
				$this->telegram->send_message( (int) $ticket['chat_id'], Settings::text( 'handoff_busy' ) );
			}
		}

		$idle = (int) Settings::get( 'handoff_idle_hours' );
		if ( $idle > 0 ) {
			foreach ( $this->tickets->idle( $idle ) as $ticket ) {
				$this->close( $ticket, true );
			}
		}
	}

	/**
	 * "/bindgroup" sent by a bot admin inside a group makes it the managers group.
	 *
	 * @param array<string,mixed> $message
	 */
	public function bind_group( array $message ): void {
		$chat     = (array) ( $message['chat'] ?? array() );
		$group_id = (int) ( $chat['id'] ?? 0 );

		$settings                     = (array) get_option( Settings::OPTION, array() );
		$settings['manager_group_id'] = (string) $group_id;
		update_option( Settings::OPTION, $settings );

		$text = empty( $chat['is_forum'] )
			? __( 'Group saved, but Topics are off. Turn on Topics in the group settings and make the bot an admin with the "Manage topics" right.', 'tg-ai-assistant' )
			: __( 'Done! This group now receives client conversations: each client gets a topic. Make sure the bot is an admin with the "Manage topics" right.', 'tg-ai-assistant' );

		$extra = array();
		if ( ! empty( $message['message_thread_id'] ) ) {
			$extra['message_thread_id'] = (int) $message['message_thread_id'];
		}
		$this->telegram->send_message( $group_id, $text, $extra );
	}

	// ------------------------------------------------------------------ helpers

	/**
	 * @param array<string,mixed> $ticket
	 * @param array<string,mixed> $message
	 * @param array<string,mixed> $manager
	 */
	private function relay_to_user( array $ticket, array $message, array $manager ): void {
		$this->tickets->touch( (int) $ticket['id'] );
		$result = $this->deliver( (int) $ticket['chat_id'], $message, '👤 ' . self::first_name( $manager ) );

		if ( is_wp_error( $result ) && 403 === (int) ( $result->get_error_data()['error_code'] ?? 0 ) ) {
			// The client blocked the bot.
			$this->close( $ticket );
		}
	}

	/**
	 * Copies a message to $chat_id with a "who wrote it" header.
	 *
	 * @param array<string,mixed> $message
	 * @return mixed|WP_Error
	 */
	private function deliver( int $chat_id, array $message, string $header ) {
		$text = (string) ( $message['text'] ?? '' );
		if ( '' !== $text ) {
			return $this->telegram->send_message( $chat_id, $header . ":\n" . $text );
		}

		$from_chat  = (int) ( $message['chat']['id'] ?? 0 );
		$message_id = (int) ( $message['message_id'] ?? 0 );

		foreach ( self::CAPTION_TYPES as $type ) {
			if ( isset( $message[ $type ] ) ) {
				$caption = trim( $header . "\n" . (string) ( $message['caption'] ?? '' ) );
				return $this->telegram->copy( $chat_id, $from_chat, $message_id, array( 'caption' => mb_substr( $caption, 0, Telegram_Client::MAX_CAPTION_LENGTH ) ) );
			}
		}

		// Stickers, locations, contacts cannot have a caption: send the header separately.
		$this->telegram->send_message( $chat_id, $header . ':' );
		return $this->telegram->copy( $chat_id, $from_chat, $message_id );
	}

	/**
	 * @param array<string,mixed> $ticket
	 */
	private function refresh_cards( array $ticket ): void {
		foreach ( $ticket['cards'] as $card ) {
			$this->telegram->edit_message_text( (int) $card[0], (int) $card[1], $this->card_text( $ticket, (int) $card[0] ), $this->card_keyboard( $ticket ) );
		}
	}

	/**
	 * @param array<string,mixed> $ticket
	 */
	private function card_text( array $ticket, int $viewer ): string {
		$lines = array(
			'🆘 <b>' . esc_html( sprintf( __( 'Client request #%d', 'tg-ai-assistant' ), $ticket['id'] ) ) . '</b>',
			'👤 ' . esc_html( (string) $ticket['user_name'] ) . ' · ID <code>' . (int) $ticket['user_id'] . '</code>',
		);

		if ( '' !== trim( (string) $ticket['question'] ) ) {
			$lines[] = '';
			$lines[] = esc_html( (string) $ticket['question'] );
		}

		$lines[] = '';
		if ( 'waiting' === $ticket['status'] ) {
			$lines[] = '⏳ ' . esc_html__( 'Waiting for a manager. Press "Take" or just write a reply.', 'tg-ai-assistant' );
		} elseif ( 'active' === $ticket['status'] ) {
			/* translators: %s: manager name */
			$lines[] = '✅ ' . esc_html( sprintf( __( 'Taken by %s', 'tg-ai-assistant' ), $ticket['manager_name'] ) );
			if ( ! $ticket['thread_id'] && $viewer === $ticket['manager_id'] ) {
				$lines[] = esc_html__( 'Everything you write in this chat goes to the client. /end — finish.', 'tg-ai-assistant' );
			}
		} else {
			$by      = '' !== (string) $ticket['manager_name'] ? ' · ' . $ticket['manager_name'] : '';
			$lines[] = '☑️ ' . esc_html( __( 'Closed', 'tg-ai-assistant' ) . $by );
		}

		return implode( "\n", $lines );
	}

	/**
	 * @param array<string,mixed> $ticket
	 * @return array<string,mixed>|null
	 */
	private function card_keyboard( array $ticket ): ?array {
		$id    = (int) $ticket['id'];
		$take  = __( '🙋 Take', 'tg-ai-assistant' );
		$close = __( '✖ Close', 'tg-ai-assistant' );

		return match ( $ticket['status'] ) {
			'waiting' => Telegram_Client::inline_keyboard( array( array( $take => "tgai:take:$id", $close => "tgai:end:$id" ) ) ),
			'active'  => Telegram_Client::inline_keyboard( array( array( $close => "tgai:end:$id" ) ) ),
			default   => null,
		};
	}

	/**
	 * Last question and AI answer, so the manager sees what the client asked about.
	 */
	private function context_for_card( int $user_id ): string {
		$question = '';
		$answer   = '';
		foreach ( array_reverse( $this->conversation->recent( $user_id, 6 ) ) as $row ) {
			if ( '' === $answer && 'assistant' === $row['role'] && '' === $question ) {
				$answer = (string) $row['content'];
			} elseif ( '' === $question && 'user' === $row['role'] ) {
				$question = (string) $row['content'];
			}
		}

		$parts = array();
		if ( '' !== $question ) {
			$parts[] = '❓ ' . mb_substr( $question, 0, 600 );
		}
		if ( '' !== $answer ) {
			$parts[] = '🤖 ' . mb_substr( $answer, 0, 900 ) . ( mb_strlen( $answer ) > 900 ? '…' : '' );
		}
		return implode( "\n\n", $parts );
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private function focus( int $manager_id ): ?array {
		$id = (int) get_transient( self::FOCUS . $manager_id );
		if ( ! $id ) {
			return null;
		}
		$ticket = $this->tickets->find( $id );
		if ( ! $ticket || 'active' !== $ticket['status'] || $manager_id !== $ticket['manager_id'] ) {
			delete_transient( self::FOCUS . $manager_id );
			return null;
		}
		return $ticket;
	}

	/**
	 * @param array<string,mixed> $message
	 */
	public static function has_content( array $message ): bool {
		foreach ( self::CONTENT_TYPES as $type ) {
			if ( ! empty( $message[ $type ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<string,mixed> $user
	 */
	public static function user_name( array $user ): string {
		$name = trim( (string) ( $user['first_name'] ?? '' ) . ' ' . (string) ( $user['last_name'] ?? '' ) );
		if ( ! empty( $user['username'] ) ) {
			$name .= ( '' !== $name ? ' ' : '' ) . '@' . $user['username'];
		}
		return '' !== $name ? $name : 'ID ' . (int) ( $user['id'] ?? 0 );
	}

	/**
	 * @param array<string,mixed> $user
	 */
	private static function first_name( array $user ): string {
		$name = trim( (string) ( $user['first_name'] ?? '' ) );
		return '' !== $name ? $name : __( 'Manager', 'tg-ai-assistant' );
	}
}
