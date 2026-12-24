<?php

declare(strict_types=1);

/**
 * Fixture migration whose up() hook always throws.
 *
 * @package PinkCrab\Perique\Migration
 * @author Glynn Quelch glynn@pinkcrab.co.uk
 */

namespace PinkCrab\Perique\Migration\Tests\Fixtures;

use PinkCrab\Perique\Migration\Migration;
use PinkCrab\Table_Builder\Schema;

class Throws_On_Up_Migration extends Migration {

	public const TABLE_NAME = 'throws_on_up_migration';

	protected function table_name(): string {
		return self::TABLE_NAME;
	}

	public function schema( Schema $schema_config ): void {
		$schema_config->column( 'id' )->unsigned_int( 11 )->auto_increment();
		$schema_config->index( 'id' )->primary();
	}

	public function up(): void {
		throw new \RuntimeException( 'up failed' );
	}
}
