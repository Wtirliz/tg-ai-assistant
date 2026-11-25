<?php
/**
 * Plugin settings: one option array, secrets can be overridden by constants in wp-config.php.
 *
 * @package TgAi
 */

namespace TgAi;

defined( 'ABSPATH' ) || exit;

final class Settings {

	public const OPTION = 'tgai_settings';

	/**
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'bot_token'           => '',
			'webhook_secret'      => '',
			'admin_ids'           => '',
			'welcome_message'     => "Hi! I'm the assistant of this website.\nAsk me anything about our services, or use the menu below.",
			'menu_buttons'        => "About us | text | We build websites and AI tools for businesses.\nWebsite | url | " . home_url( '/' ),
			'ai_enabled'          => 1,
			'ai_provider'         => 'anthropic',
			'anthropic_api_key'   => '',
			'model'               => 'claude-haiku-5-5',
			'openai_base_url'     => 'https://api.groq.com/openai/v1',
			'openai_api_key'      => '',
			'openai_model'        => 'openai/gpt-oss-120b',
			'max_tokens'          => 700,
			'system_prompt'       => "You are a friendly support assistant of the website \"{site_name}\".\nAnswer briefly (up to 5 sentences), in the language of the user's question.\nUse ONLY the facts from the website context. If the context does not contain the answer, say so honestly and suggest contacting the team. Never invent prices, dates or contacts.",
			'extra_context'       => '',
			'handoff_enabled'     => 1,
			'manager_ids'         => '',
			'manager_group_id'    => '',
			'handoff_wait_minutes' => 15,
			'handoff_idle_hours'  => 12,
			'handoff_button'      => '',
			'handoff_waiting'     => '',
			'handoff_joined'      => '',
			'handoff_busy'        => '',
			'handoff_closed'      => '',
			'menu_back'           => '',
			'menu_home'           => '',
			'broadcast_button'    => '',
			'base_commands'       => "start - Start\nhelp - Help\nmanager - Talk to a manager\nreset - New conversation\nstop - Unsubscribe from news",
			'sources_title'       => '',
			'error_message'       => '',
			'rate_limit_message'  => '',
			'kb_post_types'       => array( 'post', 'page' ),
			'kb_max_docs'         => 4,
			'history_length'      => 6,
			'rate_limit_per_hour' => 20,
			'show_sources'        => 1,
			'send_post_types'     => array( 'post' ),
		);
	}

	/**
	 * Creates the option and a random webhook secret on first activation.
	 */
	public static function ensure_defaults(): void {
		$current = get_option( self::OPTION, array() );
		$merged  = wp_parse_args( is_array( $current ) ? $current : array(), self::defaults() );

		if ( '' === $merged['webhook_secret'] ) {
			// Telegram allows A-Z, a-z, 0-9, _ and - in secret_token.
			$merged['webhook_secret'] = wp_generate_password( 48, false, false );
		}

		update_option( self::OPTION, $merged, false );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function all(): array {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	/**
	 * @return mixed
	 */
	public static function get( string $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	/**
	 * Secrets: a constant in wp-config.php wins over the value stored in the database.
	 */
	public static function bot_token(): string {
		return defined( 'TGAI_BOT_TOKEN' ) ? (string) TGAI_BOT_TOKEN : (string) self::get( 'bot_token' );
	}

	public static function anthropic_key(): string {
		return defined( 'TGAI_ANTHROPIC_API_KEY' ) ? (string) TGAI_ANTHROPIC_API_KEY : (string) self::get( 'anthropic_api_key' );
	}

	public static function openai_key(): string {
		return defined( 'TGAI_OPENAI_API_KEY' ) ? (string) TGAI_OPENAI_API_KEY : (string) self::get( 'openai_api_key' );
	}

	/**
	 * "anthropic" (Claude) or "openai" (any OpenAI-compatible API: Groq, Gemini, OpenRouter, Ollama...).
	 */
	public static function provider(): string {
		return 'openai' === self::get( 'ai_provider' ) ? 'openai' : 'anthropic';
	}

	/**
	 * Key of the active provider. A local Ollama needs no key, so any non-empty base URL
	 * on localhost counts as configured.
	 */
	public static function api_key(): string {
		if ( 'openai' !== self::provider() ) {
			return self::anthropic_key();
		}
		$key = self::openai_key();
		if ( '' === $key && preg_match( '#^https?://(localhost|127\.0\.0\.1)[:/]#', (string) self::get( 'openai_base_url' ) ) ) {
			return 'ollama';
		}
		return $key;
	}

	/**
	 * Bot phrases that admins can translate in the settings; empty means the built-in text.
	 */
	public static function text( string $key ): string {
		$value = trim( (string) self::get( $key ) );
		return '' !== $value ? $value : self::default_text( $key );
	}

	public static function default_text( string $key ): string {
		return match ( $key ) {
			'sources_title'      => __( 'More on the website:', 'tg-ai-assistant' ),
			'error_message'      => __( 'Sorry, I cannot answer right now. Please try again in a minute.', 'tg-ai-assistant' ),
			'rate_limit_message' => __( 'You have sent a lot of questions in the last hour. Please try again a bit later.', 'tg-ai-assistant' ),
			'handoff_button'     => __( '👤 Talk to a manager', 'tg-ai-assistant' ),
			'menu_back'          => __( '⬅️ Back', 'tg-ai-assistant' ),
			'menu_home'          => __( 'Main menu', 'tg-ai-assistant' ),
			'broadcast_button'   => __( '📣 Broadcast', 'tg-ai-assistant' ),
			'handoff_waiting'    => __( 'I have called a manager. Please wait — they will reply right here. You can already describe your question.', 'tg-ai-assistant' ),
			'handoff_joined'     => __( 'Manager {name} has joined the chat.', 'tg-ai-assistant' ),
			'handoff_busy'       => __( 'All managers are busy right now. We will reply here as soon as possible.', 'tg-ai-assistant' ),
			'handoff_closed'     => __( 'The conversation with the manager has ended. I am the AI assistant again — ask me anything.', 'tg-ai-assistant' ),
			default              => '',
		};
	}

	/**
	 * Telegram IDs of managers. Bot admins can always act as managers too.
	 *
	 * @return int[]
	 */
	public static function manager_ids(): array {
		$ids = array_map( 'intval', preg_split( '/[\s,;]+/', (string) self::get( 'manager_ids' ), -1, PREG_SPLIT_NO_EMPTY ) ?: array() );
		return array_values( array_unique( array_filter( array_merge( $ids, self::admin_ids() ) ) ) );
	}

	public static function is_manager( int $user_id ): bool {
		return $user_id > 0 && in_array( $user_id, self::manager_ids(), true );
	}

	/**
	 * Supergroup with topics where every client gets a topic. 0 = managers work in private chats.
	 */
	public static function manager_group_id(): int {
		return (int) self::get( 'manager_group_id' );
	}

	public static function handoff_ready(): bool {
		return (bool) self::get( 'handoff_enabled' ) && ( 0 !== self::manager_group_id() || self::manager_ids() );
	}

	public static function active_model(): string {
		return (string) self::get( 'openai' === self::provider() ? 'openai_model' : 'model' );
	}

	public static function webhook_secret(): string {
		return (string) self::get( 'webhook_secret' );
	}

	public static function ai_ready(): bool {
		return (bool) self::get( 'ai_enabled' ) && '' !== self::api_key();
	}

	/**
	 * Telegram user IDs allowed to use admin commands.
	 *
	 * @return int[]
	 */
	public static function admin_ids(): array {
		$ids = preg_split( '/[\s,;]+/', (string) self::get( 'admin_ids' ), -1, PREG_SPLIT_NO_EMPTY );
		return array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
	}

	public static function is_admin( int $user_id ): bool {
		return $user_id > 0 && in_array( $user_id, self::admin_ids(), true );
	}

	/**
	 * Menu buttons are stored as lines: "Label | type | value" (type: text or url).
	 *
	 * @return array<int,array{label:string,type:string,value:string}>
	 */
	public static function menu_buttons(): array {
		$buttons = array();
		$lines   = preg_split( '/\R/', (string) self::get( 'menu_buttons' ) );

		foreach ( (array) $lines as $line ) {
			$parts = array_map( 'trim', explode( '|', $line, 3 ) );
			if ( count( $parts ) < 3 || '' === $parts[0] || '' === $parts[2] ) {
				continue;
			}
			$type = strtolower( $parts[1] );
			if ( ! in_array( $type, array( 'text', 'url' ), true ) ) {
				continue;
			}
			$buttons[] = array(
				'label' => $parts[0],
				'type'  => $type,
				'value' => $parts[2],
			);
		}

		return $buttons;
	}

	/**
	 * System prompt with placeholders resolved.
	 */
	public static function system_prompt(): string {
		return strtr(
			(string) self::get( 'system_prompt' ),
			array(
				'{site_name}' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'{site_url}'  => home_url( '/' ),
			)
		);
	}
}
