<?php
/**
 * Bot menu: a tree of reply-keyboard buttons edited on the Telegram AI → Menu tab.
 *
 * Every item has a label, an optional /command and one action:
 * - text:    sends a message;
 * - url:     sends a message with a link button;
 * - files:   sends files from the media library (PDF catalogs, price lists, photos);
 * - submenu: opens its own keyboard with child items and a "Back" button.
 *
 * Which submenu a user is in is kept per user, so "Back" and duplicate labels on
 * different levels work as expected.
 *
 * @package TgAi
 */

namespace TgAi;

use WP_Error;

defined( 'ABSPATH' ) || exit;

class Menu {

	public const OPTION    = 'tgai_menu';
	public const MAX_DEPTH = 3;
	public const TYPES     = array( 'text', 'url', 'files', 'submenu' );

	/** Commands the bot already handles itself. */
	public const RESERVED = array( 'start', 'help', 'reset', 'stop', 'broadcast', 'cancel', 'delete', 'stats', 'manager', 'end', 'bindgroup' );

	private const STATE = 'tgai_menu_at_';

	/** Formatting allowed in button texts: what Telegram can show. */
	private const ALLOWED_TAGS = array(
		'b'      => array(),
		'strong' => array(),
		'i'      => array(),
		'em'     => array(),
		'u'      => array(),
		's'      => array(),
		'code'   => array(),
		'a'      => array( 'href' => true ),
	);

	public function __construct( private ?Telegram_Client $telegram = null ) {
		$this->telegram = $telegram ?? new Telegram_Client();
	}

	// ------------------------------------------------------------------ storage

	/**
	 * The menu tree. On first use it is built from the old "Menu buttons" setting.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function items(): array {
		$saved = get_option( self::OPTION, null );
		if ( is_array( $saved ) ) {
			return $saved;
		}

		$items = array();
		foreach ( Settings::menu_buttons() as $i => $button ) {
			$items[] = array(
				'id'       => 'm' . ( $i + 1 ),
				'label'    => $button['label'],
				'command'  => '',
				'type'     => $button['type'],
				'text'     => 'text' === $button['type'] ? $button['value'] : '',
				'url'      => 'url' === $button['type'] ? $button['value'] : '',
				'files'    => array(),
				'children' => array(),
			);
		}
		return $items;
	}

	/**
	 * Cleans and stores a tree coming from the editor.
	 *
	 * @param array<int,mixed> $tree
	 * @return string[] Problems found (items are fixed or skipped, never stored broken).
	 */
	public static function save( array $tree ): array {
		$errors   = array();
		$commands = array();
		$ids      = array();
		$clean    = self::sanitize( $tree, 1, $commands, $ids, $errors );
		update_option( self::OPTION, $clean, false );
		return $errors;
	}

	/**
	 * @param array<int,mixed>  $items
	 * @param array<string,int> $commands
	 * @param array<string,int> $ids
	 * @param string[]          $errors
	 * @return array<int,array<string,mixed>>
	 */
	public static function sanitize( array $items, int $depth, array &$commands, array &$ids, array &$errors ): array {
		$clean  = array();
		$labels = array();

		foreach ( $items as $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}

			$label = trim( sanitize_text_field( (string) ( $raw['label'] ?? '' ) ) );
			if ( '' === $label ) {
				continue; // An empty row in the editor.
			}
			$label = mb_substr( $label, 0, 64 );

			if ( isset( $labels[ $label ] ) ) {
				/* translators: %s: button label */
				$errors[] = sprintf( __( 'Duplicate button "%s" on one level: the second one was skipped.', 'tg-ai-assistant' ), $label );
				continue;
			}
			$labels[ $label ] = 1;

			$type = in_array( $raw['type'] ?? '', self::TYPES, true ) ? (string) $raw['type'] : 'text';
			if ( 'submenu' === $type && $depth >= self::MAX_DEPTH ) {
				/* translators: %s: button label */
				$errors[] = sprintf( __( '"%s": submenus can be at most 3 levels deep, it became a text button.', 'tg-ai-assistant' ), $label );
				$type     = 'text';
			}

			$id = preg_replace( '/[^a-z0-9_-]/i', '', (string) ( $raw['id'] ?? '' ) );
			if ( '' === $id || isset( $ids[ $id ] ) ) {
				$id = 'm' . substr( md5( $label . wp_rand() ), 0, 8 );
			}
			$ids[ $id ] = 1;

			$command = strtolower( ltrim( trim( (string) ( $raw['command'] ?? '' ) ), '/' ) );
			if ( '' !== $command ) {
				if ( ! preg_match( '/^[a-z0-9_]{1,32}$/', $command ) ) {
					/* translators: 1: command, 2: button label */
					$errors[] = sprintf( __( 'Command "%1$s" (%2$s) was removed: only Latin letters, digits and _ are allowed, up to 32.', 'tg-ai-assistant' ), $command, $label );
					$command  = '';
				} elseif ( in_array( $command, self::RESERVED, true ) || isset( $commands[ $command ] ) ) {
					/* translators: 1: command, 2: button label */
					$errors[] = sprintf( __( 'Command /%1$s (%2$s) was removed: it is already used.', 'tg-ai-assistant' ), $command, $label );
					$command  = '';
				} else {
					$commands[ $command ] = 1;
				}
			}

			$files = array();
			foreach ( (array) ( $raw['files'] ?? array() ) as $file ) {
				$attachment = (int) ( is_array( $file ) ? ( $file['id'] ?? 0 ) : $file );
				if ( $attachment > 0 ) {
					$files[] = array(
						'id'      => $attachment,
						'caption' => mb_substr( sanitize_textarea_field( (string) ( $file['caption'] ?? '' ) ), 0, 1000 ),
					);
				}
			}

			$url = esc_url_raw( trim( (string) ( $raw['url'] ?? '' ) ), array( 'http', 'https', 'tg' ) );
			if ( 'url' === $type && '' === $url ) {
				/* translators: %s: button label */
				$errors[] = sprintf( __( '"%s": the link is empty or invalid.', 'tg-ai-assistant' ), $label );
			}

			$clean[] = array(
				'id'       => $id,
				'label'    => $label,
				'command'  => $command,
				'type'     => $type,
				'text'     => mb_substr( wp_kses( (string) ( $raw['text'] ?? '' ), self::ALLOWED_TAGS ), 0, 4000 ),
				'url'      => $url,
				'files'    => $files,
				'children' => 'submenu' === $type ? self::sanitize( (array) ( $raw['children'] ?? array() ), $depth + 1, $commands, $ids, $errors ) : array(),
			);
		}

		return $clean;
	}

	// ------------------------------------------------------------------ lookup

	/**
	 * All items by id, each with its parent id ('' for the top level).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function flat( ?array $items = null, string $parent = '' ): array {
		$flat = array();
		foreach ( $items ?? self::items() as $item ) {
			$flat[ $item['id'] ] = $item + array( 'parent' => $parent );
			if ( $item['children'] ) {
				$flat += self::flat( $item['children'], $item['id'] );
			}
		}
		return $flat;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function by_command( string $command ): ?array {
		$command = strtolower( ltrim( $command, '/' ) );
		foreach ( self::flat() as $item ) {
			if ( '' !== $item['command'] && $item['command'] === $command ) {
				return $item;
			}
		}
		return null;
	}

	/**
	 * Submenu the user is in, or null for the main menu.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function current( int $user_id ): ?array {
		$id = (string) get_transient( self::STATE . $user_id );
		if ( '' === $id ) {
			return null;
		}
		$item = self::flat()[ $id ] ?? null;
		return $item && 'submenu' === $item['type'] ? $item : null;
	}

	public static function set_current( int $user_id, string $id ): void {
		if ( '' === $id ) {
			delete_transient( self::STATE . $user_id );
		} else {
			set_transient( self::STATE . $user_id, $id, DAY_IN_SECONDS );
		}
	}

	/**
	 * What a pressed button means for this user.
	 *
	 * @return array{action:string,item?:array<string,mixed>}|null back | broadcast | item, or null for free text.
	 */
	public static function resolve( int $user_id, string $text ): ?array {
		if ( '' === $text ) {
			return null;
		}

		if ( Settings::text( 'menu_back' ) === $text ) {
			return array( 'action' => 'back' );
		}

		if ( Settings::is_admin( $user_id ) && Settings::text( 'broadcast_button' ) === $text ) {
			return array( 'action' => 'broadcast' );
		}

		// The level the user is on first, then anywhere (an old keyboard may still be on screen).
		$current = self::current( $user_id );
		$levels  = array( $current ? $current['children'] : self::items(), array_values( self::flat() ) );
		foreach ( $levels as $level ) {
			foreach ( $level as $item ) {
				if ( $item['label'] === $text ) {
					return array(
						'action' => 'item',
						'item'   => self::flat()[ $item['id'] ] ?? $item,
					);
				}
			}
		}

		return null;
	}

	/**
	 * Is this text one of the bot's own buttons (and not a message for a manager or the AI)?
	 */
	public static function is_button( string $text ): bool {
		if ( '' === $text ) {
			return false;
		}
		if ( in_array( $text, array( Settings::text( 'menu_back' ), Settings::text( 'broadcast_button' ) ), true ) ) {
			return true;
		}
		return in_array( $text, array_column( self::flat(), 'label' ), true );
	}

	/**
	 * Reply keyboard for the level the user is on.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function keyboard( int $user_id = 0 ): ?array {
		$current = $user_id ? self::current( $user_id ) : null;
		$rows    = array();

		if ( $current ) {
			$rows   = self::rows( array_column( $current['children'], 'label' ) );
			$rows[] = array( array( 'text' => Settings::text( 'menu_back' ) ) );
		} else {
			$rows = self::rows( array_column( self::items(), 'label' ) );
			if ( Settings::handoff_ready() ) {
				$rows[] = array( array( 'text' => Settings::text( 'handoff_button' ) ) );
			}
			if ( Settings::is_admin( $user_id ) ) {
				$rows[] = array( array( 'text' => Settings::text( 'broadcast_button' ) ) );
			}
		}

		if ( ! $rows ) {
			return null;
		}

		return array(
			'keyboard'        => $rows,
			'resize_keyboard' => true,
			'is_persistent'   => true,
		);
	}

	/**
	 * Two buttons per row; a long label gets a row of its own.
	 *
	 * @param string[] $labels
	 * @return array<int,array<int,array{text:string}>>
	 */
	private static function rows( array $labels ): array {
		$rows = array();
		$row  = array();
		foreach ( $labels as $label ) {
			if ( mb_strlen( $label ) > 28 ) {
				if ( $row ) {
					$rows[] = $row;
					$row    = array();
				}
				$rows[] = array( array( 'text' => $label ) );
				continue;
			}
			$row[] = array( 'text' => $label );
			if ( 2 === count( $row ) ) {
				$rows[] = $row;
				$row    = array();
			}
		}
		if ( $row ) {
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * Commands for the Telegram "Menu" button: the base list from the Menu tab plus item commands.
	 *
	 * @return array<string,string> command => description
	 */
	public static function commands(): array {
		$commands = array();
		foreach ( preg_split( '/\R/', (string) Settings::get( 'base_commands' ) ) ?: array() as $line ) {
			if ( preg_match( '/^\s*\/?([a-z0-9_]{1,32})\s*[-—–]\s*(.+)$/u', $line, $m ) ) {
				$commands[ $m[1] ] = trim( $m[2] );
			}
		}
		foreach ( self::flat() as $item ) {
			if ( '' !== $item['command'] ) {
				$commands[ $item['command'] ] = $item['label'];
			}
		}
		return $commands;
	}

	/**
	 * @return mixed|WP_Error
	 */
	public function sync_commands() {
		return $this->telegram->set_my_commands( self::commands() );
	}

	// ------------------------------------------------------------------ actions

	/**
	 * Runs a menu item for the user.
	 *
	 * @param array<string,mixed> $item
	 */
	public function open( int $chat_id, int $user_id, array $item ): void {
		if ( 'submenu' === $item['type'] ) {
			self::set_current( $user_id, (string) $item['id'] );
			$this->send( $chat_id, '' !== trim( $item['text'] ) ? $item['text'] : '📂 ' . esc_html( $item['label'] ), self::keyboard( $user_id ) );
			return;
		}

		if ( 'url' === $item['type'] ) {
			$text   = '' !== trim( $item['text'] ) ? $item['text'] : esc_html( $item['label'] );
			$button = array(
				'inline_keyboard' => array( array( array( 'text' => '🔗 ' . $item['label'], 'url' => $item['url'] ) ) ),
			);
			$sent   = $this->send( $chat_id, $text, $button );
			if ( is_wp_error( $sent ) ) {
				// Telegram rejects some links in buttons (e.g. local domains): send the link as text.
				$this->send( $chat_id, $text . "\n" . esc_html( $item['url'] ), self::keyboard( $user_id ) );
			}
			return;
		}

		if ( 'files' === $item['type'] ) {
			if ( '' !== trim( $item['text'] ) ) {
				$this->send( $chat_id, $item['text'], self::keyboard( $user_id ) );
			}
			$sent = 0;
			foreach ( $item['files'] as $file ) {
				if ( ! is_wp_error( $this->send_file( $chat_id, (int) $file['id'], (string) $file['caption'] ) ) ) {
					++$sent;
				}
			}
			if ( 0 === $sent ) {
				$this->send( $chat_id, esc_html__( 'Sorry, the files are not available right now.', 'tg-ai-assistant' ), self::keyboard( $user_id ) );
			}
			return;
		}

		$this->send( $chat_id, '' !== trim( $item['text'] ) ? $item['text'] : esc_html( $item['label'] ), self::keyboard( $user_id ) );
	}

	/**
	 * "Back": one level up.
	 */
	public function back( int $chat_id, int $user_id ): void {
		$current = self::current( $user_id );
		$parent  = $current && '' !== $current['parent'] ? ( self::flat()[ $current['parent'] ] ?? null ) : null;

		self::set_current( $user_id, $parent ? (string) $parent['id'] : '' );
		$this->send(
			$chat_id,
			$parent ? '📂 ' . esc_html( $parent['label'] ) : esc_html( Settings::text( 'menu_home' ) ),
			self::keyboard( $user_id )
		);
	}

	/**
	 * Item texts may use Telegram HTML (<b>, <i>, <a href>...).
	 *
	 * @param array<string,mixed>|null $markup
	 * @return mixed|WP_Error
	 */
	private function send( int $chat_id, string $text, ?array $markup ) {
		$html  = Telegram_Html::convert( nl2br( $text ) )['html'];
		$extra = array( 'parse_mode' => 'HTML' );
		if ( $markup ) {
			$extra['reply_markup'] = $markup;
		}
		$sent = $this->telegram->send_message( $chat_id, $html, $extra );

		if ( is_wp_error( $sent ) && 400 === (int) ( $sent->get_error_data()['error_code'] ?? 0 ) && empty( $markup['inline_keyboard'] ) ) {
			unset( $extra['parse_mode'] );
			$sent = $this->telegram->send_message( $chat_id, Telegram_Html::to_text( $html ), $extra );
		}
		return $sent;
	}

	/**
	 * Sends a media-library file. The upload happens once; then Telegram's file_id is reused.
	 *
	 * @return mixed|WP_Error
	 */
	private function send_file( int $chat_id, int $attachment_id, string $caption ) {
		$path = (string) get_attached_file( $attachment_id );
		if ( '' === $path || ! is_readable( $path ) ) {
			Logger::log( 'menu_file_missing', array( 'attachment' => $attachment_id ) );
			return new WP_Error( 'tgai_no_file', 'File not found' );
		}
		if ( filesize( $path ) > 50 * MB_IN_BYTES ) {
			Logger::log( 'menu_file_too_big', array( 'attachment' => $attachment_id ) );
			return new WP_Error( 'tgai_file_too_big', 'Bots can send files up to 50 MB' );
		}

		$key     = 'tgai_doc_' . md5( $path . '|' . filesize( $path ) . '|' . filemtime( $path ) );
		$file_id = (string) get_transient( $key );
		$result  = $this->telegram->send_document( $chat_id, '' !== $file_id ? $file_id : $path, $caption );

		// A cached file_id can expire: upload again.
		if ( is_wp_error( $result ) && '' !== $file_id ) {
			delete_transient( $key );
			$file_id = '';
			$result  = $this->telegram->send_document( $chat_id, $path, $caption );
		}

		if ( '' === $file_id && is_array( $result ) ) {
			$sent_id = (string) ( $result['document']['file_id'] ?? $result['video']['file_id'] ?? $result['audio']['file_id'] ?? '' );
			if ( '' === $sent_id && ! empty( $result['photo'] ) ) {
				$largest = end( $result['photo'] );
				$sent_id = (string) ( $largest['file_id'] ?? '' );
			}
			if ( '' !== $sent_id ) {
				set_transient( $key, $sent_id, MONTH_IN_SECONDS );
			}
		}

		return $result;
	}
}
