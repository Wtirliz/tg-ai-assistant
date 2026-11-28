<?php
/**
 * PHPUnit bootstrap for integration tests (real WordPress + separate test database).
 * The stub-based tests stay in tests/run.php: `php tests/run.php`.
 *
 * @package TgAi
 */

require dirname( __DIR__ ) . '/vendor/autoload.php';

define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills' );
putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/wp-tests-config.php' );

$tgai_tests_dir = getenv( 'WP_PHPUNIT__DIR' ) ?: dirname( __DIR__ ) . '/vendor/wp-phpunit/wp-phpunit';
require $tgai_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require dirname( __DIR__ ) . '/tg-ai-assistant.php';
	}
);

// Never call Telegram or the AI API from tests.
tests_add_filter(
	'pre_http_request',
	static function () {
		return new WP_Error( 'http_blocked', 'External HTTP is blocked in tests.' );
	}
);

require $tgai_tests_dir . '/includes/bootstrap.php';

// The activation hook does not run in tests: create the plugin tables once, outside the per-test transaction.
TgAi\Installer::activate();
