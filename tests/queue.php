<?php
// Included from run.php. Tests Broadcast_Queue::process() against an in-memory fake $wpdb and a scripted Telegram client.

use TgAi\{Broadcast_Queue, Subscribers, Telegram_Client};

class FakeWpdb {
	public string $prefix = 'wp_';
	public array $rows = array();
	public function prepare( $q, ...$a ) { return array( $q, $a ); }
	public function get_results( $q ) { // pending rows with available_at <= now, limit
		[$sql, $args] = $q;
		if ( str_contains( $sql, 'broadcast_id = %s' ) ) { return array_values( array_filter( $this->rows, fn( $r ) => ( $r['broadcast_id'] ?? '' ) === $args[0] && 'sent' === $r['status'] && $r['message_id'] > 0 ) ); }
		if ( str_contains( $sql, "status = 'sent'" ) ) { return $this->sent_for_post( $args[0] ); }
		$now = $args[0]; $limit = $args[1];
		$out = array_filter( $this->rows, fn( $r ) => 'pending' === $r['status'] && $r['available_at'] <= $now );
		return array_slice( array_values( $out ), 0, $limit );
	}
	public function update( $t, $data, $where ) { $this->rows[ $where['id'] ] = array_merge( $this->rows[ $where['id'] ], $data ); }
	public function insert( $t, $data ) { $id = count( $this->rows ) ? max( array_keys( $this->rows ) ) + 1 : 1; $this->rows[ $id ] = array( 'id' => $id, 'message_id' => 0 ) + $data; }
	public function query( $q ) { // resend step 1: cancel pending sends of a post
		[$sql, $args] = $q; $n = 0;
		if ( str_contains( $sql, 'broadcast_id = %s' ) ) {
			foreach ( $this->rows as &$r ) { if ( ( $r['broadcast_id'] ?? '' ) === $args[0] && 'pending' === $r['status'] ) { $r['status'] = 'cancelled'; $n++; } }
			return $n;
		}
		foreach ( $this->rows as &$r ) {
			if ( ( $r['post_id'] ?? 0 ) === $args[0] && 'pending' === $r['status'] && 0 === $r['message_id'] && ! str_contains( $r['payload'], '"delete"' ) ) { $r['status'] = 'cancelled'; $n++; }
		}
		return $n;
	}
	public function sent_for_post( $post_id ) { return array_values( array_filter( $this->rows, fn( $r ) => ( $r['post_id'] ?? 0 ) === $post_id && 'sent' === $r['status'] && $r['message_id'] > 0 ) ); }
}
$GLOBALS['wpdb'] = new FakeWpdb();
function current_time() { return gmdate( 'Y-m-d H:i:s' ); }

class ScriptedTg extends Telegram_Client {
	public array $script; // chat_id => WP_Error|ok
	public function __construct( $s ) { $this->script = $s; }
	public array $deleted = array();
	public array $messages = array();
	public function send_message( int $chat_id, string $text, array $extra = array() ) {
		$this->messages[] = array( $chat_id, $text, $extra['parse_mode'] ?? '' );
		if ( '' !== ( $extra['parse_mode'] ?? '' ) && isset( $this->script[ "html$chat_id" ] ) ) { return $this->script[ "html$chat_id" ]; }
		return $this->script[ $chat_id ] ?? array( 'message_id' => 500 + $chat_id );
	}
	public array $photos = array();
	public function send_photo( int $chat_id, string $photo, string $caption, string $parse_mode = '' ) {
		$this->photos[] = array( $chat_id, $photo, $parse_mode );
		if ( isset( $this->script[ "photo$chat_id" ] ) ) { return $this->script[ "photo$chat_id" ]; }
		return array( 'message_id' => 900 + $chat_id, 'photo' => array( array( 'file_id' => 'small' ), array( 'file_id' => 'FILE_ID_LARGE' ) ) );
	}
	public function delete_message( int $chat_id, int $message_id ) { $this->deleted[] = array( $chat_id, $message_id ); return $this->script[ "del$chat_id" ] ?? true; }
	public array $requests = array();
	public function request( string $method, array $params = array(), int $timeout = 15 ) { $this->requests[] = array( $method, $params ); return $this->script[ $method . ( $params['chat_id'] ?? '' ) ] ?? array( 'message_id' => 100 + (int) ( $params['chat_id'] ?? 0 ) ); }
}
class SubsSpy extends Subscribers {
	public array $unsub = array();
	public array $active = array();
	public function __construct() {}
	public function active_chat_ids(): array { return $this->active; }
	public function unsubscribe_chat( int $c ): void { $this->unsub[] = $c; }
}

$past = gmdate( 'Y-m-d H:i:s', time() - 10 );
foreach ( array( 1, 2, 3, 4 ) as $i ) {
	$GLOBALS['wpdb']->rows[ $i ] = array( 'id' => $i, 'chat_id' => 100 + $i, 'payload' => '{"type":"text","text":"hi"}', 'status' => 'pending', 'attempts' => 0, 'available_at' => $past );
}

$tg = new ScriptedTg(
	array(
		102 => new WP_Error( 'x', 'Forbidden: bot was blocked by the user', array( 'error_code' => 403 ) ),
		103 => new WP_Error( 'x', 'Bad Gateway', array( 'error_code' => 502 ) ),
		104 => new WP_Error( 'x', 'Too Many Requests', array( 'error_code' => 429, 'retry_after' => 30 ) ),
	)
);
$subs  = new SubsSpy();
$queue = new Broadcast_Queue( $tg, $subs );
$stats = $queue->process();
$r     = $GLOBALS['wpdb']->rows;

echo "\nBroadcast queue\n";
check( 'ok row sent', 'sent' === $r[1]['status'] );
check( '403 → failed + unsubscribed', 'failed' === $r[2]['status'] && array( 102 ) === $subs->unsub );
check( '502 → pending, attempt 1, postponed ~60s', 'pending' === $r[3]['status'] && 1 === $r[3]['attempts'] && $r[3]['available_at'] > gmdate( 'Y-m-d H:i:s', time() + 50 ) );
check( '429 → pending, attempts unchanged, postponed 30s', 'pending' === $r[4]['status'] && 0 === $r[4]['attempts'] && $r[4]['available_at'] > gmdate( 'Y-m-d H:i:s', time() + 25 ) );
check( 'stats', array( 'sent' => 1, 'failed' => 1, 'retry' => 2 ) === $stats );
check( 'lock released', false === get_transient( 'tgai_queue_lock' ) );

// Third failure of the 502 row → failed.
$GLOBALS['wpdb']->rows[3]['attempts']     = 2;
$GLOBALS['wpdb']->rows[3]['available_at'] = $past;
$GLOBALS['wpdb']->rows[4]['status']       = 'sent';
$queue->process();
check( 'max attempts → failed', 'failed' === $GLOBALS['wpdb']->rows[3]['status'] && 3 === $GLOBALS['wpdb']->rows[3]['attempts'] );

check( 'sent row stores telegram message_id', 601 === $r[1]['message_id'] );

// ----- Re-sending a post -----
echo "\nRe-send post\n";
$GLOBALS['wpdb']->rows = array();
delete_transient( 'tgai_queue_lock' );
$tg2   = new ScriptedTg( array( 'del202' => new WP_Error( 'x', 'Bad Request: message can\'t be deleted', array( 'error_code' => 400 ) ) ) );
$subs2 = new SubsSpy();
$subs2->active = array( 201, 202 );
$q2    = new Broadcast_Queue( $tg2, $subs2 );

$first = $q2->resend_post( 7, 'v1' );
check( 'first send: queued 2, nothing deleted', 2 === $first['queued'] && 0 === $first['deleted'] );
$q2->process();
check( 'first send delivered with message ids', array( 701, 702 ) === array_column( $GLOBALS['wpdb']->sent_for_post( 7 ), 'message_id' ) );

$subs2->active = array( 201, 202, 203 ); // a new subscriber joined
$second = $q2->resend_post( 7, 'v2' );
check( 'resend: 2 old messages scheduled for deletion, 3 new queued', 2 === $second['deleted'] && 3 === $second['queued'] );
$q2->process();
check( 'resend: deleteMessage called for old ids', array( array( 201, 701 ), array( 202, 702 ) ) === $tg2->deleted );
$rows = array_values( $GLOBALS['wpdb']->rows );
check( 'resend: old deliveries marked replaced', 2 === count( array_filter( $rows, fn( $x ) => 'replaced' === $x['status'] ) ) );
check( 'resend: delete older than 48h (400) fails without retry', 1 === count( array_filter( $rows, fn( $x ) => 'failed' === $x['status'] && str_contains( $x['payload'], 'delete' ) && 1 === $x['attempts'] ) ) );
check( 'resend: deletes run before new sends', array_search( 'delete', array_map( fn( $x ) => json_decode( $x['payload'], true )['type'], $rows ), true ) < array_search( 'v2', array_map( fn( $x ) => json_decode( $x['payload'], true )['text'] ?? '', $rows ), true ) );
check( 'resend: 3 new messages sent', 3 === count( $GLOBALS['wpdb']->sent_for_post( 7 ) ) );

$third = $q2->resend_post( 7, 'v3' );
check( 'third send deletes only the latest 3, not already replaced ones', 3 === $third['deleted'] );

// Pending (not yet delivered) messages are cancelled, not deleted.
$GLOBALS['wpdb']->rows = array();
$q2->resend_post( 9, 'a' );
$r9 = $q2->resend_post( 9, 'b' );
check( 'resend before delivery: pending cancelled, nothing to delete', 3 === $r9['cancelled'] && 0 === $r9['deleted'] );

// ----- Posts with an image -----
echo "\nPhoto posts\n";
$GLOBALS['wpdb']->rows = array();
delete_transient( 'tgai_queue_lock' );
$img = tempnam( sys_get_temp_dir(), 'tgai' ) . '.jpg';
file_put_contents( $img, 'fake-jpeg' );
$tg3   = new ScriptedTg( array( 'photo303' => new WP_Error( 'x', 'Bad Request: IMAGE_PROCESS_FAILED', array( 'error_code' => 400 ) ) ) );
$subs3 = new SubsSpy();
$subs3->active = array( 301, 302, 303 );
$q3 = new Broadcast_Queue( $tg3, $subs3 );
$q3->resend_post( 11, 'caption text', $img );
$q3->process();
check( 'photo: first subscriber gets an upload of the local file, as HTML', array( 301, $img, 'HTML' ) === $tg3->photos[0] );
check( 'photo: next subscribers reuse the cached file_id', array( 302, 'FILE_ID_LARGE', 'HTML' ) === $tg3->photos[1] );
check( 'photo: 400 on photo falls back to text, row is sent', 'sent' === array_values( array_filter( $GLOBALS['wpdb']->rows, fn( $x ) => 303 === $x['chat_id'] ) )[0]['status'] );
check( 'photo: message ids stored for later deletion (photo and text fallback)', array( 301 => 1201, 302 => 1202, 303 => 803 ) === array_column( $GLOBALS['wpdb']->sent_for_post( 11 ), 'message_id', 'chat_id' ) );
unlink( $img );

// Formatting rejected by Telegram → plain text
$GLOBALS['wpdb']->rows = array();
$tg4 = new ScriptedTg( array( 'html401' => new WP_Error( 'x', "Bad Request: can't parse entities", array( 'error_code' => 400 ) ) ) );
$subs4 = new SubsSpy();
$subs4->active = array( 401 );
( new Broadcast_Queue( $tg4, $subs4 ) )->resend_post( 12, '<b>Title</b> &amp; text' );
( new Broadcast_Queue( $tg4, $subs4 ) )->process();
check( 'html: rejected markup is re-sent as plain text', array( array( 401, '<b>Title</b> &amp; text', 'HTML' ), array( 401, 'Title & text', '' ) ) === $tg4->messages );
check( 'html: plain fallback counts as sent', 'sent' === array_values( $GLOBALS['wpdb']->rows )[0]['status'] );

// ----- Subscribers::query() builds a safe, filtered SQL -----
$GLOBALS['wpdb'] = new class() {
	public string $prefix = 'wp_';
	public array $sql = array();
	public function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
	public function prepare( $q, $p ) { foreach ( $p as $v ) { $q = preg_replace( '/%s/', "'" . addslashes( $v ) . "'", $q, 1 ); } return $q; }
	public function get_var( $q ) { $this->sql[] = $q; return 1; }
	public function get_results( $q, $f = null ) { $this->sql[] = $q; return array( array( 'user_id' => 5 ) ); }
};
$res = ( new Subscribers() )->query( array( 'search' => '@tym_ur', 'status' => 'subscribed', 'per_page' => 20, 'page' => 2 ) );
$sql = $GLOBALS['wpdb']->sql;
check( 'subscribers: status + escaped search in WHERE', str_contains( $sql[0], "status = 'subscribed'" ) && str_contains( $sql[0], "LIKE '%tym\\_ur%'" ) );
check( 'subscribers: page 2 → OFFSET 20', str_contains( $sql[1], 'LIMIT 20 OFFSET 20' ) && 1 === $res['total'] );
$GLOBALS['wpdb']->sql = array();
( new Subscribers() )->query( array( 'status' => 'evil\' OR 1=1', 'per_page' => 0 ) );
check( 'subscribers: unknown status ignored, per_page 0 = no LIMIT (CSV)', ! str_contains( $GLOBALS['wpdb']->sql[1], 'evil' ) && ! str_contains( $GLOBALS['wpdb']->sql[1], 'LIMIT' ) );


// ----- Editing and deleting an admin broadcast -----
$GLOBALS['wpdb'] = new FakeWpdb();
$tg5   = new ScriptedTg( array( 'editMessageText602' => new WP_Error( 'x', 'Bad Request: message is not modified', array( 'error_code' => 400 ) ) ) );
$subs5 = new SubsSpy();
$subs5->active = array( 601, 602 );
$q5 = new Broadcast_Queue( $tg5, $subs5 );
$q5->enqueue_copy( 1, 77 );
$q5->process();
$copies = array_values( $GLOBALS['wpdb']->rows );
check( 'edit: copies remember their message ids', array( 701, 702 ) === array_column( $copies, 'message_id' ) );

$n = $q5->edit_copies( 1, array( 'message_id' => 77, 'text' => 'Нова ціна', 'entities' => array( array( 'type' => 'bold', 'offset' => 0, 'length' => 4 ) ) ) );
delete_transient( 'tgai_queue_lock' );
$q5->process();
$edits = array_values( array_filter( $tg5->requests, fn( $r ) => 'editMessageText' === $r[0] ) );
check( 'edit: every delivered copy edited with the admin formatting', 2 === $n && 2 === count( $edits ) && 701 === $edits[0][1]['message_id'] && 'bold' === $edits[0][1]['entities'][0]['type'] );
check( 'edit: "message is not modified" counts as done', ! array_filter( $GLOBALS['wpdb']->rows, fn( $r ) => 'failed' === $r['status'] ) );
check( 'edit: editing a message that was not broadcast does nothing', 0 === $q5->edit_copies( 1, array( 'message_id' => 78, 'text' => 'x' ) ) );

$q5->edit_copies( 1, array( 'message_id' => 77, 'photo' => array( array( 'file_id' => 'small' ), array( 'file_id' => 'BIG' ) ), 'caption' => 'Підпис' ) );
delete_transient( 'tgai_queue_lock' );
$q5->process();
$media = array_values( array_filter( $tg5->requests, fn( $r ) => 'editMessageMedia' === $r[0] ) );
check( 'edit: new photo and caption replace the old ones in place', 2 === count( $media ) && 'BIG' === $media[0][1]['media']['media'] && 'Підпис' === $media[0][1]['media']['caption'] );

// Text message turned into a photo: Telegram cannot edit that, so the copy is replaced.
$tg5->script['editMessageMedia601'] = new WP_Error( 'x', 'Bad Request: there is no media in the message to edit', array( 'error_code' => 400 ) );
$tg5->script['editMessageMedia602'] = new WP_Error( 'x', 'Bad Request: there is no media in the message to edit', array( 'error_code' => 400 ) );
$tg5->script['copyMessage601'] = array( 'message_id' => 801 );
$tg5->script['copyMessage602'] = array( 'message_id' => 802 );
$tg5->deleted = array();
$q5->edit_copies( 1, array( 'message_id' => 77, 'photo' => array( array( 'file_id' => 'P' ) ), 'caption' => 'x' ) );
delete_transient( 'tgai_queue_lock' );
$q5->process();
check( 'edit: when the type changed the old copy is deleted and a new one sent', array( array( 601, 701 ), array( 602, 702 ) ) === $tg5->deleted );
check( 'edit: later edits and /delete target the new copy', array( 801, 802 ) === array_column( array_slice( array_values( $GLOBALS['wpdb']->rows ), 0, 2 ), 'message_id' ) );

$tg5->deleted = array();
$n = $q5->delete_copies( 1, 77 );
delete_transient( 'tgai_queue_lock' );
$q5->process();
check( 'delete: removed in every chat, copies marked deleted', 2 === $n && array( array( 601, 801 ), array( 602, 802 ) ) === $tg5->deleted && 2 === count( array_filter( $GLOBALS['wpdb']->rows, fn( $r ) => 'deleted' === $r['status'] ) ) );
check( 'delete: a second /delete finds nothing', 0 === $q5->delete_copies( 1, 77 ) );

require __DIR__ . '/handoff.php';
require __DIR__ . '/menu.php';

echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
exit( $fails ? 1 : 0 );

