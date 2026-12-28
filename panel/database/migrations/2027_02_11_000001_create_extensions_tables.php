<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array PERMISSIONS = ['extensions.view', 'extensions.manage'];

    public function up(): void
    {
        Schema::create('extensions', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 63)->unique();
            $table->string('name', 120);
            // The only key later versions may be signed with.
            $table->string('public_key', 44);
            $table->unsignedBigInteger('current_version_id')->nullable();
            $table->timestamps();
        });
        Schema::create('extension_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('extension_id')->constrained()->cascadeOnDelete();
            $table->string('version', 32);
            $table->char('digest', 64);
            $table->longText('manifest');
            $table->json('languages');
            $table->unsignedInteger('size');
            // The signed package itself, base64: panel backups carry it, and the files can be written again.
            $table->longText('package');
            $table->foreignId('installed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['extension_id', 'version']);
        });

        $this->change(fn (array $held): array => in_array('settings.manage', $held, true) ? array_unique([...$held, ...self::PERMISSIONS]) : $held);
    }

    public function down(): void
    {
        $this->change(fn (array $held): array => array_diff($held, self::PERMISSIONS));
        Schema::dropIfExists('extension_versions');
        Schema::dropIfExists('extensions');
    }

    /** @param Closure(array<int, string>): array<int, string> $change */
    private function change(Closure $change): void
    {
        // Owner always has every permission. Custom roles and individual overrides stay as they are.
        foreach (DB::table('roles')->where('is_system', true)->where('is_owner', false)->get() as $role) {
            $held = json_decode($role->permissions ?? '[]', true, 512, JSON_THROW_ON_ERROR);
            DB::table('roles')->where('id', $role->id)->update([
                'permissions' => json_encode(array_values($change($held)), JSON_THROW_ON_ERROR),
            ]);
        }
    }
};
