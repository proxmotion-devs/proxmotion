<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The places a move came from and went to.
     *
     * @var array<string, string>
     */
    private const COLUMNS = [
        'source_location_id' => 'locations',
        'source_cluster_id' => 'clusters',
        'source_node_id' => 'nodes',
        'target_location_id' => 'locations',
        'target_cluster_id' => 'clusters',
        'target_node_id' => 'nodes',
    ];

    /**
     * Deleting a cluster, node or location took the moves from or to it with
     * it: a running move lost its row, its tasks their link to it, and the
     * addresses it held for the server went back to the pool (docs/adr/0037).
     * They are kept now; the panel refuses such a delete before it reaches
     * the database.
     */
    public function up(): void
    {
        $this->replace(fn (Blueprint $table, string $column, string $on) => $table->foreign($column)->references('id')->on($on)->restrictOnDelete());
    }

    public function down(): void
    {
        $this->replace(fn (Blueprint $table, string $column, string $on) => $table->foreign($column)->references('id')->on($on)->cascadeOnDelete());
    }

    /**
     * @param  callable(Blueprint, string, string): mixed  $add
     */
    private function replace(callable $add): void
    {
        Schema::table('server_moves', function (Blueprint $table) {
            foreach (array_keys(self::COLUMNS) as $column) {
                $table->dropForeign([$column]);
            }
        });

        Schema::table('server_moves', function (Blueprint $table) use ($add) {
            foreach (self::COLUMNS as $column => $on) {
                $add($table, $column, $on);
            }
        });
    }
};
