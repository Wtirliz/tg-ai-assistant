<?php
/**
 * Wires everything to WordPress hooks.
 *
 * @package TgAi
 */

namespace TgAi;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	private static ?Plugin $instance = null;

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->hooks();
		}
		return self::$instance;
	}

	private function hooks(): void {
		add_action( 'init', array( Installer::class, 'maybe_upgrade' ) );
		add_action( 'init', array( Installer::class, 'ensure_cron' ) );
		add_action( 'init', array( $this, 'load_textdomain' ) );

		add_action( 'rest_api_init', array( new Webhook_Controller(), 'register' ) );

		add_filter( 'cron_schedules', array( $this, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( Installer::CRON_HOOK, array( $this, 'process_queue' ) );
		add_action( 'tgai_process_queue_now', array( $this, 'process_queue' ) );

		( new Post_Broadcast() )->register();

		if ( is_admin() ) {
			( new Admin() )->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'tgai', Cli::class );
		}
	}

	public function load_textdomain(): void {
		load_plugin_textdomain( 'tg-ai-assistant', false, dirname( plugin_basename( TGAI_FILE ) ) . '/languages' );
	}

	/**
	 * @param array<string,array<string,mixed>> $schedules
	 * @return array<string,array<string,mixed>>
	 */
	public function cron_schedules( array $schedules ): array {
		$schedules['tgai_every_minute'] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => __( 'Every minute (Telegram AI queue)', 'tg-ai-assistant' ),
		);
		return $schedules;
	}

	public function process_queue(): void {
		( new Broadcast_Queue() )->process();
		( new Handoff() )->maintenance();
	}
}
