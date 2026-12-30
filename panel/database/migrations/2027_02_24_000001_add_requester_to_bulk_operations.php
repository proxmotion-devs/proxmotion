<?php

declare(strict_types=1);

use App\Models\BulkOperation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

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

        // One retried before by someone else: the activity log knows who started it.
        DB::table('audit_logs')->join('bulk_operations', 'bulk_operations.id', '=', 'audit_logs.subject_id')
            ->where('audit_logs.action', 'server.bulk_started')->where('audit_logs.subject_type', (new BulkOperation)->getMorphClass())
            ->whereNotNull('audit_logs.user_id')->whereColumn('audit_logs.user_id', '!=', 'bulk_operations.user_id')
            ->get(['bulk_operations.id', 'audit_logs.user_id'])
            ->each(fn (object $started): int => DB::table('bulk_operations')->where('id', $started->id)->update(['requester_id' => $started->user_id]));
        $this->separate('requester_id');

        Schema::table('bulk_operations', function (Blueprint $table): void {
            $table->unique(['requester_id', 'request_uuid']);
            // The foreign key needs an index of its own once the unique one is gone.
            $table->index('user_id');
        });

        Schema::table('bulk_operations', function (Blueprint $table): void {
            $table->dropUnique(['user_id', 'request_uuid']);
        });
    }

    /** A form sent twice before this: each operation but the first gets an identifier of its own. */
    private function separate(string $owner): void
    {
        $seen = [];
        foreach (DB::table('bulk_operations')->whereNotNull($owner)->orderBy('id')->get(['id', $owner, 'request_uuid']) as $operation) {
            $key = $operation->{$owner}.':'.$operation->request_uuid;
            if (isset($seen[$key])) {
                DB::table('bulk_operations')->where('id', $operation->id)->update(['request_uuid' => (string) Str::uuid()]);
            }
            $seen[$key] = true;
        }
    }

    public function down(): void
    {
        $this->separate('user_id');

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
