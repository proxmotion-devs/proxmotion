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
        Schema::table('storages', function (Blueprint $table): void {
            $table->string('reader')->default('none');
            $table->text('reader_config')->nullable();
        });
        Schema::table('packages', fn (Blueprint $table) => $table->json('backup_targets')->nullable());

        Schema::create('backup_targets', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name');
            $table->string('type');
            $table->text('config');
            $table->boolean('is_active');
            $table->boolean('customers');
            $table->unsignedInteger('retention_days')->nullable();
            $table->timestamps();
        });
        Schema::create('backup_exports', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('backup_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('backup_target_id')->constrained();
            $table->foreignId('server_id')->constrained();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('api_token_id')->nullable();
            $table->string('status')->index();
            $table->unsignedBigInteger('bytes_done')->default(0);
            $table->unsignedBigInteger('size_bytes');
            $table->string('sha256', 64)->nullable();
            $table->longText('checkpoint')->nullable();
            $table->string('error')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });
        Schema::create('backup_downloads', function (Blueprint $table): void {
            $table->string('digest', 64)->primary();
            $table->foreignId('backup_id')->constrained()->cascadeOnDelete();
            $table->foreignId('backup_export_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('server_id');
            $table->unsignedBigInteger('billing_system_id')->nullable();
            $table->unsignedBigInteger('api_token_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamp('pinned_until')->nullable();
        });
        $this->permissions(true);
    }

    public function down(): void
    {
        $this->permissions(false);
        Schema::dropIfExists('backup_downloads');
        Schema::dropIfExists('backup_exports');
        Schema::dropIfExists('backup_targets');
        Schema::table('packages', fn (Blueprint $table) => $table->dropColumn('backup_targets'));
        Schema::table('storages', fn (Blueprint $table) => $table->dropColumn(['reader', 'reader_config']));
    }

    private function permissions(bool $add): void
    {
        foreach (['System administrator', 'Read only', 'Auditor'] as $name) {
            $grants = ['backup_targets.view'];
            if ($name === 'System administrator') {
                array_push($grants, 'backup_targets.manage', 'servers.backups.download', 'servers.backups.export');
            }
            $role = DB::table('roles')->where('name', $name)->where('is_system', true)->where('is_owner', false)->first();
            if ($role) {
                $held = json_decode($role->permissions, true) ?: [];
                DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode(array_values($add ? array_unique([...$held, ...$grants]) : array_diff($held, $grants)))]);
            }
        }
    }
};
