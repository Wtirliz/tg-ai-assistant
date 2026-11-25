<?php
/**
 * Tiny logger: writes to the PHP error log (wp-content/debug.log) when WP_DEBUG is on.
 *
 * @package TgAi
 */

namespace TgAi;

defined( 'ABSPATH' ) || exit;

final class Logger {

	/**
	 * @param array<string,mixed> $context
	 */
	public static function log( string $event, array $context = array() ): void {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return;
		}

		$line = '[tg-ai-assistant] ' . $event;
		if ( $context ) {
			$line .= ' ' . wp_json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}

		// Never leak secrets into logs.
		foreach ( array( Settings::bot_token(), Settings::anthropic_key(), Settings::openai_key() ) as $secret ) {
			if ( '' !== $secret ) {
				$line = str_replace( $secret, '***', $line );
			}
		}

		error_log( $line ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}
