<?php
/**
 * Thin wrapper around the Telegram Bot API built on the WordPress HTTP API.
 *
 * @package TgAi
 */

namespace TgAi;

use WP_Error;

defined( 'ABSPATH' ) || exit;

class Telegram_Client {

	/** Telegram rejects messages longer than 4096 characters. */
	public const MAX_MESSAGE_LENGTH = 4096;

	/** Photo captions are limited to 1024 characters. */
	public const MAX_CAPTION_LENGTH = 1024;

	private string $token;

	public function __construct( ?string $token = null ) {
		$this->token = $token ?? Settings::bot_token();
	}

	public function has_token(): bool {
		return '' !== $this->token;
	}

	/**
	 * Calls a Bot API method.
	 *
	 * Returns the decoded `result` on success. On failure returns WP_Error with
	 * data: http_code, error_code and retry_after (for 429 Too Many Requests).
	 *
	 * @param array<string,mixed> $params
	 * @return mixed|WP_Error
	 */
	public function request( string $method, array $params = array(), int $timeout = 15 ) {
		return $this->call( $method, array( 'Content-Type' => 'application/json' ), (string) wp_json_encode( $params ), $timeout );
	}

	/**
	 * Same as request(), but uploads a local file as multipart/form-data.
	 * Needed when Telegram cannot download the file by URL (e.g. a local dev site).
	 *
	 * @param array<string,scalar> $fields
	 * @return mixed|WP_Error
	 */
	public function upload( string $method, array $fields, string $file_field, string $path, int $timeout = 60, string $filename = '' ) {
		if ( ! is_readable( $path ) ) {
			return new WP_Error( 'tgai_no_file', 'File not found: ' . basename( $path ), array( 'error_code' => 400 ) );
		}

		$boundary = 'tgai' . md5( $path . microtime() );
		// By default a neutral ASCII name (photos: nobody sees it). Documents keep their real name,
		// minus the characters that would break the multipart header; Telegram reads UTF-8 names.
		$name     = '' !== $filename
			? (string) preg_replace( '/["\\\\\r\n]+/', '_', $filename )
			: 'file.' . strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
		$body     = self::multipart_body( $boundary, $fields, $file_field, $name, (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		return $this->call( $method, array( 'Content-Type' => 'multipart/form-data; boundary=' . $boundary ), $body, $timeout );
	}

	/**
	 * @param array<string,scalar> $fields
	 */
	public static function multipart_body( string $boundary, array $fields, string $file_field, string $filename, string $contents ): string {
		$eol  = "\r\n";
		$body = '';
		foreach ( $fields as $name => $value ) {
			$body .= "--{$boundary}{$eol}Content-Disposition: form-data; name=\"{$name}\"{$eol}{$eol}{$value}{$eol}";
		}
		$body .= "--{$boundary}{$eol}Content-Disposition: form-data; name=\"{$file_field}\"; filename=\"{$filename}\"{$eol}";
		$body .= "Content-Type: application/octet-stream{$eol}{$eol}{$contents}{$eol}";
		$body .= "--{$boundary}--{$eol}";

		return $body;
	}

	/**
	 * @param array<string,string> $headers
	 * @return mixed|WP_Error
	 */
	private function call( string $method, array $headers, string $body, int $timeout ) {
		if ( ! $this->has_token() ) {
			return new WP_Error( 'tgai_no_token', __( 'Telegram bot token is not set.', 'tg-ai-assistant' ) );
		}

		$response = wp_remote_post(
			"https://api.telegram.org/bot{$this->token}/{$method}",
			array(
				'timeout' => $timeout,
				'headers' => $headers,
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			Logger::log( 'telegram_http_error', array( 'method' => $method, 'error' => $response->get_error_message() ) );
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $body ) ) {
			return new WP_Error( 'tgai_bad_response', 'Invalid Telegram response', array( 'http_code' => $code ) );
		}

		if ( true !== ( $body['ok'] ?? false ) ) {
			$error = new WP_Error(
				'tgai_api_error',
				(string) ( $body['description'] ?? 'Telegram API error' ),
				array(
					'http_code'   => $code,
					'error_code'  => (int) ( $body['error_code'] ?? $code ),
					'retry_after' => (int) ( $body['parameters']['retry_after'] ?? 0 ),
				)
			);
			Logger::log( 'telegram_api_error', array( 'method' => $method, 'error' => $error->get_error_message(), 'code' => $code ) );
			return $error;
		}

		return $body['result'] ?? true;
	}

	/**
	 * Sends a text message, splitting it into several messages when it is too long.
	 *
	 * @param array<string,mixed> $extra Extra params (reply_markup etc.) for the last part.
	 * @return mixed|WP_Error Result of the last request.
	 */
	public function send_message( int $chat_id, string $text, array $extra = array() ) {
		// Formatted text must not be split: a cut could land inside a tag.
		$parts  = isset( $extra['parse_mode'] ) ? array( $text ) : self::split_text( $text );
		$result = null;

		foreach ( $parts as $i => $part ) {
			$params = array(
				'chat_id'              => $chat_id,
				'text'                 => $part,
				'link_preview_options' => array( 'is_disabled' => true ),
			);
			if ( count( $parts ) - 1 === $i ) {
				$params = array_merge( $params, $extra );
			}
			$result = $this->request( 'sendMessage', $params );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		return $result;
	}

	/**
	 * Copies any message (text, photo, video, document...) to another chat.
	 * Used for broadcasts: the admin sends a post to the bot and it is copied to every subscriber.
	 *
	 * @return mixed|WP_Error
	 */
	public function copy_message( int $chat_id, int $from_chat_id, int $message_id ) {
		return $this->request(
			'copyMessage',
			array(
				'chat_id'      => $chat_id,
				'from_chat_id' => $from_chat_id,
				'message_id'   => $message_id,
			)
		);
	}

	/**
	 * Sends a photo with a caption. $photo is either a Telegram file_id (fast, no upload)
	 * or a local file path (uploaded once; the caller caches the returned file_id).
	 *
	 * @return mixed|WP_Error The sent message; its `photo` array holds the file_id.
	 */
	public function send_photo( int $chat_id, string $photo, string $caption, string $parse_mode = '' ) {
		// Formatted captions are sized by the caller; cutting HTML here could break a tag.
		$fields = array(
			'chat_id' => $chat_id,
			'caption' => '' === $parse_mode ? mb_substr( $caption, 0, self::MAX_CAPTION_LENGTH ) : $caption,
		);
		if ( '' !== $parse_mode ) {
			$fields['parse_mode'] = $parse_mode;
		}

		if ( is_readable( $photo ) ) {
			return $this->upload( 'sendPhoto', $fields, 'photo', $photo );
		}

		return $this->request( 'sendPhoto', $fields + array( 'photo' => $photo ) );
	}

	/**
	 * Bots can delete their own messages in private chats only within 48 hours after sending.
	 *
	 * @return mixed|WP_Error
	 */
	public function delete_message( int $chat_id, int $message_id ) {
		return $this->request(
			'deleteMessage',
			array(
				'chat_id'    => $chat_id,
				'message_id' => $message_id,
			)
		);
	}

	/**
	 * Sends a file: uploads a local path, or re-uses a Telegram file_id.
	 *
	 * @param array<string,mixed> $extra reply_markup...
	 * @return mixed|WP_Error
	 */
	public function send_document( int $chat_id, string $document, string $caption = '', array $extra = array() ) {
		$fields = array(
			'chat_id' => $chat_id,
			'caption' => mb_substr( $caption, 0, self::MAX_CAPTION_LENGTH ),
		);

		if ( is_readable( $document ) ) {
			if ( isset( $extra['reply_markup'] ) ) {
				$fields['reply_markup'] = (string) wp_json_encode( $extra['reply_markup'] );
			}
			return $this->upload( 'sendDocument', $fields, 'document', $document, 120, wp_basename( $document ) );
		}

		return $this->request( 'sendDocument', $fields + array( 'document' => $document ) + $extra );
	}

	/**
	 * Commands shown under the "Menu" button next to the message field.
	 *
	 * @param array<string,string> $commands command => description
	 * @return mixed|WP_Error
	 */
	public function set_my_commands( array $commands ) {
		$list = array();
		foreach ( $commands as $command => $description ) {
			$list[] = array(
				'command'     => (string) $command,
				'description' => mb_substr( (string) $description, 0, 256 ),
			);
		}
		return $this->request( 'setMyCommands', array( 'commands' => $list ) );
	}

	/**
	 * Copies any message (text, photo, voice, file...) without the "Forwarded from" header.
	 *
	 * @param array<string,mixed> $extra message_thread_id, caption, reply_markup...
	 * @return mixed|WP_Error
	 */
	public function copy( int $chat_id, int $from_chat_id, int $message_id, array $extra = array() ) {
		return $this->request(
			'copyMessage',
			array(
				'chat_id'      => $chat_id,
				'from_chat_id' => $from_chat_id,
				'message_id'   => $message_id,
			) + $extra
		);
	}

	/**
	 * @param array<string,mixed>|null $reply_markup
	 * @return mixed|WP_Error
	 */
	public function edit_message_text( int $chat_id, int $message_id, string $text, ?array $reply_markup = null, string $parse_mode = 'HTML' ) {
		$params = array(
			'chat_id'              => $chat_id,
			'message_id'           => $message_id,
			'text'                 => $text,
			'link_preview_options' => array( 'is_disabled' => true ),
		);
		if ( '' !== $parse_mode ) {
			$params['parse_mode'] = $parse_mode;
		}
		// An empty inline keyboard removes the buttons.
		$params['reply_markup'] = $reply_markup ?? array( 'inline_keyboard' => array() );
		return $this->request( 'editMessageText', $params );
	}

	public function answer_callback( string $callback_id, string $text = '', bool $alert = false ): void {
		$params = array( 'callback_query_id' => $callback_id );
		if ( '' !== $text ) {
			$params['text']       = $text;
			$params['show_alert'] = $alert;
		}
		$this->request( 'answerCallbackQuery', $params, 5 );
	}

	/**
	 * Creates a topic in a forum supergroup. Returns the message_thread_id or WP_Error.
	 *
	 * @return int|WP_Error
	 */
	public function create_forum_topic( int $chat_id, string $name ) {
		$result = $this->request(
			'createForumTopic',
			array(
				'chat_id' => $chat_id,
				'name'    => mb_substr( $name, 0, 128 ),
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return (int) ( $result['message_thread_id'] ?? 0 );
	}

	public function close_forum_topic( int $chat_id, int $thread_id, string $new_name = '' ): void {
		if ( '' !== $new_name ) {
			$this->request(
				'editForumTopic',
				array(
					'chat_id'           => $chat_id,
					'message_thread_id' => $thread_id,
					'name'              => mb_substr( $new_name, 0, 128 ),
				)
			);
		}
		$this->request(
			'closeForumTopic',
			array(
				'chat_id'           => $chat_id,
				'message_thread_id' => $thread_id,
			)
		);
	}

	public function reopen_forum_topic( int $chat_id, int $thread_id ): void {
		$this->request(
			'reopenForumTopic',
			array(
				'chat_id'           => $chat_id,
				'message_thread_id' => $thread_id,
			)
		);
	}

	/**
	 * Inline keyboard from rows of [label => callback_data].
	 *
	 * @param array<int,array<string,string>> $rows
	 * @return array<string,mixed>
	 */
	public static function inline_keyboard( array $rows ): array {
		$keyboard = array();
		foreach ( $rows as $row ) {
			$buttons = array();
			foreach ( $row as $label => $data ) {
				$buttons[] = array(
					'text'          => (string) $label,
					'callback_data' => (string) $data,
				);
			}
			$keyboard[] = $buttons;
		}
		return array( 'inline_keyboard' => $keyboard );
	}

	public function typing( int $chat_id ): void {
		$this->request( 'sendChatAction', array( 'chat_id' => $chat_id, 'action' => 'typing' ), 5 );
	}

	/**
	 * @return mixed|WP_Error
	 */
	public function set_webhook( string $url, string $secret ) {
		return $this->request(
			'setWebhook',
			array(
				'url'                  => $url,
				'secret_token'         => $secret,
				'allowed_updates'      => array( 'message', 'edited_message', 'callback_query', 'my_chat_member' ),
				'drop_pending_updates' => true,
			)
		);
	}

	/**
	 * @return mixed|WP_Error
	 */
	public function delete_webhook() {
		return $this->request( 'deleteWebhook', array( 'drop_pending_updates' => false ) );
	}

	/**
	 * @return mixed|WP_Error
	 */
	public function webhook_info() {
		return $this->request( 'getWebhookInfo' );
	}

	/**
	 * @return mixed|WP_Error
	 */
	public function get_me() {
		return $this->request( 'getMe' );
	}

	/**
	 * Long polling, used by `wp tgai poll` for local development (no public URL needed).
	 *
	 * @return mixed|WP_Error
	 */
	public function get_updates( int $offset, int $timeout = 25 ) {
		return $this->request(
			'getUpdates',
			array(
				'offset'          => $offset,
				'timeout'         => $timeout,
				'allowed_updates' => array( 'message', 'edited_message', 'callback_query', 'my_chat_member' ),
			),
			$timeout + 10
		);
	}

	/**
	 * Reply keyboard built from the menu buttons in settings.
	 *
	 * @param string[] $labels
	 * @return array<string,mixed>
	 */
	public static function keyboard( array $labels ): array {
		$rows = array_chunk(
			array_map(
				static fn( string $label ): array => array( 'text' => $label ),
				$labels
			),
			2
		);

		return array(
			'keyboard'        => $rows,
			'resize_keyboard' => true,
			'is_persistent'   => true,
		);
	}

	/**
	 * Splits text into chunks below the Telegram limit, preferring paragraph and line breaks.
	 *
	 * @return string[]
	 */
	public static function split_text( string $text, int $limit = self::MAX_MESSAGE_LENGTH ): array {
		$text = trim( $text );
		if ( '' === $text ) {
			return array( '…' );
		}

		$parts = array();
		while ( mb_strlen( $text ) > $limit ) {
			$chunk = mb_substr( $text, 0, $limit );
			$cut   = max( (int) mb_strrpos( $chunk, "\n\n" ), (int) mb_strrpos( $chunk, "\n" ) );
			if ( $cut < $limit / 2 ) {
				$cut = (int) mb_strrpos( $chunk, ' ' );
			}
			if ( $cut < $limit / 2 ) {
				$cut = $limit;
			}
			$parts[] = rtrim( mb_substr( $text, 0, $cut ) );
			$text    = ltrim( mb_substr( $text, $cut ) );
		}
		$parts[] = $text;

		return $parts;
	}
}
