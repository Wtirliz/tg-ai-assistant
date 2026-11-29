<?php
use TgAi\Subscribers;

class SubscribersTest extends WP_UnitTestCase {

	private Subscribers $subs;

	public function set_up() {
		parent::set_up();
		$this->subs = new Subscribers();
	}

	public function test_touch_creates_subscribed_user() {
		$this->subs->touch( array( 'id' => 101, 'first_name' => 'Ivan', 'last_name' => 'Petrenko', 'username' => 'ivan' ), 5001 );

		$this->assertSame( array( 5001 ), $this->subs->active_chat_ids() );
		$this->assertSame( 1, $this->subs->counts()['subscribed'] );
	}

	public function test_touch_updates_instead_of_duplicating() {
		$this->subs->touch( array( 'id' => 102, 'first_name' => 'A' ), 5002 );
		$this->subs->touch( array( 'id' => 102, 'first_name' => 'B' ), 5002 );

		$this->assertSame( 1, $this->subs->counts()['subscribed'] );
	}

	public function test_touch_ignores_invalid_user() {
		$this->subs->touch( array( 'first_name' => 'No id' ), 5003 );
		$this->assertSame( array(), $this->subs->active_chat_ids() );
	}

	public function test_unsubscribe_chat_removes_from_broadcast_list() {
		$this->subs->touch( array( 'id' => 103 ), 5004 );
		$this->subs->touch( array( 'id' => 104 ), 5005 );
		$this->subs->unsubscribe_chat( 5004 );

		$this->assertSame( array( 5005 ), $this->subs->active_chat_ids() );
		$this->assertSame( array( 'subscribed' => 1, 'unsubscribed' => 1 ), $this->subs->counts() );
	}

	public function test_data_does_not_leak_between_tests() {
		$this->assertSame( array( 'subscribed' => 0, 'unsubscribed' => 0 ), $this->subs->counts() );
	}
}
