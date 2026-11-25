<?php
// Included from queue.php. Nested menu: cleaning the editor tree, navigation, Back, admin Broadcast, files.

use TgAi\{Menu, Settings, Update_Handler};

update_option( Settings::OPTION, array( 'admin_ids' => '1', 'handoff_enabled' => 0 ) );

$errors = array();
$cmds   = array();
$ids    = array();
$clean  = Menu::sanitize(
	array(
		array( 'id' => 'a', 'label' => 'Каталоги', 'command' => '/Catalogs', 'type' => 'submenu', 'children' => array(
			array( 'id' => 'b', 'label' => 'Двері', 'type' => 'files', 'files' => array( array( 'id' => 5, 'caption' => 'Каталог 2026' ), array( 'id' => 0 ) ) ),
			array( 'id' => 'c', 'label' => 'Ще', 'type' => 'submenu', 'children' => array(
				array( 'label' => 'Глибше', 'type' => 'submenu', 'children' => array( array( 'label' => 'x' ) ) ),
			) ),
			array( 'id' => 'b', 'label' => 'Двері' ),
		) ),
		array( 'label' => '', 'type' => 'text' ),
		array( 'id' => 'd', 'label' => 'Сайт', 'command' => 'catalog_ще', 'type' => 'url', 'url' => 'https://viknaroff.ua' ),
		array( 'id' => 'e', 'label' => 'Старт', 'command' => 'start', 'type' => 'text', 'text' => '<b>Hi</b><script>x</script>' ),
	),
	1, $cmds, $ids, $errors
);
check( 'menu: commands normalized, invalid and reserved ones removed', 'catalogs' === $clean[0]['command'] && '' === $clean[1]['command'] && '' === $clean[2]['command'] );
check( 'menu: empty rows and duplicate labels on one level skipped', 3 === count( $clean ) && 2 === count( $clean[0]['children'] ) );
check( 'menu: 4th level submenu becomes a text button', 'text' === $clean[0]['children'][1]['children'][0]['type'] && array() === $clean[0]['children'][1]['children'][0]['children'] );
check( 'menu: files keep id and caption, empty ids dropped', array( array( 'id' => 5, 'caption' => 'Каталог 2026' ) ) === $clean[0]['children'][0]['files'] );
check( 'menu: only Telegram formatting kept in texts', '<b>Hi</b>x' === $clean[2]['text'] );
check( 'menu: problems reported to the admin', count( $errors ) >= 4 );

update_option( Menu::OPTION, $clean );
check( 'menu: lookup by command', 'a' === Menu::by_command( '/catalogs' )['id'] );

// Keyboards and navigation.
$labels = fn( $kb ) => array_map( fn( $row ) => array_column( $row, 'text' ), $kb['keyboard'] );
check( 'menu: main menu for a user', array( array( 'Каталоги', 'Сайт' ), array( 'Старт' ) ) === $labels( Menu::keyboard( 42 ) ) );
$admin_kb = Menu::keyboard( 1 )['keyboard'];
check( 'menu: admin also gets Broadcast', '📣 Broadcast' === end( $admin_kb )[0]['text'] );

$tg = new RecTg();
$h  = new Update_Handler( $tg, new FakeSubs(), new FakeConv(), new FakeQueue(), null, null, new TgAi\Menu( $tg ) );
$private = array( 'id' => 42, 'type' => 'private' );
$say = function ( int $n, string $text, int $user = 42 ) use ( $h ) {
	$h->handle( array( 'update_id' => 7000 + $n, 'message' => array( 'message_id' => $n, 'chat' => array( 'id' => $user, 'type' => 'private' ), 'from' => array( 'id' => $user, 'first_name' => 'U' ), 'text' => $text ) ) );
};
$last = fn() => end( $tg->calls )[1];

$say( 1, 'Каталоги' );
check( 'menu: submenu opens with its buttons and Back', '📂 Каталоги' === $last()['text'] && array( array( 'Двері', 'Ще' ), array( '⬅️ Back' ) ) === $labels( $last()['reply_markup'] ) );

$say( 2, 'Ще' );
check( 'menu: second level', array( array( 'Глибше' ), array( '⬅️ Back' ) ) === $labels( $last()['reply_markup'] ) );

$say( 3, '⬅️ Back' );
check( 'menu: Back goes one level up', '📂 Каталоги' === $last()['text'] && array( array( 'Двері', 'Ще' ), array( '⬅️ Back' ) ) === $labels( $last()['reply_markup'] ) );

$say( 4, '⬅️ Back' );
check( 'menu: Back from the first level shows the main menu', 'Main menu' === $last()['text'] && 'Каталоги' === $last()['reply_markup']['keyboard'][0][0]['text'] );

$GLOBALS['attachments'] = array( 5 => __FILE__ );
$tg->reset();
$say( 5, '/catalogs' );
$say( 6, 'Двері' );
$doc = $tg->of( 'sendDocument' );
check( 'menu: /command opens the item, files button uploads with caption and real name', '📂 Каталоги' === $tg->of( 'sendMessage' )[0][1]['text'] && 1 === count( $doc ) && 'Каталог 2026' === $doc[0][1]['caption'] && 'menu.php' === $doc[0][1]['filename'] );
$tg->reset();
$say( 61, 'Двері' );
check( 'menu: the second time the file goes by file_id, no upload', 'FILE1' === ( $tg->of( 'sendDocument' )[0][1]['document'] ?? '' ) );

$tg->reset();
$say( 7, 'Сайт' );
check( 'menu: link button sends an inline URL button', 'https://viknaroff.ua' === $last()['reply_markup']['inline_keyboard'][0][0]['url'] );

$say( 8, 'Старт' );
check( 'menu: text button keeps formatting', '<b>Hi</b>x' === $last()['text'] && 'HTML' === $last()['parse_mode'] );

$tg->reset();
$say( 9, '📣 Broadcast', 1 );
check( 'menu: admin Broadcast button works like /broadcast', str_contains( $last()['text'], 'Send the post for the broadcast' ) );
$say( 10, '/cancel', 1 );

$tg->reset();
$say( 11, '📣 Broadcast', 42 );
check( 'menu: Broadcast button means nothing for regular users', ! str_contains( (string) ( $last()['text'] ?? '' ), 'Send the post' ) );

update_option( Settings::OPTION, array( 'base_commands' => "start - Почати\n/help — Допомога\nbad line" ) );
check( 'menu: Telegram commands = base list + item commands', array( 'start' => 'Почати', 'help' => 'Допомога', 'catalogs' => 'Каталоги' ) === Menu::commands() );

delete_option( Menu::OPTION );
update_option( Settings::OPTION, array() );
