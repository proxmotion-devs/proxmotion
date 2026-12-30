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
        // Who sent the form. A retry gives the operation to another administrator (user_id),
        // and the form sent again would then have started everything a second time.
        Schema::table('bulk_operations', function (Blueprint $table): void {
            $table->foreignId('requester_id')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
        });

        DB::table('bulk_operations')->update(['requester_id' => DB::raw('user_id')]);

        Schema::table('bulk_operations', function (Blueprint $table): void {
            $table->unique(['requester_id', 'request_uuid']);
            // The foreign key needs an index of its own once the unique one is gone.
            $table->index('user_id');
        });

        Schema::table('bulk_operations', function (Blueprint $table): void {
            $table->dropUnique(['user_id', 'request_uuid']);
        });
    }

    public function down(): void
    {
        Schema::table('bulk_operations', function (Blueprint $table): void {
            $table->unique(['user_id', 'request_uuid']);
            $table->dropIndex(['user_id']);
            $table->dropForeign(['requester_id']);
        });

        Schema::table('bulk_operations', function (Blueprint $table): void {
            $table->dropUnique(['requester_id', 'request_uuid']);
            $table->dropColumn('requester_id');
        });
    }
};
