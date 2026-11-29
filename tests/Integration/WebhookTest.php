<?php
use TgAi\{Settings, Subscribers, Webhook_Controller};

class WebhookTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		do_action( 'rest_api_init' );
	}

	private function request( array $body, ?string $secret ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/' . Webhook_Controller::NAMESPACE . Webhook_Controller::ROUTE );
		$request->set_header( 'content-type', 'application/json' );
		if ( null !== $secret ) {
			$request->set_header( 'X-Telegram-Bot-Api-Secret-Token', $secret );
		}
		$request->set_body( wp_json_encode( $body ) );
		return rest_get_server()->dispatch( $request );
	}

	private function kicked_update( int $update_id, int $user_id ): array {
		return array(
			'update_id'      => $update_id,
			'my_chat_member' => array(
				'chat'            => array( 'id' => $user_id, 'type' => 'private' ),
				'from'            => array( 'id' => $user_id ),
				'new_chat_member' => array( 'status' => 'kicked' ),
			),
		);
	}

	public function test_route_is_registered_for_post_only() {
		$routes = rest_get_server()->get_routes();
		$route  = '/' . Webhook_Controller::NAMESPACE . Webhook_Controller::ROUTE;
		$this->assertArrayHasKey( $route, $routes );
		$this->assertSame( array( 'POST' => true ), $routes[ $route ][0]['methods'] );
	}

	public function test_rejects_request_without_secret() {
		$this->assertSame( 401, $this->request( array( 'update_id' => 1 ), null )->get_status() );
	}

	public function test_rejects_wrong_secret() {
		$this->assertSame( 401, $this->request( array( 'update_id' => 2 ), 'wrong' )->get_status() );
	}

	public function test_accepts_valid_secret() {
		$response = $this->request( array( 'update_id' => 3 ), Settings::webhook_secret() );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'ok' => true ), $response->get_data() );
	}

	public function test_blocking_the_bot_unsubscribes_user() {
		( new Subscribers() )->touch( array( 'id' => 201 ), 201 );

		$response = $this->request( $this->kicked_update( 4, 201 ), Settings::webhook_secret() );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), ( new Subscribers() )->active_chat_ids() );
	}

	public function test_duplicate_update_is_processed_once() {
		$subs = new Subscribers();
		$subs->touch( array( 'id' => 202 ), 202 );

		$this->request( $this->kicked_update( 5, 202 ), Settings::webhook_secret() );
		$subs->set_status( 202, 'subscribed' ); // The user came back; Telegram re-sends the old update.
		$this->request( $this->kicked_update( 5, 202 ), Settings::webhook_secret() );

		$this->assertSame( array( 202 ), $subs->active_chat_ids() );
	}
}
