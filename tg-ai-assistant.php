<?php
/**
 * Plugin Name:       Telegram AI Assistant
 * Description:       Telegram bot for WordPress: subscribers, a menu managed from wp-admin, broadcasts with a delivery queue and AI answers (Claude API) grounded in your site content.
 * Version:           1.3.1
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            Tymur Liutsko
 * License:           MIT
 * Text Domain:       tg-ai-assistant
 *
 * @package TgAi
 */

defined( 'ABSPATH' ) || exit;

define( 'TGAI_VERSION', '1.3.1' );
define( 'TGAI_DB_VERSION', '3' );
define( 'TGAI_FILE', __FILE__ );
define( 'TGAI_DIR', plugin_dir_path( __FILE__ ) );
define( 'TGAI_URL', plugin_dir_url( __FILE__ ) );

/**
 * Minimal PSR-4-like autoloader: TgAi\Foo_Bar => includes/class-foo-bar.php.
 */
spl_autoload_register(
	static function ( string $class ): void {
		if ( 0 !== strpos( $class, 'TgAi\\' ) ) {
			return;
		}
		$name = strtolower( str_replace( '_', '-', substr( $class, 5 ) ) );
		$file = TGAI_DIR . 'includes/class-' . $name . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( 'TgAi\\Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'TgAi\\Installer', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'TgAi\\Plugin', 'instance' ) );
