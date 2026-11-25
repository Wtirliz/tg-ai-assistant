<?php
/**
 * WP-CLI commands.
 *
 * ## EXAMPLES
 *
 *     wp tgai poll              # run the bot locally without a public URL
 *     wp tgai webhook set       # switch to webhook mode (production)
 *     wp tgai queue run         # deliver pending broadcasts now
 *     wp tgai ask "Do you build online stores?"
 *
 * @package TgAi
 */

namespace TgAi;

use WP_CLI;

defined( 'ABSPATH' ) || exit;

class Cli {

	/**
	 * Runs the bot with long polling. Handy for local development: Telegram cannot reach
	 * a local site, but the site can ask Telegram for new messages.
	 *
	 * Removes the webhook first, because Telegram does not allow both at the same time.
	 *
	 * ## OPTIONS
	 *
	 * [--once]
	 * : Process one batch of updates and exit.
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function poll( array $args, array $assoc_args ): void {
		$telegram = new Telegram_Client();
		if ( ! $telegram->has_token() ) {
			WP_CLI::error( 'Set the bot token first (Telegram AI → Settings or TGAI_BOT_TOKEN in wp-config.php).' );
		}

		$me = $telegram->get_me();
		if ( is_wp_error( $me ) ) {
			WP_CLI::error( $me->get_error_message() );
		}

		$telegram->delete_webhook();
		WP_CLI::log( sprintf( 'Polling as @%s. Press Ctrl+C to stop.', $me['username'] ?? '?' ) );

		$handler = new Update_Handler( $telegram );
		$queue   = new Broadcast_Queue( $telegram );
		$handoff = new Handoff( $telegram );
		$offset  = 0;

		do {
			$updates = $telegram->get_updates( $offset );

			if ( is_wp_error( $updates ) ) {
				WP_CLI::warning( $updates->get_error_message() );
				sleep( 3 );
				continue;
			}

			foreach ( (array) $updates as $update ) {
				$offset = (int) $update['update_id'] + 1;
				$text   = (string) ( $update['message']['text'] ?? $update['callback_query']['data'] ?? '[' . implode( ',', array_keys( $update ) ) . ']' );
				$who    = $update['message']['from']['first_name'] ?? $update['callback_query']['from']['first_name'] ?? 'update';
				WP_CLI::log( sprintf( '← %s: %s', $who, mb_substr( $text, 0, 80 ) ) );

				try {
					$handler->handle( $update );
				} catch ( \Throwable $e ) {
					WP_CLI::warning( $e->getMessage() );
				}
			}

			// WP-Cron does not run on its own in a CLI loop: deliver broadcasts and check manager chats here.
			$handoff->maintenance();
			$stats = $queue->process();
			if ( $stats['sent'] || $stats['failed'] ) {
				WP_CLI::log( sprintf( '→ queue: %d sent, %d failed', $stats['sent'], $stats['failed'] ) );
			}
		} while ( empty( $assoc_args['once'] ) );
	}

	/**
	 * Manages the webhook.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : set, delete or info
	 *
	 * @subcommand webhook
	 *
	 * @param array<int,string> $args
	 */
	public function webhook( array $args ): void {
		$telegram = new Telegram_Client();

		switch ( $args[0] ?? 'info' ) {
			case 'set':
				$url    = Webhook_Controller::url();
				$result = $telegram->set_webhook( $url, Settings::webhook_secret() );
				is_wp_error( $result ) ? WP_CLI::error( $result->get_error_message() ) : WP_CLI::success( "Webhook set: {$url}" );
				break;

			case 'delete':
				$result = $telegram->delete_webhook();
				is_wp_error( $result ) ? WP_CLI::error( $result->get_error_message() ) : WP_CLI::success( 'Webhook deleted.' );
				break;

			default:
				$result = $telegram->webhook_info();
				if ( is_wp_error( $result ) ) {
					WP_CLI::error( $result->get_error_message() );
				}
				WP_CLI::print_value( $result, array( 'format' => 'json' ) );
		}
	}

	/**
	 * Delivers pending broadcasts.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : run or status
	 *
	 * @param array<int,string> $args
	 */
	public function queue( array $args ): void {
		$queue = new Broadcast_Queue();

		if ( 'run' === ( $args[0] ?? '' ) ) {
			$stats = $queue->process();
			WP_CLI::success( sprintf( '%d sent, %d failed, %d postponed.', $stats['sent'], $stats['failed'], $stats['retry'] ) );
			return;
		}

		$counts = $queue->counts();
		WP_CLI::log( sprintf( 'pending: %d, sent: %d, failed: %d', $counts['pending'], $counts['sent'], $counts['failed'] ) );
	}

	/**
	 * Asks the AI assistant a question from the terminal: shows the found pages and the answer.
	 * Useful to tune the system prompt without Telegram.
	 *
	 * ## OPTIONS
	 *
	 * <question>
	 * : The question.
	 *
	 * @param array<int,string> $args
	 */
	public function ask( array $args ): void {
		$question = (string) ( $args[0] ?? '' );
		$docs     = ( new Knowledge_Base() )->search( $question );

		WP_CLI::log( 'Keywords: ' . implode( ', ', Knowledge_Base::keywords( $question ) ) );
		foreach ( $docs as $doc ) {
			WP_CLI::log( "  • {$doc['title']} ({$doc['url']})" );
		}

		if ( ! Settings::ai_ready() ) {
			WP_CLI::error( 'AI is disabled or the API key of the selected provider is not set.' );
		}

		WP_CLI::log( sprintf( 'Provider: %s, model: %s', Settings::provider(), Settings::active_model() ) );

		WP_CLI::log( '' );
		WP_CLI::log( ( new Assistant() )->answer( 0, $question ) );
	}
}
