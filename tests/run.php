<?php
// Unit tests for the plugin logic with WordPress stubs. Run: php tests/run.php
require __DIR__ . '/stubs.php';

use TgAi\{Telegram_Client, Knowledge_Base, Llm_Client, Update_Handler, Settings, Subscribers, Conversation, Broadcast_Queue, Assistant};

$fails = 0;
function check( $name, $cond ) { global $fails; echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . "\n"; if ( ! $cond ) { $fails++; } }

// split_text
$long  = str_repeat( "Абзац тексту для перевірки.\n\n", 300 );
$parts = Telegram_Client::split_text( $long );
check( 'split_text: all parts <= 4096', max( array_map( 'mb_strlen', $parts ) ) <= 4096 );
check( 'split_text: >1 part', count( $parts ) > 1 );
check( 'split_text: no content lost', str_replace( array( "\n", ' ' ), '', implode( '', $parts ) ) === str_replace( array( "\n", ' ' ), '', trim( $long ) ) );

// keywords
$kw = Knowledge_Base::keywords( 'Скільки коштує розробка інтернет-магазину на WooCommerce?' );
check( 'keywords: stopword removed', ! in_array( 'скільки', $kw, true ) );
check( 'keywords: stems long words (магазину → магази)', in_array( 'магази', $kw, true ) );
check( 'keywords: max 6', count( $kw ) <= 6 );

// HTML → text (Gutenberg content)
$html = "<!-- wp:paragraph --><p>Тест&nbsp;бота&hellip;</p><!-- /wp:paragraph --><h2>Заголовок</h2><ul><li>Один</li><li>Два</li></ul><p>It&#8217;s<br>ok</p>";
$plain = Knowledge_Base::plain_text( $html );
check( 'plain_text: blocks separated, no glued words', str_contains( $plain, "Тест бота…\nЗаголовок\nОдин\nДва" ) );
check( 'plain_text: entities decoded', str_contains( $plain, 'It’s' ) && ! str_contains( $plain, '&' ) );
check( 'plain_text: block comments removed', ! str_contains( $plain, 'wp:' ) );
$ann = TgAi\Post_Broadcast::announcement( 'Тест', '<p>Слово</p><p>Друге</p>', 'https://example.com/%d1%82%d0%b5%d1%81%d1%82/' );
check( 'announcement: readable cyrillic link', str_contains( $ann, 'https://example.com/тест/' ) );
check( 'announcement: paragraphs kept apart', str_contains( $ann, "Слово\n\nДруге" ) );
$long = TgAi\Post_Broadcast::announcement( 'T', str_repeat( '<p>слово</p>', 50 ), 'https://e.com/' );
check( 'announcement: trimmed with real ellipsis', str_contains( $long, 'слово…' ) && ! str_contains( $long, '&hellip;' ) );

// Photo caption and product price
$cap = TgAi\Post_Broadcast::announcement( 'Диван', str_repeat( '<p>дуже довгий опис товару</p>', 200 ), 'https://e.com/divan/', '1 200 ₴ instead of 1 500 ₴', 1024 );
check( 'caption: visible text fits 1024 chars', mb_strlen( TgAi\Telegram_Html::to_text( $cap ) ) <= 1024 );
check( 'caption: keeps bold title, price and link', str_starts_with( $cap, "📰 <b>Диван</b>\n💰 1 200 ₴ instead of 1 500 ₴" ) && str_ends_with( $cap, 'https://e.com/divan/' ) );
$short = TgAi\Post_Broadcast::announcement( 'T', '<p>a b c</p>', 'https://e.com/' );
check( 'announcement: no price line for regular posts, no ellipsis when not trimmed', "📰 <b>T</b>\n\na b c\n\nhttps://e.com/" === $short );

// Telegram HTML: keeps formatting and links, escapes the rest, cuts without breaking tags
$tgh = TgAi\Telegram_Html::convert( '<p>Fields on demand! <a href="https://acf.com/x?a=1&amp;b=2" class="z">With lots</a> of <em>powerful settings</em>, <strong>this field</strong> unlocks.</p><p>Tom &amp; Jerry <3 <span style="color:red">red</span></p>' );
check( 'tg html: link kept with escaped href', str_contains( $tgh['html'], '<a href="https://acf.com/x?a=1&amp;b=2">With lots</a>' ) );
check( 'tg html: italic and bold kept', str_contains( $tgh['html'], '<i>powerful settings</i>' ) && str_contains( $tgh['html'], '<b>this field</b>' ) );
check( 'tg html: other tags and attributes removed, specials escaped', ! str_contains( $tgh['html'], 'span' ) && ! str_contains( $tgh['html'], 'class=' ) && str_contains( $tgh['html'], 'Tom &amp; Jerry &lt;3' ) );
check( 'tg html: paragraphs on separate lines', str_contains( $tgh['html'], "unlocks.\n\nTom" ) );
$cut = TgAi\Telegram_Html::convert( '<p>one <b>two three four</b> five</p>', 3 );
check( 'tg html: cut inside a tag closes it', 'one <b>two three</b>' === $cut['html'] && $cut['truncated'] );
$bad = TgAi\Telegram_Html::convert( '<a href="javascript:alert(1)">x</a> <a href="/rel/">rel</a> <a href="#top">top</a>' );
check( 'tg html: unsafe and anchor links dropped, relative made absolute', ! str_contains( $bad['html'], 'javascript' ) && str_contains( $bad['html'], '<a href="https://example.com/rel/">rel</a>' ) && ! str_contains( $bad['html'], '#top' ) );
$list = TgAi\Telegram_Html::convert( '<h2>Title</h2><ul><li>A</li><li><em>B</em></li></ul>' );
check( 'tg html: headings bold, list bullets', "<b>Title</b>\n\n• A\n• <i>B</i>" === $list['html'] );
$ann2 = TgAi\Post_Broadcast::announcement( 'Tom & Jerry <3', '<p><b>Hi</b></p>', 'https://e.com/' );
check( 'announcement: title escaped, formatting kept', str_contains( $ann2, '<b>Tom &amp; Jerry &lt;3</b>' ) && str_contains( $ann2, '<b>Hi</b>' ) );

// Multipart upload body
$mp = Telegram_Client::multipart_body( 'BND', array( 'chat_id' => 5, 'caption' => 'Привіт' ), 'photo', 'file.jpg', 'BINARY' );
check( 'multipart: fields, file part and closing boundary', str_contains( $mp, "name=\"chat_id\"\r\n\r\n5\r\n" ) && str_contains( $mp, "name=\"photo\"; filename=\"file.jpg\"" ) && str_contains( $mp, "\r\n\r\nBINARY\r\n--BND--\r\n" ) );

// normalize_messages
$norm = Llm_Client::normalize_messages(
	array(
		array( 'role' => 'assistant', 'content' => 'orphan' ),
		array( 'role' => 'user', 'content' => 'a' ),
		array( 'role' => 'user', 'content' => 'b' ),
		array( 'role' => 'assistant', 'content' => 'c' ),
		array( 'role' => 'user', 'content' => '' ),
		array( 'role' => 'user', 'content' => 'd' ),
	)
);
check( 'normalize: starts with user', 'user' === $norm[0]['role'] );
check( 'normalize: merges consecutive', "a\n\nb" === $norm[0]['content'] );
check( 'normalize: alternates', array( 'user', 'assistant', 'user' ) === array_column( $norm, 'role' ) );

// command parsing
check( 'command: /start@Bot payload', '/start' === Update_Handler::command( '/start@MyBot ref123' ) );
check( 'command: plain text', '' === Update_Handler::command( 'hello /start' ) );

// menu buttons
update_option( Settings::OPTION, array( 'menu_buttons' => "About | text | We are cool\nBroken line\nSite | url | https://x.com\nBad | other | v", 'admin_ids' => '111, 222' ) );
$btn = Settings::menu_buttons();
check( 'menu: 2 valid buttons', 2 === count( $btn ) && 'Site' === $btn[1]['label'] );
check( 'admins parsed', Settings::is_admin( 222 ) && ! Settings::is_admin( 333 ) );

// Update handler routing with fakes
class FakeSubs extends Subscribers {
	public array $touched = array();
	public function __construct() {}
	public function touch( array $from, int $chat_id, ?string $status = null ): void { $this->touched[] = array( $from['id'], $status ); }
	public function set_status( int $user_id, string $status ): void { $this->touched[] = array( $user_id, $status ); }
	public function active_chat_ids(): array { return array( 1, 2, 3 ); }
	public function counts(): array { return array( 'subscribed' => 3, 'unsubscribed' => 0 ); }
}
class FakeConv extends Conversation {
	public array $log = array();
	public function __construct() {}
	public function add( int $u, string $r, string $c, int $i = 0, int $o = 0 ): void { $this->log[] = array( $r, $c ); }
	public function recent( int $u, int $l ): array { return array(); }
	public function clear( int $u ): void { $this->log[] = 'cleared'; }
	public function stats( int $d = 30 ): array { return array( 'answers' => 0, 'tokens_in' => 0, 'tokens_out' => 0 ); }
}
class FakeQueue extends Broadcast_Queue {
	public array $copies = array();
	public function __construct() {}
	public function enqueue_copy( int $from, int $mid ): int { $this->copies[] = array( $from, $mid ); return 3; }
	public array $edits = array();
	public function edit_copies( int $from, array $m ): int { $this->edits[] = array( $from, $m['message_id'] ); return 77 === $m['message_id'] ? 0 : 3; }
	public function delete_copies( int $from, int $mid ): int { $this->copies[] = array( 'del', $from, $mid ); return 3; }
	public function counts(): array { return array( 'pending' => 0, 'sent' => 0, 'failed' => 0 ); }
}
class FakeKB extends Knowledge_Base {
	public function search( string $q, ?int $l = null ): array { return array( array( 'id' => 1, 'title' => 'Services', 'url' => 'https://example.com/services', 'text' => 'We build websites.' ) ); }
}

update_option( Settings::OPTION, array( 'handoff_enabled' => 0, 'menu_buttons' => 'About | text | We are cool', 'admin_ids' => '111', 'anthropic_api_key' => 'sk-test', 'bot_token' => 'TKN' ) );

$subs  = new FakeSubs();
$conv  = new FakeConv();
$queue = new FakeQueue();
$tg    = new Telegram_Client( 'TKN' );
$asst  = new Assistant( new Llm_Client( 'sk-test', 'claude-haiku-5-5', 300 ), new FakeKB(), $conv );
$h     = new Update_Handler( $tg, $subs, $conv, $queue, $asst );

function msg( $id, $text, $uid = 5, $extra = array() ) {
	return array( 'update_id' => $id, 'message' => array_merge( array( 'message_id' => $id * 10, 'chat' => array( 'id' => $uid, 'type' => 'private' ), 'from' => array( 'id' => $uid, 'first_name' => 'T' ), 'text' => $text ), $extra ) );
}
function last_tg() { $t = array_values( array_filter( $GLOBALS['http'], fn( $r ) => str_contains( $r['url'], 'telegram' ) ) ); return end( $t ); }

$GLOBALS['http'] = array();
$h->handle( msg( 1, '/start' ) );
check( '/start subscribes', array( 5, 'subscribed' ) === end( $subs->touched ) );
check( '/start sends welcome with keyboard', str_contains( last_tg()['url'], 'sendMessage' ) && isset( last_tg()['body']['reply_markup']['keyboard'] ) );

$h->handle( msg( 1, '/start' ) );
check( 'duplicate update ignored', 1 === count( array_filter( $GLOBALS['http'], fn( $r ) => str_contains( $r['url'], 'telegram' ) ) ) );

$h->handle( msg( 2, 'About' ) );
check( 'menu button reply', 'We are cool' === last_tg()['body']['text'] );

$GLOBALS['http'] = array();
$h->handle( msg( 3, 'Do you build websites?' ) );
$llm = array_values( array_filter( $GLOBALS['http'], fn( $r ) => str_contains( $r['url'], 'anthropic' ) ) );
check( 'AI: called Claude once', 1 === count( $llm ) );
check( 'AI: api key header', 'sk-test' === $llm[0]['headers']['x-api-key'] );
check( 'AI: context in system prompt', str_contains( $llm[0]['body']['system'], 'We build websites.' ) && str_contains( $llm[0]['body']['system'], 'Demo Site' ) );
check( 'AI: typing action sent', (bool) array_filter( $GLOBALS['http'], fn( $r ) => str_contains( $r['url'], 'sendChatAction' ) ) );
check( 'AI: answer + sources sent', str_contains( last_tg()['body']['text'], 'We build websites' ) && str_contains( last_tg()['body']['text'], 'https://example.com/services' ) );
check( 'AI: history saved', array( 'assistant', 'We build websites, see our Services page.' ) === end( $conv->log ) );
$GLOBALS['anthropic_text'] = 'Hi! How can I help?';
$h->handle( msg( 31, 'Hi' ) );
check( 'AI: no sources under an answer that does not use them', 'Hi! How can I help?' === last_tg()['body']['text'] );
unset( $GLOBALS['anthropic_text'] );


$h->handle( msg( 4, '/broadcast' ) );
check( 'non-admin /broadcast → help', str_contains( last_tg()['body']['text'], '/reset' ) && ! $queue->copies );

$h->handle( msg( 5, '/broadcast', 111 ) );
$h->handle( msg( 6, '', 111, array( 'photo' => array( array( 'file_id' => 'x' ) ), 'caption' => 'News' ) ) );
check( 'admin broadcast queues copy of next message', array( array( 111, 60 ) ) === $queue->copies );
check( 'admin gets confirmation', str_contains( last_tg()['body']['text'], 'queued for 3' ) );
check( 'admin broadcast: tells how to edit and delete', str_contains( last_tg()['body']['text'], '/delete' ) );

$h->handle( array( 'update_id' => 501, 'edited_message' => array( 'message_id' => 60, 'chat' => array( 'id' => 111, 'type' => 'private' ), 'from' => array( 'id' => 111 ), 'text' => 'new' ) ) );
check( 'admin edits a broadcast → copies updated, admin told', array( array( 111, 60 ) ) === $queue->edits && str_contains( last_tg()['body']['text'], 'updated for 3' ) );
$h->handle( array( 'update_id' => 502, 'edited_message' => array( 'message_id' => 61, 'chat' => array( 'id' => 5, 'type' => 'private' ), 'from' => array( 'id' => 5 ), 'text' => 'x' ) ) );
check( 'edits by regular users are ignored', 1 === count( $queue->edits ) );
$h->handle( msg( 503, '/delete', 111, array( 'reply_to_message' => array( 'message_id' => 60 ) ) ) );
check( 'admin /delete as a reply deletes the broadcast', array( 'del', 111, 60 ) === end( $queue->copies ) && str_contains( last_tg()['body']['text'], 'deleted for 3' ) );
$h->handle( msg( 504, '/delete', 111 ) );
check( '/delete without a reply explains how', str_contains( last_tg()['body']['text'], 'Reply with /delete' ) );

$h->handle( msg( 7, '', 5, array( 'photo' => array( array( 'file_id' => 'x' ) ) ) ) );
check( 'photo from user → text-only notice', str_contains( last_tg()['body']['text'], 'text messages only' ) );

$h->handle( array( 'update_id' => 8, 'message' => array( 'message_id' => 1, 'chat' => array( 'id' => -100, 'type' => 'group' ), 'from' => array( 'id' => 5 ), 'text' => 'hi' ) ) );
check( 'group chat ignored', ! str_contains( (string) json_encode( last_tg()['body'] ), '-100' ) );

$h->handle( array( 'update_id' => 9, 'my_chat_member' => array( 'chat' => array( 'id' => 5, 'type' => 'private' ), 'from' => array( 'id' => 5 ), 'new_chat_member' => array( 'status' => 'kicked' ) ) ) );
check( 'blocked bot → unsubscribed', array( 5, 'unsubscribed' ) === end( $subs->touched ) );

$h->handle( msg( 10, '/reset' ) );
check( '/reset clears history', 'cleared' === end( $conv->log ) );

check( 'kb: catalog questions detected', Knowledge_Base::is_catalog_question( 'Які продукти є?' ) && Knowledge_Base::is_catalog_question( 'Скільки коштує турбіна?' ) && Knowledge_Base::is_catalog_question( 'What do you sell?' ) && ! Knowledge_Base::is_catalog_question( 'Як з вами звʼязатися?' ) );

update_option( Settings::OPTION, array( 'sources_title' => 'Детальніше на сайті:' ) );
check( 'settings: custom phrase overrides default, empty falls back', 'Детальніше на сайті:' === Settings::text( 'sources_title' ) && str_starts_with( Settings::text( 'error_message' ), 'Sorry' ) );
update_option( Settings::OPTION, array() );

// ----- OpenAI-compatible provider (Groq, Gemini, OpenRouter, Ollama) -----
$GLOBALS['http'] = array();
$oa  = new Llm_Client( 'gsk-test', 'llama-3.3-70b-versatile', 300, 'openai', 'https://api.groq.com/openai/v1/' );
$res = $oa->complete( 'SYSTEM', array( array( 'role' => 'user', 'content' => 'Hi' ) ) );
$req = $GLOBALS['http'][0];
check( 'openai: posts to base_url/chat/completions', 'https://api.groq.com/openai/v1/chat/completions' === $req['url'] );
check( 'openai: bearer key header', 'Bearer gsk-test' === $req['headers']['Authorization'] );
check( 'openai: system prompt is the first message', array( 'system', 'user' ) === array_column( $req['body']['messages'], 'role' ) && 'SYSTEM' === $req['body']['messages'][0]['content'] );
check( 'openai: answer parsed, <think> removed, usage counted', is_array( $res ) && 'We build websites.' === $res['text'] && 12 === $res['tokens_in'] && 4 === $res['tokens_out'] );

$GLOBALS['openai_response'] = array( 'code' => 429, 'body' => json_encode( array( 'error' => array( 'message' => 'Rate limit reached' ) ) ) );
$err = $oa->complete( 'S', array( array( 'role' => 'user', 'content' => 'Hi' ) ) );
check( 'openai: error message from provider', is_wp_error( $err ) && 'Rate limit reached' === $err->get_error_message() );
$GLOBALS['openai_response'] = array( 'code' => 400, 'body' => json_encode( array( array( 'error' => array( 'message' => 'API key not valid' ) ) ) ) );
$err = $oa->complete( 'S', array( array( 'role' => 'user', 'content' => 'Hi' ) ) );
check( 'openai: Gemini list-wrapped error parsed', is_wp_error( $err ) && 'API key not valid' === $err->get_error_message() );
unset( $GLOBALS['openai_response'] );

update_option( Settings::OPTION, array( 'ai_provider' => 'openai', 'openai_base_url' => 'http://localhost:11434/v1', 'openai_model' => 'qwen2.5:7b', 'anthropic_api_key' => 'sk-a' ) );
check( 'settings: local Ollama works without a key', Settings::ai_ready() && 'qwen2.5:7b' === Settings::active_model() );
update_option( Settings::OPTION, array( 'ai_provider' => 'openai', 'openai_base_url' => 'https://api.groq.com/openai/v1', 'anthropic_api_key' => 'sk-a' ) );
check( 'settings: cloud provider without key is not ready (Anthropic key is not used)', ! Settings::ai_ready() );
update_option( Settings::OPTION, array( 'anthropic_api_key' => 'sk-a' ) );
check( 'settings: Anthropic stays the default', 'anthropic' === Settings::provider() && 'sk-a' === Settings::api_key() );

echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";

require __DIR__ . '/queue.php';
