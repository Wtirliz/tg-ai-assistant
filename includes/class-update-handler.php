<?php
/**
 * Routes a Telegram update: subscriptions, commands, menu buttons, admin broadcasts, AI answers
 * and conversations with managers.
 * The same handler serves both the webhook (production) and long polling (`wp tgai poll`, local dev).
 *
 * @package TgAi
 */

namespace TgAi;

defined( 'ABSPATH' ) || exit;

class Update_Handler {

	private const AWAIT_BROADCAST = 'tgai_await_broadcast_';

	public function __construct(
		private ?Telegram_Client $telegram = null,
		private ?Subscribers $subscribers = null,
		private ?Conversation $conversation = null,
		private ?Broadcast_Queue $queue = null,
		private ?Assistant $assistant = null,
		private ?Handoff $handoff = null,
		private ?Menu $menu = null
	) {
		$this->telegram     = $telegram ?? new Telegram_Client();
		$this->subscribers  = $subscribers ?? new Subscribers();
		$this->conversation = $conversation ?? new Conversation();
		$this->queue        = $queue ?? new Broadcast_Queue( $this->telegram, $this->subscribers );
		$this->assistant    = $assistant ?? new Assistant( null, null, $this->conversation );
		$this->handoff      = $handoff ?? new Handoff( $this->telegram, null, $this->conversation );
		$this->menu         = $menu ?? new Menu( $this->telegram );
	}

	/**
	 * @param array<string,mixed> $update
	 */
	public function handle( array $update ): void {
		// Telegram re-sends an update if it did not get 200 in time: process each one only once.
		$update_id = (int) ( $update['update_id'] ?? 0 );
		if ( $update_id > 0 ) {
			if ( get_transient( 'tgai_upd_' . $update_id ) ) {
				return;
			}
			set_transient( 'tgai_upd_' . $update_id, 1, DAY_IN_SECONDS );
		}

		if ( ! empty( $update['my_chat_member'] ) ) {
			$this->handle_member_status( (array) $update['my_chat_member'] );
			return;
		}

		if ( ! empty( $update['edited_message'] ) ) {
			$this->handle_edit( (array) $update['edited_message'] );
			return;
		}

		if ( ! empty( $update['callback_query'] ) ) {
			$this->handoff->handle_callback( (array) $update['callback_query'] );
			return;
		}

		if ( ! empty( $update['message'] ) ) {
			$message = (array) $update['message'];
			if ( 'private' === ( $message['chat']['type'] ?? '' ) ) {
				$this->handle_message( $message );
			} else {
				$this->handle_group_message( $message );
			}
		}
	}

	/**
	 * The user blocked or unblocked the bot.
	 *
	 * @param array<string,mixed> $member
	 */
	private function handle_member_status( array $member ): void {
		if ( 'private' !== ( $member['chat']['type'] ?? '' ) ) {
			return;
		}

		$status = (string) ( $member['new_chat_member']['status'] ?? '' );
		$from   = (array) ( $member['from'] ?? array() );
		$chat   = (int) ( $member['chat']['id'] ?? 0 );

		if ( 'kicked' === $status ) {
			$this->subscribers->set_status( (int) ( $from['id'] ?? 0 ), 'unsubscribed' );
		} elseif ( 'member' === $status ) {
			$this->subscribers->touch( $from, $chat, 'subscribed' );
		}
	}

	/**
	 * An admin edited a message they had broadcast: update it for every subscriber.
	 *
	 * @param array<string,mixed> $message
	 */
	private function handle_edit( array $message ): void {
		$chat_id = (int) ( $message['chat']['id'] ?? 0 );
		if ( 'private' !== ( $message['chat']['type'] ?? '' ) || ! Settings::is_admin( (int) ( $message['from']['id'] ?? 0 ) ) ) {
			return;
		}

		$count = $this->queue->edit_copies( $chat_id, $message );
		if ( $count ) {
			$this->telegram->send_message(
				$chat_id,
				/* translators: %d: number of chats */
				sprintf( __( '✏️ The broadcast will be updated for %d subscribers.', 'tg-ai-assistant' ), $count ),
				array( 'reply_parameters' => array( 'message_id' => (int) $message['message_id'], 'allow_sending_without_reply' => true ) )
			);
		}
	}

	/**
	 * Groups: only the managers group (client topics) and the /bindgroup command.
	 *
	 * @param array<string,mixed> $message
	 */
	private function handle_group_message( array $message ): void {
		$from = (int) ( $message['from']['id'] ?? 0 );
		$text = trim( (string) ( $message['text'] ?? '' ) );

		if ( '/bindgroup' === self::command( $text ) ) {
			if ( Settings::is_admin( $from ) ) {
				$this->handoff->bind_group( $message );
			}
			return;
		}

		$group = Settings::manager_group_id();
		if ( 0 !== $group && (int) ( $message['chat']['id'] ?? 0 ) === $group ) {
			$this->handoff->handle_group_message( $message );
		}
	}

	/**
	 * @param array<string,mixed> $message
	 */
	private function handle_message( array $message ): void {
		$chat_id = (int) ( $message['chat']['id'] ?? 0 );
		$from    = (array) ( $message['from'] ?? array() );
		$user_id = (int) ( $from['id'] ?? 0 );
		$text    = trim( (string) ( $message['text'] ?? '' ) );
		$command = self::command( $text );

		if ( $chat_id <= 0 || $user_id <= 0 ) {
			return;
		}

		// A menu button pressed (resolved before anything else, so "Broadcast" works like /broadcast).
		$pressed = '' === $command ? Menu::resolve( $user_id, $text ) : null;
		if ( $pressed && 'broadcast' === $pressed['action'] ) {
			$command = '/broadcast';
			$pressed = null;
		}

		$this->subscribers->touch( $from, $chat_id );

		// Admin is composing a broadcast: the next message (any type) goes to all subscribers.
		if ( Settings::is_admin( $user_id ) && get_transient( self::AWAIT_BROADCAST . $user_id ) ) {
			delete_transient( self::AWAIT_BROADCAST . $user_id );

			if ( '/cancel' === $command ) {
				$this->reply( $chat_id, __( 'Broadcast cancelled.', 'tg-ai-assistant' ) );
				return;
			}

			$count = $this->queue->enqueue_copy( $chat_id, (int) $message['message_id'] );
			/* translators: %d: number of subscribers */
			$this->reply( $chat_id, sprintf( __( 'Broadcast queued for %d subscribers. It will be delivered within a minute or two.', 'tg-ai-assistant' ), $count ) . "\n\n" . __( 'To change it for everyone, just edit your message. To remove it, reply to it with /delete (within 48 hours).', 'tg-ai-assistant' ) );
			return;
		}

		// A manager who took a client in private-chat mode: their messages go to that client.
		if ( Settings::is_manager( $user_id ) && $this->handoff->handle_private_manager_message( $message ) ) {
			return;
		}

		if ( '/manager' === $command || ( '' !== $text && Settings::handoff_ready() && Settings::text( 'handoff_button' ) === $text ) ) {
			$this->handoff->open( $from, $chat_id );
			return;
		}

		// The client is talking to a manager: the AI stays silent and messages go to the manager.
		$ticket = Settings::handoff_ready() ? $this->handoff->open_for_user( $user_id ) : null;
		if ( $ticket ) {
			if ( '/end' === $command ) {
				$this->handoff->close( $ticket );
				return;
			}
			if ( '' === $command && ! $pressed && Handoff::has_content( $message ) ) {
				$this->handoff->relay_from_user( $ticket, $message );
				return;
			}
		}

		switch ( $command ) {
			case '/start':
				$this->subscribers->touch( $from, $chat_id, 'subscribed' );
				Menu::set_current( $user_id, '' );
				$this->reply( $chat_id, (string) Settings::get( 'welcome_message' ) );
				return;

			case '/help':
				$this->reply( $chat_id, $this->help_text( $user_id ) );
				return;

			case '/reset':
				$this->conversation->clear( $user_id );
				$this->reply( $chat_id, __( 'Done, I forgot our previous conversation. Ask a new question.', 'tg-ai-assistant' ) );
				return;

			case '/stop':
				$this->subscribers->set_status( $user_id, 'unsubscribed' );
				$this->telegram->send_message(
					$chat_id,
					__( 'You have unsubscribed from news. Send /start to subscribe again.', 'tg-ai-assistant' ),
					array( 'reply_markup' => array( 'remove_keyboard' => true ) )
				);
				return;

			case '/broadcast':
				if ( Settings::is_admin( $user_id ) ) {
					set_transient( self::AWAIT_BROADCAST . $user_id, 1, 15 * MINUTE_IN_SECONDS );
					$this->reply( $chat_id, __( 'Send the post for the broadcast: text, photo, video or document. /cancel to cancel.', 'tg-ai-assistant' ) );
					return;
				}
				break;

			case '/delete':
				if ( Settings::is_admin( $user_id ) ) {
					$target = (int) ( $message['reply_to_message']['message_id'] ?? 0 );
					if ( ! $target ) {
						$this->reply( $chat_id, __( 'Reply with /delete to the message you broadcast.', 'tg-ai-assistant' ) );
						return;
					}
					$count = $this->queue->delete_copies( $chat_id, $target );
					$this->reply(
						$chat_id,
						$count
							/* translators: %d: number of chats */
							? sprintf( __( '🗑 The broadcast will be deleted for %d subscribers. Messages older than 48 hours cannot be deleted by a bot.', 'tg-ai-assistant' ), $count )
							: __( 'This message was not broadcast, nothing to delete.', 'tg-ai-assistant' )
					);
					return;
				}
				break;

			case '/stats':
				if ( Settings::is_admin( $user_id ) ) {
					$this->reply( $chat_id, $this->stats_text() );
					return;
				}
				break;
		}

		if ( '' === $text ) {
			$this->reply( $chat_id, __( 'I understand text messages only. Please type your question.', 'tg-ai-assistant' ) );
			return;
		}

		if ( $pressed ) {
			if ( 'back' === $pressed['action'] ) {
				$this->menu->back( $chat_id, $user_id );
			} else {
				$this->menu->open( $chat_id, $user_id, $pressed['item'] );
			}
			return;
		}

		// A command attached to a menu item, e.g. /catalogs.
		$item = '' !== $command ? Menu::by_command( $command ) : null;
		if ( $item ) {
			$this->menu->open( $chat_id, $user_id, $item );
			return;
		}

		// Unknown command: show help instead of sending it to the model.
		if ( '' !== $command ) {
			$this->reply( $chat_id, $this->help_text( $user_id ) );
			return;
		}

		if ( ! Settings::ai_ready() ) {
			$this->reply( $chat_id, (string) Settings::get( 'welcome_message' ) );
			return;
		}

		$this->telegram->typing( $chat_id );
		$answer = $this->assistant->answer( $user_id, $text );
		$markup = $this->assistant->needs_manager && Settings::handoff_ready() ? Handoff::button() : self::menu_keyboard( $user_id );
		$this->send_formatted( $chat_id, $answer, $markup );
	}

	/**
	 * AI answers may contain **bold** and [links](url): send them as Telegram HTML,
	 * or as clean plain text if Telegram rejects the markup.
	 *
	 * @param array<string,mixed>|null $markup
	 */
	private function send_formatted( int $chat_id, string $text, ?array $markup ): void {
		$extra = $markup ? array( 'reply_markup' => $markup ) : array();
		$html  = Assistant::to_html( $text );

		if ( mb_strlen( $html ) <= Telegram_Client::MAX_MESSAGE_LENGTH ) {
			$sent = $this->telegram->send_message( $chat_id, $html, $extra + array( 'parse_mode' => 'HTML' ) );
			if ( ! is_wp_error( $sent ) ) {
				return;
			}
		}

		$this->telegram->send_message( $chat_id, Assistant::strip_markdown( $text ), $extra );
	}

	/**
	 * Every reply carries the menu keyboard so it never disappears.
	 */
	private function reply( int $chat_id, string $text ): void {
		$markup = self::menu_keyboard( $chat_id ); // In a private chat the chat ID is the user ID.
		$this->telegram->send_message( $chat_id, $text, $markup ? array( 'reply_markup' => $markup ) : array() );
	}

	/**
	 * Keyboard of the menu level the user is on (main menu: items, manager, admin Broadcast).
	 *
	 * @return array<string,mixed>|null
	 */
	public static function menu_keyboard( int $user_id = 0 ): ?array {
		return Menu::keyboard( $user_id );
	}

	/**
	 * "/start@MyBot payload" → "/start". Returns '' for regular text.
	 */
	public static function command( string $text ): string {
		if ( '' === $text || '/' !== $text[0] ) {
			return '';
		}
		$first = strtok( $text, " \n" );
		return strtolower( (string) strtok( (string) $first, '@' ) );
	}

	private function help_text( int $user_id ): string {
		$lines = array(
			__( 'Ask me any question about our website and services, or use the menu buttons.', 'tg-ai-assistant' ),
			'',
			'/reset — ' . __( 'start a new conversation', 'tg-ai-assistant' ),
			'/stop — ' . __( 'unsubscribe from news', 'tg-ai-assistant' ),
		);

		if ( Settings::handoff_ready() ) {
			$lines[] = '/manager — ' . __( 'talk to a manager', 'tg-ai-assistant' );
		}

		if ( Settings::is_manager( $user_id ) ) {
			$lines[] = '';
			$lines[] = __( 'Manager:', 'tg-ai-assistant' );
			$lines[] = '/end — ' . __( 'finish the conversation with a client', 'tg-ai-assistant' );
		}

		if ( Settings::is_admin( $user_id ) ) {
			$lines[] = '';
			$lines[] = __( 'Admin:', 'tg-ai-assistant' );
			$lines[] = '/broadcast — ' . __( 'send a post to all subscribers', 'tg-ai-assistant' );
			$lines[] = '/delete — ' . __( 'reply to your broadcast to delete it for everyone', 'tg-ai-assistant' );
			$lines[] = '/stats — ' . __( 'bot statistics', 'tg-ai-assistant' );
			$lines[] = '/bindgroup — ' . __( 'send inside a group to make it the managers group', 'tg-ai-assistant' );
		}

		return implode( "\n", $lines );
	}

	private function stats_text(): string {
		$subs  = $this->subscribers->counts();
		$queue = $this->queue->counts();
		$ai    = $this->conversation->stats( 30 );

		return sprintf(
			"Subscribers: %d (unsubscribed: %d)\nQueue: %d pending, %d sent, %d failed\nAI answers in 30 days: %d (tokens in/out: %d / %d)",
			$subs['subscribed'],
			$subs['unsubscribed'],
			$queue['pending'],
			$queue['sent'],
			$queue['failed'],
			$ai['answers'],
			$ai['tokens_in'],
			$ai['tokens_out']
		);
	}
}
