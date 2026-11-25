<?php
/**
 * REST endpoint for Telegram webhooks: POST /wp-json/tgai/v1/webhook
 *
 * @package TgAi
 */

namespace TgAi;

use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

class Webhook_Controller {

	public const NAMESPACE = 'tgai/v1';
	public const ROUTE     = '/webhook';

	public static function url(): string {
		return rest_url( self::NAMESPACE . self::ROUTE );
	}

	public function register(): void {
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => array( $this, 'verify_secret' ),
			)
		);
	}

	/**
	 * Telegram sends the secret from setWebhook in this header. Without it anyone could
	 * post fake updates to the endpoint and spend the AI budget.
	 */
	public function verify_secret( WP_REST_Request $request ): bool {
		$expected = Settings::webhook_secret();
		$received = (string) $request->get_header( 'x_telegram_bot_api_secret_token' );

		return '' !== $expected && hash_equals( $expected, $received );
	}

	public function handle( WP_REST_Request $request ): WP_REST_Response {
		$update = $request->get_json_params();

		if ( is_array( $update ) && $update ) {
			try {
				( new Update_Handler() )->handle( $update );
			} catch ( \Throwable $e ) {
				// Always answer 200, otherwise Telegram keeps re-sending the broken update.
				Logger::log( 'webhook_exception', array( 'error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine() ) );
			}
		}

		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}
}
