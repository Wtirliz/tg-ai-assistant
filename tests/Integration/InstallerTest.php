<?php
use TgAi\{Installer, Settings};

class InstallerTest extends WP_UnitTestCase {

	public function test_activation_creates_all_tables() {
		global $wpdb;
		foreach ( Installer::tables() as $table ) {
			$this->assertSame( $table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ), "Missing table {$table}" );
		}
	}

	public function test_activation_generates_webhook_secret() {
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9]{48}$/', Settings::webhook_secret() );
	}

	public function test_ensure_defaults_keeps_existing_secret() {
		$before = Settings::webhook_secret();
		Settings::ensure_defaults();
		$this->assertSame( $before, Settings::webhook_secret() );
	}

	public function test_queue_worker_is_scheduled_every_minute() {
		wp_clear_scheduled_hook( Installer::CRON_HOOK );
		Installer::ensure_cron();
		$this->assertNotFalse( wp_next_scheduled( Installer::CRON_HOOK ) );
		$this->assertSame( 'tgai_every_minute', wp_get_schedule( Installer::CRON_HOOK ) );
		$this->assertArrayHasKey( 'tgai_every_minute', wp_get_schedules() );
	}
}
