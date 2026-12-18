<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SweepIndexesMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_sweep_indexes_and_backup_storage_column_exist(): void
    {
        $this->assertTrue(Schema::hasIndex('usage_violations', ['resolved_at']));
        $this->assertTrue(Schema::hasIndex('server_moves', ['status', 'settling_at']));
        $this->assertTrue(Schema::hasIndex('servers', ['status', 'terminated_at']));

        $column = collect(Schema::getColumns('backups'))->firstWhere('name', 'storage');
        $this->assertNotNull($column);
    }
}
