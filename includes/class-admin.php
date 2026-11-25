<?php
/**
 * wp-admin screens: settings, broadcast form and bot status.
 *
 * @package TgAi
 */

namespace TgAi;

defined( 'ABSPATH' ) || exit;

class Admin {

	private const SLUG   = 'tg-ai-assistant';
	private const NOTICE = 'tgai_admin_notice_';

	/** Set while the Menu tab stores its own fields, so the Settings sanitizer does not reset the rest. */
	private static bool $partial_save = false;

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'register_setting' ) );
		add_action( 'admin_post_tgai_webhook', array( $this, 'handle_webhook_action' ) );
		add_action( 'admin_post_tgai_broadcast', array( $this, 'handle_broadcast' ) );
		add_action( 'admin_post_tgai_export_subscribers', array( $this, 'handle_export' ) );
		add_action( 'admin_post_tgai_save_menu', array( $this, 'handle_save_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( TGAI_FILE ), array( $this, 'action_links' ) );
	}

	public function menu(): void {
		add_menu_page(
			__( 'Telegram AI Assistant', 'tg-ai-assistant' ),
			__( 'Telegram AI', 'tg-ai-assistant' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-format-chat',
			81
		);
	}

	/**
	 * @param string[] $links
	 * @return string[]
	 */
	public function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Settings', 'tg-ai-assistant' ) . '</a>' );
		return $links;
	}

	public function register_setting(): void {
		register_setting(
			'tgai',
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
			)
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public function sanitize( $input ): array {
		if ( self::$partial_save && is_array( $input ) ) {
			return $input; // Already cleaned by handle_save_menu().
		}

		$input   = is_array( $input ) ? wp_unslash( $input ) : array();
		$current = Settings::all();
		$types   = array_keys( get_post_types( array( 'public' => true ) ) );

		$clean = array(
			// The secret is generated on activation and never edited by hand.
			'webhook_secret'      => $current['webhook_secret'],
			'admin_ids'           => sanitize_text_field( $input['admin_ids'] ?? '' ),
			'welcome_message'     => sanitize_textarea_field( $input['welcome_message'] ?? '' ),
			// Edited on the Menu tab.
			'menu_buttons'        => (string) $current['menu_buttons'],
			'menu_back'           => (string) $current['menu_back'],
			'menu_home'           => (string) $current['menu_home'],
			'broadcast_button'    => (string) $current['broadcast_button'],
			'base_commands'       => (string) $current['base_commands'],
			'ai_enabled'          => empty( $input['ai_enabled'] ) ? 0 : 1,
			'sources_title'       => sanitize_text_field( $input['sources_title'] ?? '' ),
			'error_message'       => sanitize_text_field( $input['error_message'] ?? '' ),
			'rate_limit_message'  => sanitize_text_field( $input['rate_limit_message'] ?? '' ),
			'handoff_enabled'     => empty( $input['handoff_enabled'] ) ? 0 : 1,
			'manager_ids'         => implode( ', ', array_filter( array_map( 'intval', preg_split( '/[\s,;]+/', (string) ( $input['manager_ids'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY ) ?: array() ) ) ),
			'manager_group_id'    => preg_match( '/^-?\d+$/', trim( (string) ( $input['manager_group_id'] ?? '' ) ) ) ? trim( (string) $input['manager_group_id'] ) : '',
			'handoff_wait_minutes' => max( 0, (int) ( $input['handoff_wait_minutes'] ?? 15 ) ),
			'handoff_idle_hours'  => max( 0, (int) ( $input['handoff_idle_hours'] ?? 12 ) ),
			'handoff_button'      => sanitize_text_field( $input['handoff_button'] ?? '' ),
			'handoff_waiting'     => sanitize_text_field( $input['handoff_waiting'] ?? '' ),
			'handoff_joined'      => sanitize_text_field( $input['handoff_joined'] ?? '' ),
			'handoff_busy'        => sanitize_text_field( $input['handoff_busy'] ?? '' ),
			'handoff_closed'      => sanitize_text_field( $input['handoff_closed'] ?? '' ),
			'ai_provider'         => 'openai' === ( $input['ai_provider'] ?? '' ) ? 'openai' : 'anthropic',
			'model'               => sanitize_text_field( $input['model'] ?? '' ) ?: Settings::defaults()['model'],
			'openai_base_url'     => untrailingslashit( esc_url_raw( trim( (string) ( $input['openai_base_url'] ?? '' ) ), array( 'http', 'https' ) ) ) ?: Settings::defaults()['openai_base_url'],
			'openai_model'        => sanitize_text_field( $input['openai_model'] ?? '' ) ?: Settings::defaults()['openai_model'],
			'max_tokens'          => min( 4000, max( 100, (int) ( $input['max_tokens'] ?? 700 ) ) ),
			'system_prompt'       => sanitize_textarea_field( $input['system_prompt'] ?? '' ),
			'extra_context'       => sanitize_textarea_field( $input['extra_context'] ?? '' ),
			'kb_post_types'       => array_values( array_intersect( (array) ( $input['kb_post_types'] ?? array() ), $types ) ),
			'kb_max_docs'         => min( 10, max( 1, (int) ( $input['kb_max_docs'] ?? 4 ) ) ),
			'history_length'      => min( 20, max( 0, (int) ( $input['history_length'] ?? 6 ) ) ),
			'rate_limit_per_hour' => min( 1000, max( 0, (int) ( $input['rate_limit_per_hour'] ?? 20 ) ) ),
			'show_sources'        => empty( $input['show_sources'] ) ? 0 : 1,
			'send_post_types'     => array_values( array_intersect( (array) ( $input['send_post_types'] ?? array() ), $types ) ),
		);

		// Secrets: an empty field keeps the saved value, so it is never printed back into the page.
		foreach ( array( 'bot_token', 'anthropic_api_key', 'openai_api_key' ) as $secret ) {
			$value            = trim( sanitize_text_field( $input[ $secret ] ?? '' ) );
			$clean[ $secret ] = '' !== $value ? $value : (string) $current[ $secret ];
		}

		if ( '' === $clean['system_prompt'] ) {
			$clean['system_prompt'] = Settings::defaults()['system_prompt'];
		}

		return $clean;
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab  = sanitize_key( $_GET['tab'] ?? 'settings' );
		$tabs = array(
			'settings'    => __( 'Settings', 'tg-ai-assistant' ),
			'menu'        => __( 'Menu', 'tg-ai-assistant' ),
			'broadcast'   => __( 'Broadcast', 'tg-ai-assistant' ),
			'subscribers' => __( 'Subscribers', 'tg-ai-assistant' ),
			'tickets'     => __( 'Manager chats', 'tg-ai-assistant' ),
			'status'      => __( 'Status', 'tg-ai-assistant' ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'settings';
		}

		echo '<div class="wrap"><h1>' . esc_html__( 'Telegram AI Assistant', 'tg-ai-assistant' ) . '</h1>';
		$this->print_notice();

		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			printf(
				'<a href="%s" class="nav-tab %s">%s</a>',
				esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&tab=' . $key ) ),
				$key === $tab ? 'nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';

		match ( $tab ) {
			'broadcast'   => $this->render_broadcast(),
			'menu'        => $this->render_menu(),
			'subscribers' => $this->render_subscribers(),
			'tickets'     => $this->render_tickets(),
			'status'      => $this->render_status(),
			default     => $this->render_settings(),
		};

		echo '</div>';
	}

	private function render_settings(): void {
		$s     = Settings::all();
		$name  = Settings::OPTION;
		$types = get_post_types( array( 'public' => true ), 'objects' );

		echo '<form method="post" action="options.php">';
		settings_fields( 'tgai' );

		echo '<h2>' . esc_html__( 'Telegram', 'tg-ai-assistant' ) . '</h2><table class="form-table" role="presentation">';

		$this->secret_row( 'bot_token', __( 'Bot token', 'tg-ai-assistant' ), 'TGAI_BOT_TOKEN', __( 'Get it from @BotFather.', 'tg-ai-assistant' ) );

		$this->row(
			__( 'Admin Telegram IDs', 'tg-ai-assistant' ),
			sprintf( '<input type="text" class="regular-text" name="%s[admin_ids]" value="%s">', esc_attr( $name ), esc_attr( $s['admin_ids'] ) ),
			__( 'Comma separated. Admins can use /broadcast and /stats. Your ID: send /start to @userinfobot.', 'tg-ai-assistant' )
		);

		$this->row(
			__( 'Welcome message', 'tg-ai-assistant' ),
			sprintf( '<textarea class="large-text" rows="3" name="%s[welcome_message]">%s</textarea>', esc_attr( $name ), esc_textarea( $s['welcome_message'] ) )
		);

		$this->row(
			__( 'Menu buttons', 'tg-ai-assistant' ),
			sprintf(
				'<a class="button" href="%s">%s</a>',
				esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&tab=menu' ) ),
				esc_html__( 'Edit the menu', 'tg-ai-assistant' )
			),
			__( 'Buttons, submenus, files and commands are set up on the Menu tab.', 'tg-ai-assistant' )
		);

		echo '</table><h2>' . esc_html__( 'AI answers', 'tg-ai-assistant' ) . '</h2><table class="form-table" role="presentation">';

		$this->row(
			__( 'Enable AI', 'tg-ai-assistant' ),
			$this->checkbox( 'ai_enabled', (bool) $s['ai_enabled'], __( 'Answer free-text questions with AI', 'tg-ai-assistant' ) )
		);

		$providers = array(
			'anthropic' => __( 'Anthropic Claude (paid)', 'tg-ai-assistant' ),
			'openai'    => __( 'OpenAI-compatible API: Groq, Google Gemini, OpenRouter, Ollama…', 'tg-ai-assistant' ),
		);
		$radios    = '';
		foreach ( $providers as $value => $label ) {
			$radios .= sprintf(
				'<label style="display:block;margin-bottom:6px"><input type="radio" name="%s[ai_provider]" value="%s" %s> %s</label>',
				esc_attr( $name ),
				esc_attr( $value ),
				checked( Settings::provider(), $value, false ),
				esc_html( $label )
			);
		}
		$this->row( __( 'Provider', 'tg-ai-assistant' ), $radios, __( 'Save the settings after switching: only the fields of the selected provider are used.', 'tg-ai-assistant' ) );

		echo '<tr><th colspan="2" style="padding-bottom:0"><h3 style="margin:0">' . esc_html__( 'Anthropic Claude', 'tg-ai-assistant' ) . '</h3></th></tr>';

		$this->secret_row( 'anthropic_api_key', __( 'Anthropic API key', 'tg-ai-assistant' ), 'TGAI_ANTHROPIC_API_KEY', __( 'platform.claude.com → API keys.', 'tg-ai-assistant' ) );

		$this->row(
			__( 'Claude model', 'tg-ai-assistant' ),
			sprintf( '<input type="text" class="regular-text code" name="%s[model]" value="%s">', esc_attr( $name ), esc_attr( $s['model'] ) ),
			__( 'Model ID from the Anthropic docs. A small, fast model is enough for support answers.', 'tg-ai-assistant' )
		);

		echo '<tr><th colspan="2" style="padding-bottom:0"><h3 style="margin:0">' . esc_html__( 'OpenAI-compatible API', 'tg-ai-assistant' ) . '</h3></th></tr>';

		$this->row(
			__( 'API base URL', 'tg-ai-assistant' ),
			sprintf( '<input type="url" class="regular-text code" name="%s[openai_base_url]" value="%s">', esc_attr( $name ), esc_attr( $s['openai_base_url'] ) ),
			__( 'Groq (free): https://api.groq.com/openai/v1 · Gemini: https://generativelanguage.googleapis.com/v1beta/openai · OpenRouter: https://openrouter.ai/api/v1 · Ollama (local, no key): http://localhost:11434/v1', 'tg-ai-assistant' )
		);

		$this->secret_row( 'openai_api_key', __( 'API key', 'tg-ai-assistant' ), 'TGAI_OPENAI_API_KEY', __( 'Groq: console.groq.com/keys. Not needed for a local Ollama.', 'tg-ai-assistant' ) );

		$this->row(
			__( 'Model', 'tg-ai-assistant' ),
			sprintf( '<input type="text" class="regular-text code" name="%s[openai_model]" value="%s">', esc_attr( $name ), esc_attr( $s['openai_model'] ) ),
			__( 'Model ID from the provider’s model list, e.g. openai/gpt-oss-120b on Groq (raise Max tokens to ~1500: it reasons before answering).', 'tg-ai-assistant' )
		);

		echo '<tr><th colspan="2" style="padding-bottom:0"><h3 style="margin:0">' . esc_html__( 'Answers', 'tg-ai-assistant' ) . '</h3></th></tr>';

		$this->row(
			__( 'System prompt', 'tg-ai-assistant' ),
			sprintf( '<textarea class="large-text" rows="6" name="%s[system_prompt]">%s</textarea>', esc_attr( $name ), esc_textarea( $s['system_prompt'] ) ),
			__( 'Placeholders: {site_name}, {site_url}.', 'tg-ai-assistant' )
		);

		$this->row(
			__( 'Company facts', 'tg-ai-assistant' ),
			sprintf( '<textarea class="large-text" rows="5" name="%s[extra_context]">%s</textarea>', esc_attr( $name ), esc_textarea( $s['extra_context'] ) ),
			__( 'Always added to the context: contacts, working hours, delivery terms, FAQ.', 'tg-ai-assistant' )
		);

		$checkboxes = '';
		foreach ( $types as $type ) {
			$checkboxes .= sprintf(
				'<label style="margin-right:16px"><input type="checkbox" name="%s[kb_post_types][]" value="%s" %s> %s</label>',
				esc_attr( $name ),
				esc_attr( $type->name ),
				checked( in_array( $type->name, (array) $s['kb_post_types'], true ), true, false ),
				esc_html( $type->labels->name )
			);
		}
		$this->row( __( 'Knowledge base', 'tg-ai-assistant' ), $checkboxes, __( 'Content types the bot searches for answers.', 'tg-ai-assistant' ) );

		$this->row(
			__( 'Limits', 'tg-ai-assistant' ),
			$this->number( 'kb_max_docs', (int) $s['kb_max_docs'], __( 'pages in context', 'tg-ai-assistant' ) )
				. $this->number( 'history_length', (int) $s['history_length'], __( 'messages of history', 'tg-ai-assistant' ) )
				. $this->number( 'max_tokens', (int) $s['max_tokens'], __( 'max answer tokens', 'tg-ai-assistant' ) )
				. $this->number( 'rate_limit_per_hour', (int) $s['rate_limit_per_hour'], __( 'questions per user per hour (0 = no limit)', 'tg-ai-assistant' ) )
		);

		$this->row(
			__( 'Sources', 'tg-ai-assistant' ),
			$this->checkbox( 'show_sources', (bool) $s['show_sources'], __( 'Add links to the pages used for the answer', 'tg-ai-assistant' ) )
		);

		$phrases = array(
			'sources_title'      => __( 'Sources heading', 'tg-ai-assistant' ),
			'error_message'      => __( 'Error message', 'tg-ai-assistant' ),
			'rate_limit_message' => __( 'Limit message', 'tg-ai-assistant' ),
		);
		foreach ( $phrases as $key => $label ) {
			$this->row(
				$label,
				sprintf(
					'<input type="text" class="large-text" name="%s[%s]" value="%s" placeholder="%s">',
					esc_attr( $name ),
					esc_attr( $key ),
					esc_attr( (string) ( $s[ $key ] ?? '' ) ),
					esc_attr( Settings::default_text( $key ) )
				),
				'sources_title' === $key ? __( 'Leave empty to use the default text shown in grey. Write your own to translate the bot.', 'tg-ai-assistant' ) : ''
			);
		}

		echo '</table><h2>' . esc_html__( 'Managers', 'tg-ai-assistant' ) . '</h2><table class="form-table" role="presentation">';

		$this->row(
			__( 'Live chat with a manager', 'tg-ai-assistant' ),
			$this->checkbox( 'handoff_enabled', (bool) $s['handoff_enabled'], __( 'Show a "Talk to a manager" button and let the AI offer it when a human is needed', 'tg-ai-assistant' ) )
		);

		$this->row(
			__( 'Managers group ID', 'tg-ai-assistant' ),
			sprintf( '<input type="text" class="regular-text code" name="%s[manager_group_id]" value="%s" placeholder="-100…">', esc_attr( $name ), esc_attr( (string) $s['manager_group_id'] ) ),
			__( 'Recommended. Create a Telegram group, turn on Topics, add the bot as an admin with the "Manage topics" right and send /bindgroup in the group — the ID is filled in automatically. Each client gets a topic; everything managers write in it goes to the client.', 'tg-ai-assistant' )
		);

		$this->row(
			__( 'Manager IDs', 'tg-ai-assistant' ),
			sprintf( '<input type="text" class="regular-text code" name="%s[manager_ids]" value="%s">', esc_attr( $name ), esc_attr( (string) $s['manager_ids'] ) ),
			__( 'Telegram IDs, comma separated. Used when no group is set: managers get requests in the chat with the bot. Bot admins are managers too.', 'tg-ai-assistant' )
		);

		$this->row(
			__( 'Timing', 'tg-ai-assistant' ),
			$this->number( 'handoff_wait_minutes', (int) $s['handoff_wait_minutes'], __( 'minutes without a manager → tell the client that managers are busy (0 = never)', 'tg-ai-assistant' ) )
				. $this->number( 'handoff_idle_hours', (int) $s['handoff_idle_hours'], __( 'hours without messages → close the conversation automatically (0 = never)', 'tg-ai-assistant' ) )
		);

		$handoff_phrases = array(
			'handoff_button'  => __( 'Button text', 'tg-ai-assistant' ),
			'handoff_waiting' => __( 'Manager called', 'tg-ai-assistant' ),
			'handoff_joined'  => __( 'Manager joined ({name})', 'tg-ai-assistant' ),
			'handoff_busy'    => __( 'Managers busy', 'tg-ai-assistant' ),
			'handoff_closed'  => __( 'Conversation ended', 'tg-ai-assistant' ),
		);
		foreach ( $handoff_phrases as $key => $label ) {
			$this->row(
				$label,
				sprintf(
					'<input type="text" class="large-text" name="%s[%s]" value="%s" placeholder="%s">',
					esc_attr( $name ),
					esc_attr( $key ),
					esc_attr( (string) ( $s[ $key ] ?? '' ) ),
					esc_attr( Settings::default_text( $key ) )
				)
			);
		}

		echo '</table><h2>' . esc_html__( 'News', 'tg-ai-assistant' ) . '</h2><table class="form-table" role="presentation">';

		$send_types = '';
		foreach ( $types as $type ) {
			$send_types .= sprintf(
				'<label style="margin-right:16px"><input type="checkbox" name="%s[send_post_types][]" value="%s" %s> %s</label>',
				esc_attr( $name ),
				esc_attr( $type->name ),
				checked( in_array( $type->name, (array) $s['send_post_types'], true ), true, false ),
				esc_html( $type->labels->name )
			);
		}

		$this->row(
			__( '"Send to bot" button', 'tg-ai-assistant' ),
			$send_types,
			__( 'Post types that get a "Send to bot" button in the editor sidebar and in the posts list. Pressing it again removes the previous message from all chats and sends the post anew.', 'tg-ai-assistant' )
		);

		echo '</table>';
		submit_button();
		echo '</form>';
	}

	private function render_broadcast(): void {
		$count = ( new Subscribers() )->counts()['subscribed'];

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tgai_broadcast' );
		echo '<input type="hidden" name="action" value="tgai_broadcast">';
		/* translators: %d: subscribers count */
		echo '<p>' . esc_html( sprintf( __( 'The message will be queued for %d active subscribers and delivered by WP-Cron in batches.', 'tg-ai-assistant' ), $count ) ) . '</p>';
		echo '<p>' . esc_html__( 'Tip: to send a photo, video or document, use /broadcast in the bot itself.', 'tg-ai-assistant' ) . '</p>';
		echo '<textarea name="message" class="large-text" rows="8" required></textarea>';
		submit_button( __( 'Queue broadcast', 'tg-ai-assistant' ) );
		echo '</form>';
	}

	private function render_status(): void {
		$telegram = new Telegram_Client();
		$subs     = ( new Subscribers() )->counts();
		$queue    = ( new Broadcast_Queue( $telegram ) )->counts();
		$ai       = ( new Conversation() )->stats( 30 );

		echo '<h2>' . esc_html__( 'Bot', 'tg-ai-assistant' ) . '</h2>';

		if ( ! $telegram->has_token() ) {
			echo '<p>' . esc_html__( 'Add the bot token on the Settings tab.', 'tg-ai-assistant' ) . '</p>';
		} else {
			$me   = $telegram->get_me();
			$info = $telegram->webhook_info();

			echo '<table class="widefat striped" style="max-width:760px"><tbody>';
			$this->status_row( __( 'Bot', 'tg-ai-assistant' ), is_wp_error( $me ) ? $me->get_error_message() : '@' . ( $me['username'] ?? '' ) );
			$this->status_row( __( 'Webhook URL', 'tg-ai-assistant' ), is_wp_error( $info ) ? $info->get_error_message() : ( $info['url'] ?: __( 'not set (polling mode)', 'tg-ai-assistant' ) ) );
			if ( ! is_wp_error( $info ) && ! empty( $info['last_error_message'] ) ) {
				$this->status_row( __( 'Last webhook error', 'tg-ai-assistant' ), (string) $info['last_error_message'] );
			}
			if ( ! is_wp_error( $info ) ) {
				$this->status_row( __( 'Pending updates', 'tg-ai-assistant' ), (string) (int) ( $info['pending_update_count'] ?? 0 ) );
			}
			echo '</tbody></table>';

			if ( 0 !== strpos( Webhook_Controller::url(), 'https://' ) ) {
				echo '<p><strong>' . esc_html__( 'This site is not on HTTPS, so Telegram cannot reach the webhook. For local development run: wp tgai poll', 'tg-ai-assistant' ) . '</strong></p>';
			}

			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:12px">';
			wp_nonce_field( 'tgai_webhook' );
			echo '<input type="hidden" name="action" value="tgai_webhook">';
			echo '<button class="button button-primary" name="do" value="set">' . esc_html__( 'Set webhook', 'tg-ai-assistant' ) . '</button> ';
			echo '<button class="button" name="do" value="delete">' . esc_html__( 'Delete webhook', 'tg-ai-assistant' ) . '</button>';
			echo '<p class="description">' . esc_html( Webhook_Controller::url() ) . '</p>';
			echo '</form>';
		}

		echo '<h2>' . esc_html__( 'Statistics', 'tg-ai-assistant' ) . '</h2><table class="widefat striped" style="max-width:760px"><tbody>';
		$this->status_row( __( 'Subscribers', 'tg-ai-assistant' ), sprintf( '%d (+%d unsubscribed)', $subs['subscribed'], $subs['unsubscribed'] ) );
		$this->status_row( __( 'Broadcast queue', 'tg-ai-assistant' ), sprintf( '%d pending · %d sent · %d failed', $queue['pending'], $queue['sent'], $queue['failed'] ) );
		$this->status_row( __( 'AI', 'tg-ai-assistant' ), Settings::ai_ready() ? Settings::provider() . ' · ' . Settings::active_model() : __( 'off (no key or disabled)', 'tg-ai-assistant' ) );
		$this->status_row( __( 'AI answers (30 days)', 'tg-ai-assistant' ), sprintf( '%d · tokens in/out: %d / %d', $ai['answers'], $ai['tokens_in'], $ai['tokens_out'] ) );
		echo '</tbody></table>';
	}

	private function render_subscribers(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$search = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
		$status = sanitize_key( $_GET['status'] ?? '' );
		$page   = max( 1, absint( $_GET['paged'] ?? 1 ) );
		// phpcs:enable

		$subscribers = new Subscribers();
		$counts      = $subscribers->counts();
		$per_page    = 20;
		$result      = $subscribers->query(
			array(
				'search'   => $search,
				'status'   => $status,
				'per_page' => $per_page,
				'page'     => $page,
			)
		);
		$base        = admin_url( 'admin.php?page=' . self::SLUG . '&tab=subscribers' );

		$filters = array(
			''             => sprintf( __( 'All (%d)', 'tg-ai-assistant' ), array_sum( $counts ) ),
			'subscribed'   => sprintf( __( 'Subscribed (%d)', 'tg-ai-assistant' ), $counts['subscribed'] ),
			'unsubscribed' => sprintf( __( 'Unsubscribed (%d)', 'tg-ai-assistant' ), $counts['unsubscribed'] ),
		);
		$links   = array();
		foreach ( $filters as $key => $label ) {
			$links[] = sprintf(
				'<li><a href="%s"%s>%s</a></li>',
				esc_url( '' === $key ? $base : add_query_arg( 'status', $key, $base ) ),
				$key === $status ? ' class="current" aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '<ul class="subsubsub" style="margin-top:12px">' . implode( ' | ', $links ) . '</ul>'; // phpcs:ignore WordPress.Security.EscapeOutput

		printf(
			'<form method="get" style="float:right;margin:8px 0"><input type="hidden" name="page" value="%s"><input type="hidden" name="tab" value="subscribers"><input type="hidden" name="status" value="%s"><input type="search" name="s" value="%s" placeholder="%s"> <button class="button">%s</button> <a class="button" href="%s">%s</a></form><br class="clear">',
			esc_attr( self::SLUG ),
			esc_attr( $status ),
			esc_attr( $search ),
			esc_attr__( 'Name, @username or ID', 'tg-ai-assistant' ),
			esc_html__( 'Search', 'tg-ai-assistant' ),
			esc_url(
				wp_nonce_url(
					add_query_arg(
						array(
							'action' => 'tgai_export_subscribers',
							'status' => $status,
							's'      => $search,
						),
						admin_url( 'admin-post.php' )
					),
					'tgai_export_subscribers'
				)
			),
			esc_html__( 'Export CSV', 'tg-ai-assistant' )
		);

		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Name', 'tg-ai-assistant' ), __( 'Username', 'tg-ai-assistant' ), __( 'Telegram ID', 'tg-ai-assistant' ), __( 'Language', 'tg-ai-assistant' ), __( 'Status', 'tg-ai-assistant' ), __( 'Joined', 'tg-ai-assistant' ), __( 'Last active', 'tg-ai-assistant' ) ) as $th ) {
			echo '<th>' . esc_html( $th ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		if ( ! $result['rows'] ) {
			echo '<tr><td colspan="7">' . esc_html__( 'No subscribers yet. Users appear here after they press /start in the bot.', 'tg-ai-assistant' ) . '</td></tr>';
		}

		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		foreach ( $result['rows'] as $row ) {
			$username = (string) $row['username'];
			printf(
				'<tr><td>%s%s</td><td>%s</td><td><code>%s</code></td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_html( (string) $row['first_name'] ),
				Settings::is_admin( (int) $row['user_id'] ) ? ' <span class="dashicons dashicons-admin-users" title="' . esc_attr__( 'Bot admin', 'tg-ai-assistant' ) . '"></span>' : '',
				'' !== $username ? '<a href="' . esc_url( 'https://t.me/' . $username ) . '" target="_blank" rel="noopener">@' . esc_html( $username ) . '</a>' : '—',
				esc_html( (string) $row['user_id'] ),
				esc_html( (string) $row['language_code'] ?: '—' ),
				'subscribed' === $row['status']
					? '<span style="color:#008a20">' . esc_html__( 'subscribed', 'tg-ai-assistant' ) . '</span>'
					: '<span style="color:#b32d2e">' . esc_html__( 'unsubscribed', 'tg-ai-assistant' ) . '</span>',
				esc_html( get_date_from_gmt( (string) $row['created_at'], $format ) ),
				esc_html( get_date_from_gmt( (string) $row['last_active_at'], $format ) )
			);
		}
		echo '</tbody></table>';

		$pages = (int) ceil( $result['total'] / $per_page );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo paginate_links( // phpcs:ignore WordPress.Security.EscapeOutput
				array(
					'base'    => add_query_arg( 'paged', '%#%' ),
					'format'  => '',
					'current' => $page,
					'total'   => $pages,
				)
			);
			echo '</div></div>';
		}

		echo '<p class="description">' . esc_html__( '"Unsubscribed" means the user pressed /stop or blocked the bot; they are skipped in broadcasts and come back after /start.', 'tg-ai-assistant' ) . '</p>';
	}

	/**
	 * The menu editor itself is built by assets/menu-editor.js from the JSON in #tgai-menu-data.
	 */
	public function assets( string $hook ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'toplevel_page_' . self::SLUG !== $hook || 'menu' !== sanitize_key( $_GET['tab'] ?? '' ) ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_style( 'tgai-menu-editor', TGAI_URL . 'assets/menu-editor.css', array(), TGAI_VERSION );
		wp_enqueue_script( 'tgai-menu-editor', TGAI_URL . 'assets/menu-editor.js', array(), TGAI_VERSION, true );
		wp_localize_script(
			'tgai-menu-editor',
			'tgaiMenu',
			array(
				'items'    => Menu::items(),
				'files'    => self::attachment_info( Menu::items() ),
				'maxDepth' => Menu::MAX_DEPTH,
				'i18n'     => array(
					'label'        => __( 'Button text', 'tg-ai-assistant' ),
					'command'      => __( 'Command (optional)', 'tg-ai-assistant' ),
					'type'         => __( 'Action', 'tg-ai-assistant' ),
					'text'         => __( 'Send text', 'tg-ai-assistant' ),
					'url'          => __( 'Send link', 'tg-ai-assistant' ),
					'files'        => __( 'Send files', 'tg-ai-assistant' ),
					'submenu'      => __( 'Submenu', 'tg-ai-assistant' ),
					'message'      => __( 'Message', 'tg-ai-assistant' ),
					'messageHint'  => array(
						'text'    => __( 'What the bot replies. <b>bold</b>, <i>italic</i> and <a href="…">links</a> are allowed.', 'tg-ai-assistant' ),
						'url'     => __( 'Optional text above the link button.', 'tg-ai-assistant' ),
						'files'   => __( 'Optional text sent before the files.', 'tg-ai-assistant' ),
						'submenu' => __( 'Optional text shown when the submenu opens. Empty: "📂 Button text".', 'tg-ai-assistant' ),
					),
					'link'         => __( 'Link', 'tg-ai-assistant' ),
					'caption'      => __( 'Caption', 'tg-ai-assistant' ),
					'addFiles'     => __( 'Add files', 'tg-ai-assistant' ),
					'chooseFiles'  => __( 'Files for the button', 'tg-ai-assistant' ),
					'addItem'      => __( '+ Add button', 'tg-ai-assistant' ),
					'addChild'     => __( '+ Add button to this submenu', 'tg-ai-assistant' ),
					'remove'       => __( 'Delete', 'tg-ai-assistant' ),
					'confirmRemove' => __( 'Delete this button and everything inside it?', 'tg-ai-assistant' ),
					'up'           => __( 'Move up', 'tg-ai-assistant' ),
					'down'         => __( 'Move down', 'tg-ai-assistant' ),
					'removeFile'   => __( 'Remove file', 'tg-ai-assistant' ),
					'untitled'     => __( '(no text)', 'tg-ai-assistant' ),
					'empty'        => __( 'No buttons yet.', 'tg-ai-assistant' ),
					'maxDepth'     => __( 'Maximum depth reached: a button here cannot open another submenu.', 'tg-ai-assistant' ),
				),
			)
		);
	}

	/**
	 * File names and icons for the files already chosen in the menu.
	 *
	 * @param array<int,array<string,mixed>> $items
	 * @return array<int,array<string,string>>
	 */
	private static function attachment_info( array $items ): array {
		$info = array();
		foreach ( Menu::flat( $items ) as $item ) {
			foreach ( $item['files'] as $file ) {
				$id = (int) $file['id'];
				if ( isset( $info[ $id ] ) ) {
					continue;
				}
				$path        = (string) get_attached_file( $id );
				$info[ $id ] = array(
					'title'    => get_the_title( $id ) ?: __( '(missing file)', 'tg-ai-assistant' ),
					'filename' => '' !== $path ? wp_basename( $path ) : '',
					'size'     => '' !== $path && is_readable( $path ) ? size_format( (int) filesize( $path ) ) : '',
					'icon'     => (string) ( wp_attachment_is_image( $id ) ? wp_get_attachment_image_url( $id, 'thumbnail' ) : wp_mime_type_icon( $id ) ),
				);
			}
		}
		return $info;
	}

	private function render_menu(): void {
		$s    = Settings::all();
		$name = 'tgai_menu_settings';

		echo '<p class="description" style="margin-top:12px;max-width:820px">' . esc_html__( 'Buttons under the message field. A submenu opens its own buttons with a "Back" button; up to 3 levels. A command (e.g. catalogs → /catalogs) opens the button from the Telegram "Menu" list.', 'tg-ai-assistant' ) . '</p>';

		printf( '<form method="post" action="%s" id="tgai-menu-form">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="tgai_save_menu">';
		wp_nonce_field( 'tgai_save_menu' );
		echo '<input type="hidden" name="menu_json" id="tgai-menu-json" value="">';
		echo '<div id="tgai-menu-editor"><p>' . esc_html__( 'Loading the editor…', 'tg-ai-assistant' ) . '</p></div>';

		echo '<h2>' . esc_html__( 'Service buttons', 'tg-ai-assistant' ) . '</h2><table class="form-table" role="presentation">';
		$phrases = array(
			'menu_back'        => __( '"Back" button', 'tg-ai-assistant' ),
			'menu_home'        => __( 'Text when returning to the main menu', 'tg-ai-assistant' ),
			'broadcast_button' => __( 'Admin "Broadcast" button', 'tg-ai-assistant' ),
		);
		foreach ( $phrases as $key => $label ) {
			$this->row(
				$label,
				sprintf(
					'<input type="text" class="regular-text" name="%s[%s]" value="%s" placeholder="%s">',
					esc_attr( $name ),
					esc_attr( $key ),
					esc_attr( (string) $s[ $key ] ),
					esc_attr( Settings::default_text( $key ) )
				),
				'broadcast_button' === $key ? __( 'Shown only to bot admins, in the main menu. Works like /broadcast.', 'tg-ai-assistant' ) : ''
			);
		}

		$this->row(
			__( 'Commands in the Telegram "Menu"', 'tg-ai-assistant' ),
			sprintf( '<textarea class="large-text code" rows="5" name="%s[base_commands]">%s</textarea>', esc_attr( $name ), esc_textarea( (string) $s['base_commands'] ) )
				. '<p><label><input type="checkbox" name="sync_commands" value="1" checked> ' . esc_html__( 'Send the commands to Telegram on save', 'tg-ai-assistant' ) . '</label></p>',
			__( 'One per line: command - description. Commands of the buttons above are added automatically. This replaces the list set in @BotFather.', 'tg-ai-assistant' )
		);
		echo '</table>';

		submit_button( __( 'Save menu', 'tg-ai-assistant' ) );
		echo '</form>';
	}

	public function handle_save_menu(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'tg-ai-assistant' ) );
		}
		check_admin_referer( 'tgai_save_menu' );

		$tree   = json_decode( wp_unslash( (string) ( $_POST['menu_json'] ?? '' ) ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by Menu::save().
		$errors = is_array( $tree ) ? Menu::save( $tree ) : array( __( 'The menu was not saved: the editor sent no data.', 'tg-ai-assistant' ) );

		$input    = (array) wp_unslash( $_POST['tgai_menu_settings'] ?? array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$settings = Settings::all();
		foreach ( array( 'menu_back', 'menu_home', 'broadcast_button' ) as $key ) {
			$settings[ $key ] = sanitize_text_field( (string) ( $input[ $key ] ?? '' ) );
		}
		$settings['base_commands'] = sanitize_textarea_field( (string) ( $input['base_commands'] ?? '' ) );

		self::$partial_save = true;
		update_option( Settings::OPTION, $settings );
		self::$partial_save = false;

		$messages = array( __( 'Menu saved.', 'tg-ai-assistant' ) );
		if ( ! empty( $_POST['sync_commands'] ) && Settings::bot_token() ) {
			$synced     = ( new Menu() )->sync_commands();
			$messages[] = is_wp_error( $synced )
				/* translators: %s: error */
				? sprintf( __( 'Telegram did not accept the commands: %s', 'tg-ai-assistant' ), $synced->get_error_message() )
				: __( 'Commands updated in Telegram.', 'tg-ai-assistant' );
		}

		$this->set_notice( $errors ? 'warning' : 'success', implode( ' ', array_merge( $messages, $errors ) ) );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&tab=menu' ) );
		exit;
	}

	private function render_tickets(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$status = sanitize_key( $_GET['status'] ?? '' );
		$page   = max( 1, absint( $_GET['paged'] ?? 1 ) );
		// phpcs:enable

		$tickets = new Tickets();
		$counts  = $tickets->counts();
		$result  = $tickets->query( $status, 20, $page );
		$base    = admin_url( 'admin.php?page=' . self::SLUG . '&tab=tickets' );
		$labels  = array(
			'waiting' => __( 'Waiting', 'tg-ai-assistant' ),
			'active'  => __( 'Active', 'tg-ai-assistant' ),
			'closed'  => __( 'Closed', 'tg-ai-assistant' ),
		);

		$links = array( sprintf( '<li><a href="%s"%s>%s (%d)</a></li>', esc_url( $base ), '' === $status ? ' class="current"' : '', esc_html__( 'All', 'tg-ai-assistant' ), array_sum( $counts ) ) );
		foreach ( $labels as $key => $label ) {
			$links[] = sprintf( '<li><a href="%s"%s>%s (%d)</a></li>', esc_url( add_query_arg( 'status', $key, $base ) ), $key === $status ? ' class="current"' : '', esc_html( $label ), $counts[ $key ] );
		}
		echo '<ul class="subsubsub" style="margin-top:12px">' . implode( ' | ', $links ) . '</ul><br class="clear">'; // phpcs:ignore WordPress.Security.EscapeOutput

		if ( ! Settings::handoff_ready() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Live chat is off: set a managers group or manager IDs on the Settings tab.', 'tg-ai-assistant' ) . '</p></div>';
		}

		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( '#', __( 'Client', 'tg-ai-assistant' ), __( 'Question', 'tg-ai-assistant' ), __( 'Status', 'tg-ai-assistant' ), __( 'Manager', 'tg-ai-assistant' ), __( 'Created', 'tg-ai-assistant' ), __( 'Taken', 'tg-ai-assistant' ), __( 'Closed', 'tg-ai-assistant' ) ) as $th ) {
			echo '<th>' . esc_html( $th ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		if ( ! $result['rows'] ) {
			echo '<tr><td colspan="8">' . esc_html__( 'No conversations with managers yet.', 'tg-ai-assistant' ) . '</td></tr>';
		}

		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$date   = static fn( $value ): string => $value ? get_date_from_gmt( (string) $value, $format ) : '—';
		foreach ( $result['rows'] as $row ) {
			printf(
				'<tr><td>%d</td><td>%s</td><td style="max-width:420px">%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				(int) $row['id'],
				esc_html( (string) $row['user_name'] ),
				esc_html( wp_trim_words( (string) $row['question'], 30 ) ),
				esc_html( $labels[ $row['status'] ] ?? (string) $row['status'] ),
				esc_html( (string) $row['manager_name'] ?: '—' ),
				esc_html( $date( $row['created_at'] ) ),
				esc_html( $date( $row['taken_at'] ) ),
				esc_html( $date( $row['closed_at'] ) )
			);
		}
		echo '</tbody></table>';

		$pages = (int) ceil( $result['total'] / 20 );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $page, 'total' => $pages ) ) . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}

	public function handle_export(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'tg-ai-assistant' ) );
		}
		check_admin_referer( 'tgai_export_subscribers' );

		$result = ( new Subscribers() )->query(
			array(
				'search'   => sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ),
				'status'   => sanitize_key( $_GET['status'] ?? '' ),
				'per_page' => 0,
			)
		);

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=tgai-subscribers-' . gmdate( 'Y-m-d' ) . '.csv' );

		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // UTF-8 BOM so Excel shows Cyrillic correctly.
		fputcsv( $out, array( 'user_id', 'chat_id', 'first_name', 'username', 'language', 'status', 'created_at_utc', 'last_active_at_utc' ) );
		foreach ( $result['rows'] as $row ) {
			// Prefix values that spreadsheets would treat as formulas.
			$row = array_map( static fn( $v ) => ! is_numeric( $v ) && preg_match( '/^[=+\-@]/', (string) $v ) ? "'" . $v : $v, $row );
			fputcsv( $out, array_values( $row ) );
		}
		fclose( $out );
		exit;
	}

	public function handle_webhook_action(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'tg-ai-assistant' ) );
		}
		check_admin_referer( 'tgai_webhook' );

		$telegram = new Telegram_Client();
		$do       = sanitize_key( $_POST['do'] ?? '' );
		$result   = 'delete' === $do
			? $telegram->delete_webhook()
			: $telegram->set_webhook( Webhook_Controller::url(), Settings::webhook_secret() );

		$this->set_notice(
			is_wp_error( $result ) ? 'error' : 'success',
			is_wp_error( $result ) ? $result->get_error_message() : __( 'Done.', 'tg-ai-assistant' )
		);

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&tab=status' ) );
		exit;
	}

	public function handle_broadcast(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'tg-ai-assistant' ) );
		}
		check_admin_referer( 'tgai_broadcast' );

		$message = trim( sanitize_textarea_field( wp_unslash( $_POST['message'] ?? '' ) ) );
		if ( '' === $message ) {
			$this->set_notice( 'error', __( 'The message is empty.', 'tg-ai-assistant' ) );
		} else {
			$count = ( new Broadcast_Queue() )->enqueue_text( $message );
			/* translators: %d: subscribers count */
			$this->set_notice( 'success', sprintf( __( 'Queued for %d subscribers.', 'tg-ai-assistant' ), $count ) );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&tab=broadcast' ) );
		exit;
	}

	// ----- Small render helpers -----

	private function row( string $label, string $field_html, string $description = '' ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>';
		echo $field_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		if ( '' !== $description ) {
			echo '<p class="description">' . esc_html( $description ) . '</p>';
		}
		echo '</td></tr>';
	}

	private function secret_row( string $key, string $label, string $constant, string $description ): void {
		if ( defined( $constant ) ) {
			/* translators: %s: constant name */
			$this->row( $label, '<code>' . esc_html( sprintf( __( 'Set in wp-config.php (%s)', 'tg-ai-assistant' ), $constant ) ) . '</code>' );
			return;
		}

		$saved = '' !== (string) Settings::get( $key );
		$this->row(
			$label,
			sprintf(
				'<input type="password" class="regular-text" autocomplete="new-password" name="%s[%s]" value="" placeholder="%s">',
				esc_attr( Settings::OPTION ),
				esc_attr( $key ),
				esc_attr( $saved ? __( '•••••••• saved — leave empty to keep', 'tg-ai-assistant' ) : '' )
			),
			/* translators: %s: constant name */
			$description . ' ' . sprintf( __( 'Safer: define %s in wp-config.php.', 'tg-ai-assistant' ), $constant )
		);
	}

	private function checkbox( string $key, bool $checked, string $label ): string {
		return sprintf(
			'<label><input type="checkbox" name="%s[%s]" value="1" %s> %s</label>',
			esc_attr( Settings::OPTION ),
			esc_attr( $key ),
			checked( $checked, true, false ),
			esc_html( $label )
		);
	}

	private function number( string $key, int $value, string $label ): string {
		return sprintf(
			'<p><input type="number" class="small-text" name="%s[%s]" value="%d"> %s</p>',
			esc_attr( Settings::OPTION ),
			esc_attr( $key ),
			$value,
			esc_html( $label )
		);
	}

	private function status_row( string $label, string $value ): void {
		echo '<tr><td style="width:220px"><strong>' . esc_html( $label ) . '</strong></td><td>' . esc_html( $value ) . '</td></tr>';
	}

	private function set_notice( string $type, string $message ): void {
		set_transient( self::NOTICE . get_current_user_id(), array( $type, $message ), MINUTE_IN_SECONDS );
	}

	private function print_notice(): void {
		$notice = get_transient( self::NOTICE . get_current_user_id() );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_transient( self::NOTICE . get_current_user_id() );
		printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $notice[0] ), esc_html( $notice[1] ) );
	}
}
