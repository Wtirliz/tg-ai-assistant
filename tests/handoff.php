<?php
// Included from queue.php. Manager handoff: group topics and private-chat mode, with an
// in-memory ticket store and a Telegram client that records every Bot API call.

use TgAi\{Assistant, Conversation, Handoff, Knowledge_Base, Llm_Client, Settings, Telegram_Client, Tickets, Update_Handler};

class RecTg extends Telegram_Client {
	public array $calls = array();
	private int $next = 1000;
	public array $fail = array(); // method => WP_Error
	public function __construct() {}
	public function request( string $method, array $params = array(), int $timeout = 15 ) {
		$this->calls[] = array( $method, $params );
		if ( isset( $this->fail[ $method ] ) ) { return $this->fail[ $method ]; }
		if ( 'createForumTopic' === $method ) { return array( 'message_thread_id' => 77 ); }
		if ( in_array( $method, array( 'sendMessage', 'copyMessage' ), true ) ) { return array( 'message_id' => $this->next++ ); }
		return true;
	}
	public function upload( string $method, array $fields, string $file_field, string $path, int $timeout = 60, string $filename = '' ) {
		$this->calls[] = array( $method, $fields + array( $file_field => $path, 'filename' => $filename ) );
		return array( 'message_id' => $this->next++, 'document' => array( 'file_id' => 'FILE1' ) );
	}
	public function of( string $method ): array { return array_values( array_filter( $this->calls, fn( $c ) => $c[0] === $method ) ); }
	public function reset(): void { $this->calls = array(); }
}
class MemTickets extends Tickets {
	public array $rows = array();
	public function __construct() {}
	public function create( array $d ): int { $id = count( $this->rows ) + 1; $this->rows[ $id ] = array( 'id' => $id, 'user_id' => $d['user_id'], 'chat_id' => $d['chat_id'], 'user_name' => $d['user_name'], 'status' => 'waiting', 'manager_id' => 0, 'manager_name' => '', 'group_id' => (int) $d['group_id'], 'thread_id' => 0, 'cards' => array(), 'question' => $d['question'], 'busy_notified' => 0, 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 3600 ), 'taken_at' => null, 'closed_at' => null, 'last_activity_at' => gmdate( 'Y-m-d H:i:s' ) ); return $id; }
	public function find( int $id ): ?array { return $this->rows[ $id ] ?? null; }
	public function open_for_user( int $u ): ?array { foreach ( array_reverse( $this->rows ) as $r ) { if ( $r['user_id'] === $u && 'closed' !== $r['status'] ) { return $r; } } return null; }
	public function by_thread( int $g, int $t ): ?array { foreach ( array_reverse( $this->rows ) as $r ) { if ( $r['group_id'] === $g && $r['thread_id'] === $t ) { return $r; } } return null; }
	public function update( int $id, array $d ): void { $this->rows[ $id ] = array_merge( $this->rows[ $id ], $d ); }
	public function unanswered( int $m ): array { return array_values( array_filter( $this->rows, fn( $r ) => 'waiting' === $r['status'] && ! $r['busy_notified'] ) ); }
	public function idle( int $h ): array { return array(); }
}
class FakeConversation extends Conversation {
	public function __construct() {}
	public function recent( int $user_id, int $limit ): array { return array( array( 'role' => 'user', 'content' => 'Що порадиш на 500?' ), array( 'role' => 'assistant', 'content' => 'Баг фікс варіції.' ) ); }
}

$client  = array( 'id' => 42, 'first_name' => 'Олена', 'username' => 'olena' );
$manager = array( 'id' => 7, 'first_name' => 'Тимур' );
$msg     = fn( array $chat, array $from, array $extra ) => array( 'message_id' => 5, 'chat' => $chat, 'from' => $from ) + $extra;

// ---------- Group (topics) mode ----------
update_option( Settings::OPTION, array( 'manager_group_id' => '-1001', 'admin_ids' => '1' ) );
$tg = new RecTg(); $tk = new MemTickets();
$h  = new Handoff( $tg, $tk, new FakeConversation() );

$h->open( $client, 42 );
$t = $tk->find( 1 );
check( 'handoff/group: topic created for the client', 'createForumTopic' === $tg->calls[0][0] && -1001 === $tg->calls[0][1]['chat_id'] && str_contains( $tg->calls[0][1]['name'], 'Олена @olena' ) );
$card = $tg->of( 'sendMessage' )[0][1];
check( 'handoff/group: card in the topic with question, AI answer and buttons', 77 === $card['message_thread_id'] && str_contains( $card['text'], 'Що порадиш на 500?' ) && str_contains( $card['text'], 'Баг фікс' ) && 'tgai:take:1' === $card['reply_markup']['inline_keyboard'][0][0]['callback_data'] );
check( 'handoff/group: client told to wait, ticket stored', 42 === $tg->of( 'sendMessage' )[1][1]['chat_id'] && 77 === $t['thread_id'] && 'waiting' === $t['status'] && 1 === count( $t['cards'] ) );

$tg->reset();
$h->open( $client, 42 );
check( 'handoff/group: second request does not create another topic', ! $tg->of( 'createForumTopic' ) && 1 === count( $tk->rows ) );

$tg->reset();
$h->relay_from_user( $tk->find( 1 ), $msg( array( 'id' => 42, 'type' => 'private' ), $client, array( 'text' => 'Мені треба на 3 сайти' ) ) );
$copy = $tg->of( 'copyMessage' )[0][1] ?? array();
check( 'handoff/group: client message copied into the topic', -1001 === ( $copy['chat_id'] ?? 0 ) && 77 === ( $copy['message_thread_id'] ?? 0 ) && 42 === $copy['from_chat_id'] );

$tg->reset();
$group_chat = array( 'id' => -1001, 'type' => 'supergroup', 'is_forum' => true );
$h->handle_group_message( $msg( $group_chat, $manager, array( 'message_thread_id' => 77, 'is_topic_message' => true, 'text' => 'Добрий день! Зараз підберу.' ) ) );
$t     = $tk->find( 1 );
$texts = array_map( fn( $c ) => array( $c[1]['chat_id'], $c[1]['text'] ), $tg->of( 'sendMessage' ) );
check( 'handoff/group: writing in a waiting topic takes it', 'active' === $t['status'] && 7 === $t['manager_id'] && 'Тимур' === $t['manager_name'] );
check( 'handoff/group: client sees "joined" and the reply signed with the manager name', in_array( array( 42, 'Manager Тимур has joined the chat.' ), $texts, true ) && in_array( array( 42, "👤 Тимур:\nДобрий день! Зараз підберу." ), $texts, true ) );
check( 'handoff/group: card updated to "Taken by"', str_contains( $tg->of( 'editMessageText' )[0][1]['text'], 'Taken by Тимур' ) );

$tg->reset();
$h->handle_group_message( $msg( $group_chat, $manager, array( 'message_thread_id' => 0, 'text' => 'chat in General' ) ) );
$h->handle_group_message( $msg( $group_chat, array( 'id' => 9, 'is_bot' => true ), array( 'message_thread_id' => 77, 'is_topic_message' => true, 'text' => 'bot' ) ) );
check( 'handoff/group: General chat and bots are ignored', ! $tg->calls );

$tg->reset();
$h->handle_callback( array( 'id' => 'cb1', 'data' => 'tgai:take:1', 'from' => array( 'id' => 8, 'first_name' => 'Анна' ), 'message' => array( 'chat' => $group_chat ) ) );
check( 'handoff/group: second manager cannot take an active ticket', 7 === $tk->find( 1 )['manager_id'] && str_contains( $tg->of( 'answerCallbackQuery' )[0][1]['text'] ?? '', 'already talking' ) );

$tg->reset();
$h->handle_group_message( $msg( $group_chat, $manager, array( 'message_thread_id' => 77, 'is_topic_message' => true, 'text' => '/end' ) ) );
$t = $tk->find( 1 );
check( 'handoff/group: /end closes ticket, client notified, topic closed', 'closed' === $t['status'] && $tg->of( 'closeForumTopic' ) && in_array( 42, array_map( fn( $c ) => $c[1]['chat_id'], $tg->of( 'sendMessage' ) ), true ) );
check( 'handoff/group: closed topic renamed with ✅', str_starts_with( $tg->of( 'editForumTopic' )[0][1]['name'], '✅' ) );

$tg->reset();
$h->handle_callback( array( 'id' => 'cb2', 'data' => 'tgai:end:1', 'from' => array( 'id' => 555 ), 'message' => array( 'chat' => array( 'id' => 555 ) ) ) );
check( 'handoff: strangers cannot press manager buttons', str_contains( $tg->of( 'answerCallbackQuery' )[0][1]['text'], 'Only managers' ) );

// Topics off → falls back to private chats.
$tg = new RecTg(); $tk = new MemTickets(); $h = new Handoff( $tg, $tk, new FakeConversation() );
$tg->fail['createForumTopic'] = new WP_Error( 'x', 'Bad Request: the chat is not a forum', array( 'error_code' => 400 ) );
update_option( Settings::OPTION, array( 'manager_group_id' => '-1001', 'admin_ids' => '1', 'manager_ids' => '7' ) );
$h->open( $client, 42 );
$to = array_map( fn( $c ) => $c[1]['chat_id'], $tg->of( 'sendMessage' ) );
check( 'handoff: group without topics falls back to managers in private', array( 7, 1, 42 ) === $to && 0 === $tk->find( 1 )['group_id'] );

// ---------- Private mode ----------
update_option( Settings::OPTION, array( 'manager_ids' => '7, 8' ) );
$tg = new RecTg(); $tk = new MemTickets(); $h = new Handoff( $tg, $tk, new FakeConversation() );
$h->open( $client, 42 );
check( 'handoff/private: every manager gets a card', 2 === count( $tk->find( 1 )['cards'] ) );

$tg->reset();
$h->handle_callback( array( 'id' => 'cb3', 'data' => 'tgai:take:1', 'from' => $manager, 'message' => array( 'chat' => array( 'id' => 7 ) ) ) );
$edits = $tg->of( 'editMessageText' );
check( 'handoff/private: Take assigns the manager and updates both cards', 'active' === $tk->find( 1 )['status'] && 2 === count( $edits ) && str_contains( $edits[0][1]['text'], 'Everything you write' ) && ! str_contains( $edits[1][1]['text'], 'Everything you write' ) );

$tg->reset();
$consumed = $h->handle_private_manager_message( $msg( array( 'id' => 7, 'type' => 'private' ), $manager, array( 'photo' => array( array( 'file_id' => 'p' ) ), 'caption' => 'Ось приклад' ) ) );
$copy     = $tg->of( 'copyMessage' )[0][1];
check( 'handoff/private: manager photo goes to the client with a signed caption', $consumed && 42 === $copy['chat_id'] && "👤 Тимур\nОсь приклад" === $copy['caption'] );

check( 'handoff/private: other managers keep using the bot normally', false === $h->handle_private_manager_message( $msg( array( 'id' => 8, 'type' => 'private' ), array( 'id' => 8 ), array( 'text' => 'hi' ) ) ) );

$tg->reset();
$h->relay_from_user( $tk->find( 1 ), $msg( array( 'id' => 42, 'type' => 'private' ), $client, array( 'text' => 'Дякую' ) ) );
check( 'handoff/private: client reply goes only to the manager who took it', array( array( 7, "💬 Олена @olena · #1:\nДякую" ) ) === array_map( fn( $c ) => array( $c[1]['chat_id'], $c[1]['text'] ), $tg->of( 'sendMessage' ) ) );

$h->handle_private_manager_message( $msg( array( 'id' => 7, 'type' => 'private' ), $manager, array( 'text' => '/end' ) ) );
check( 'handoff/private: /end closes and frees the manager', 'closed' === $tk->find( 1 )['status'] && false === get_transient( 'tgai_focus_7' ) );

// Busy notice.
$tg = new RecTg(); $tk = new MemTickets(); $h = new Handoff( $tg, $tk, new FakeConversation() );
$h->open( $client, 42 );
delete_transient( 'tgai_handoff_maintenance' );
$tg->reset();
$h->maintenance();
check( 'handoff: client told when nobody takes the ticket, only once', 1 === $tk->find( 1 )['busy_notified'] && str_contains( $tg->of( 'sendMessage' )[0][1]['text'], 'busy' ) );

// ---------- AI side ----------
check( 'ai: **bold**, [links](url) and # headings become Telegram HTML', '<b>Баг фікс</b> — <a href="https://x.dev/p">тут</a> &lt;3' === Assistant::to_html( '**Баг фікс** — [тут](https://x.dev/p) <3' ) );
check( 'ai: plain fallback strips Markdown', 'Баг фікс — тут (https://x.dev/p)' === Assistant::strip_markdown( '**Баг фікс** — [тут](https://x.dev/p)' ) );

update_option( Settings::OPTION, array( 'manager_ids' => '7', 'ai_provider' => 'openai', 'openai_api_key' => 'k' ) );
$GLOBALS['openai_response'] = array( 'code' => 200, 'body' => json_encode( array( 'choices' => array( array( 'message' => array( 'content' => "Для 3 сайтів краще порадитися з менеджером.\n[MANAGER]" ) ) ) ) ) );
class NoKb extends Knowledge_Base { public function search( string $q, ?int $l = null ): array { return array(); } }
class MemConv extends Conversation { public array $added = array(); public function __construct() {} public function recent( int $u, int $l ): array { return array(); } public function add( int $u, string $r, string $c, int $i = 0, int $o = 0 ): void { $this->added[] = $c; } }
$conv = new MemConv();
$as   = new Assistant( null, new NoKb(), $conv );
$out  = $as->answer( 5, 'Мені на 3 сайти' );
check( 'ai: [MANAGER] tag removed and turned into the button flag', $as->needs_manager && 'Для 3 сайтів краще порадитися з менеджером.' === $out && ! str_contains( $conv->added[1], 'MANAGER' ) );

// ---------- Full flow through the update handler ----------
update_option( Settings::OPTION, array( 'manager_group_id' => '-1001', 'ai_provider' => 'openai', 'openai_api_key' => 'k', 'bot_token' => 'TKN' ) );
$tg      = new RecTg(); $tk = new MemTickets();
$handler = new Update_Handler( $tg, new FakeSubs(), new FakeConv(), new FakeQueue(), new Assistant( new Llm_Client( 'k', 'm', 300, 'openai', 'https://api.groq.com/openai/v1' ), new NoKb(), new MemConv() ), new Handoff( $tg, $tk, new FakeConversation() ) );
$private = array( 'id' => 42, 'type' => 'private' );

$handler->handle( array( 'update_id' => 9001, 'message' => $msg( $private, $client, array( 'text' => 'Мені на 3 сайти' ) ) ) );
$answer = $tg->of( 'sendMessage' )[0][1];
check( 'flow: AI answer as HTML with the "Talk to a manager" button', 'HTML' === $answer['parse_mode'] && 'tgai:handoff' === $answer['reply_markup']['inline_keyboard'][0][0]['callback_data'] );

$handler->handle( array( 'update_id' => 9002, 'callback_query' => array( 'id' => 'c', 'data' => 'tgai:handoff', 'from' => $client, 'message' => array( 'chat' => $private ) ) ) );
check( 'flow: button opens a ticket with a topic', 77 === ( $tk->find( 1 )['thread_id'] ?? 0 ) );

$tg->reset();
$GLOBALS['http'] = array();
$handler->handle( array( 'update_id' => 9003, 'message' => $msg( $private, $client, array( 'text' => 'Ще питання' ) ) ) );
check( 'flow: while a manager is called the AI is silent and the message goes to the topic', ! $GLOBALS['http'] && 77 === ( $tg->of( 'copyMessage' )[0][1]['message_thread_id'] ?? 0 ) );

$handler->handle( array( 'update_id' => 9004, 'message' => $msg( array( 'id' => -1001, 'type' => 'supergroup' ), array( 'id' => 3, 'first_name' => 'X' ), array( 'text' => '/bindgroup' ) ) ) );
check( 'flow: /bindgroup is ignored for non-admins', '-1001' === Settings::get( 'manager_group_id' ) && ! $tg->of( 'sendMessage' ) );

unset( $GLOBALS['openai_response'] );
update_option( Settings::OPTION, array() );
