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
        Schema::table('extensions', function (Blueprint $table): void {
            $table->json('module_nodes')->nullable();
        });
        Schema::table('module_values', function (Blueprint $table): void {
            // Shared values have no reliable author. Keep them outside every user's namespace.
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unique(['extension_id', 'user_id', 'key_hash']);
        });
        Schema::table('module_values', function (Blueprint $table): void {
            $table->dropUnique(['extension_id', 'key_hash']);
        });
    }

    public function down(): void
    {
        // Never turn a private value into a shared one.
        if (DB::table('module_values')->whereNotNull('user_id')->exists()) {
            throw new RuntimeException('Restore a pre-upgrade backup to roll back private module storage.');
        }
        Schema::table('module_values', function (Blueprint $table): void {
            $table->unique(['extension_id', 'key_hash']);
            $table->dropUnique(['extension_id', 'user_id', 'key_hash']);
            $table->dropConstrainedForeignId('user_id');
        });
        Schema::table('extensions', function (Blueprint $table): void {
            $table->dropColumn('module_nodes');
        });
    }
};
