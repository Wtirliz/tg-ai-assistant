<?php
/**
 * Copy to tests/wp-tests-config.php and fill in. The database MUST be a separate, empty one:
 * the WordPress test suite drops and recreates every table in it.
 */
define( 'ABSPATH', 'D:/Project/portfolio/www/' );

define( 'DB_NAME', 'portfolio_tests' );
define( 'DB_USER', 'root' );
define( 'DB_PASSWORD', '' );
define( 'DB_HOST', 'MySQL-8.0' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
$table_prefix = 'wptests_';

define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Test Blog' );
define( 'WP_PHP_BINARY', 'D:/OSPanel/modules/PHP-8.4/php.exe' );
define( 'WP_DEBUG', true );
