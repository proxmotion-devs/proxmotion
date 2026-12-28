<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table) {
            // Even an empty first reading establishes a baseline.
            $table->timestamp('pools_read_at')->nullable();
        });

        $mysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
        Schema::create('node_pools', function (Blueprint $table) use ($mysql) {
            $table->id();
            $table->foreignId('node_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 24);
            // NULL would allow duplicate keys. Only thin pools have a parent group.
            $group = $table->string('volume_group', 128)->default('');
            $name = $table->string('name', 512);
            if ($mysql) {
                $group->charset('utf8mb4')->collation('utf8mb4_bin');
                $name->charset('utf8mb4')->collation('utf8mb4_bin');
            }
            // At most 2664 bytes with utf8mb4. Paths and LVM names are case sensitive.
            $table->unique(['node_id', 'kind', 'volume_group', 'name'], 'node_pools_identity');
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->unsignedBigInteger('used_bytes')->nullable();
            $table->unsignedBigInteger('metadata_size_bytes')->nullable();
            $table->unsignedBigInteger('metadata_used_bytes')->nullable();
            $table->json('devices');
            $table->json('details');
            $table->json('storages')->nullable();
            $table->string('health', 16)->default('unknown');
            $table->json('health_problems')->nullable();
            $table->boolean('is_present')->default(true);
            $table->timestamp('missing_since')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('node_pools');
        Schema::table('nodes', function (Blueprint $table) {
            $table->dropColumn('pools_read_at');
        });
    }
};
