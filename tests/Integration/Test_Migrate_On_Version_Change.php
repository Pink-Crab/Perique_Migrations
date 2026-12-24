<?php

declare(strict_types=1);

/**
 * Integration tests for running migrations on a version change, with no activation.
 *
 * @since 2.1.2
 * @author Glynn Quelch <glynn.quelch@gmail.com>
 */

namespace PinkCrab\Perique\Migration\Tests\Integration;

use WP_UnitTestCase;
use PinkCrab\Loader\Hook_Loader;
use PinkCrab\Perique\Application\App_Config;
use PinkCrab\Perique\Interfaces\DI_Container;
use PinkCrab\Perique\Migration\Module\Perique_Migrations;
use PinkCrab\Perique\Migration\Tests\Fixtures\Has_Seeds_Migration;
use PinkCrab\Perique\Migration\Tests\Fixtures\Throws_On_Up_Migration;
use PinkCrab\Perique\Migration\Tests\Fixtures\Hooks_Recording_Migration;

class Test_Migrate_On_Version_Change extends WP_UnitTestCase {

	private const LOG_KEY = 'test_migrate_on_version_change';

	/** @var \wpdb */
	private $wpdb;

	public function setUp(): void {
		parent::setUp();
		$GLOBALS['wp_filter'] = array();
		$this->wpdb           = $GLOBALS['wpdb'];
		$this->wpdb->suppress_errors( true );
		Hooks_Recording_Migration::reset();
	}

	public function tearDown(): void {
		// Options first: the DROP TABLE commits them, where the test case's rollback would undo them.
		\delete_option( self::LOG_KEY );
		\delete_option( self::LOG_KEY . '_version' );
		\delete_option( self::LOG_KEY . '_lock' );
		$this->wpdb->query( 'DROP TABLE IF EXISTS ' . Hooks_Recording_Migration::TABLE_NAME );
		$this->wpdb->query( 'DROP TABLE IF EXISTS ' . Has_Seeds_Migration::TABLE_NAME );
		$this->wpdb->query( 'DROP TABLE IF EXISTS ' . Throws_On_Up_Migration::TABLE_NAME );
		$this->wpdb->suppress_errors( false );
		parent::tearDown();
	}

	/**
	 * Boots a new module, as a fresh request would.
	 *
	 * @param string|null|false $version False leaves migrate_on_version_change() uncalled.
	 */
	private function boot_module( $version, ?App_Config $config = null ): void {
		$container = $this->createMock( DI_Container::class );
		$container->method( 'create' )
			->willReturnCallback( fn( $class_name ) => new $class_name() );

		$module = new Perique_Migrations();
		$module->set_migration_log_key( self::LOG_KEY )
			->add_migration( Hooks_Recording_Migration::class )
			->add_migration( Has_Seeds_Migration::class );

		if ( false !== $version ) {
			$module->migrate_on_version_change( $version );
		}

		$module->pre_boot( $config ?? new App_Config(), $this->createMock( Hook_Loader::class ), $container );
	}

	private function table_exists( string $table ): bool {
		return $table === $this->wpdb->get_var( $this->wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}

	private function seed_count(): int {
		return (int) $this->wpdb->get_var( 'SELECT COUNT(*) FROM ' . Has_Seeds_Migration::TABLE_NAME );
	}

	/** @testdox [INT] With migrate_on_version_change() set, booting creates the tables, calls up(), seeds and stores the version, with no activation hook. */
	public function test_migrates_on_first_boot(): void {
		$this->boot_module( '1.0.0' );

		$this->assertTrue( $this->table_exists( Hooks_Recording_Migration::TABLE_NAME ) );
		$this->assertTrue( $this->table_exists( Has_Seeds_Migration::TABLE_NAME ) );
		$this->assertSame( 1, Hooks_Recording_Migration::$up_calls );
		$this->assertSame( count( Has_Seeds_Migration::SEED_DATA ), $this->seed_count() );
		$this->assertSame( '1.0.0', \get_option( self::LOG_KEY . '_version' ) );
		$this->assertFalse( \get_option( self::LOG_KEY . '_lock' ), 'The lock should be released.' );
	}

	/** @testdox [INT] Without migrate_on_version_change(), booting does not run the migrations. */
	public function test_does_nothing_unless_opted_in(): void {
		$this->boot_module( false );

		$this->assertFalse( $this->table_exists( Hooks_Recording_Migration::TABLE_NAME ) );
		$this->assertSame( 0, Hooks_Recording_Migration::$up_calls );
		$this->assertFalse( \get_option( self::LOG_KEY . '_version' ) );
	}

	/** @testdox [INT] Booting again on the same version does not run the migrations again. */
	public function test_does_not_run_again_on_same_version(): void {
		$this->boot_module( '1.0.0' );
		$this->boot_module( '1.0.0' );

		$this->assertSame( 1, Hooks_Recording_Migration::$up_calls );
		$this->assertSame( count( Has_Seeds_Migration::SEED_DATA ), $this->seed_count() );
	}

	/** @testdox [INT] Booting on a new version runs the migrations again, without seeding a second time. */
	public function test_runs_again_on_version_change(): void {
		$this->boot_module( '1.0.0' );
		$this->boot_module( '1.1.0' );

		$this->assertSame( 2, Hooks_Recording_Migration::$up_calls );
		$this->assertSame( count( Has_Seeds_Migration::SEED_DATA ), $this->seed_count() );
		$this->assertSame( '1.1.0', \get_option( self::LOG_KEY . '_version' ) );
	}

	/** @testdox [INT] With no version passed, the App_Config version is used. */
	public function test_defaults_to_app_config_version(): void {
		$config = new App_Config();
		$this->boot_module( null, $config );

		$this->assertSame( $config->version(), \get_option( self::LOG_KEY . '_version' ) );
		$this->assertSame( 1, Hooks_Recording_Migration::$up_calls );
	}

	/** @testdox [INT] While another request holds the lock, the migrations are not run and the lock is left alone. */
	public function test_skips_while_locked(): void {
		$locked_at = (string) time();
		\add_option( self::LOG_KEY . '_lock', $locked_at, '', false );

		$this->boot_module( '1.0.0' );

		$this->assertSame( 0, Hooks_Recording_Migration::$up_calls );
		$this->assertFalse( \get_option( self::LOG_KEY . '_version' ) );
		$this->assertSame( $locked_at, \get_option( self::LOG_KEY . '_lock' ) );
	}

	/** @testdox [INT] If another request stored the new version after this one loaded its options, the migrations are not run again. */
	public function test_skips_when_another_request_already_migrated(): void {
		$this->boot_module( '1.0.0' );

		// Written straight to the table, so this request's options cache still says 1.0.0.
		$this->wpdb->update(
			$this->wpdb->options,
			array( 'option_value' => '1.1.0' ),
			array( 'option_name' => self::LOG_KEY . '_version' )
		);
		$this->assertSame( '1.0.0', \get_option( self::LOG_KEY . '_version' ) );

		$this->boot_module( '1.1.0' );

		$this->assertSame( 1, Hooks_Recording_Migration::$up_calls );
		$this->assertFalse( \get_option( self::LOG_KEY . '_lock' ), 'The lock should be released.' );
	}

	/** @testdox [INT] If a migration throws, the version is not stored and the lock is released, so the next request tries again. */
	public function test_failed_run_stores_no_version_and_releases_lock(): void {
		$container = $this->createMock( DI_Container::class );
		$container->method( 'create' )
			->willReturnCallback( fn( $class_name ) => new $class_name() );

		$module = new Perique_Migrations();
		$module->set_migration_log_key( self::LOG_KEY )
			->add_migration( Throws_On_Up_Migration::class )
			->migrate_on_version_change( '1.0.0' );

		try {
			$module->pre_boot( new App_Config(), $this->createMock( Hook_Loader::class ), $container );
			$this->fail( 'The exception from up() should not be swallowed.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'up failed', $e->getMessage() );
		}

		$this->assertFalse( \get_option( self::LOG_KEY . '_version' ) );
		$this->assertFalse( \get_option( self::LOG_KEY . '_lock' ) );
	}

	/** @testdox [INT] A lock left behind by a failed run is ignored once it is old enough. */
	public function test_runs_when_lock_is_stale(): void {
		\add_option( self::LOG_KEY . '_lock', (string) ( time() - 3600 ), '', false );

		$this->boot_module( '1.0.0' );

		$this->assertSame( 1, Hooks_Recording_Migration::$up_calls );
		$this->assertSame( '1.0.0', \get_option( self::LOG_KEY . '_version' ) );
		$this->assertFalse( \get_option( self::LOG_KEY . '_lock' ) );
	}
}
