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
        Schema::create('extension_publishers', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 63);
            $table->string('public_key', 44)->unique();
            // Neither: known only from an extension the catalog approved.
            $table->timestamp('trusted_at')->nullable();
            $table->foreignId('trusted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();
        });
        // One row: the catalog as it was downloaded, with its signature.
        Schema::create('extension_catalogs', function (Blueprint $table): void {
            $table->id();
            $table->longText('content')->nullable();
            $table->text('signature')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->boolean('failed')->default(false);
            $table->timestamps();
        });

        // An Owner accepted the publisher of whatever is installed already.
        foreach (DB::table('extensions')->leftJoin('extension_versions', 'extension_versions.id', '=', 'extensions.current_version_id')
            ->orderBy('extensions.id')->get(['extensions.key', 'extensions.public_key', 'extensions.created_at', 'extension_versions.manifest', 'extension_versions.installed_by']) as $row) {
            $manifest = json_decode((string) $row->manifest, true);
            DB::table('extension_publishers')->insertOrIgnore([
                'name' => is_array($manifest) && is_string($manifest['publisher'] ?? null) ? $manifest['publisher'] : $row->key,
                'public_key' => $row->public_key, 'trusted_at' => $row->created_at, 'trusted_by' => $row->installed_by,
                'created_at' => $row->created_at, 'updated_at' => $row->created_at,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('extension_catalogs');
        Schema::dropIfExists('extension_publishers');
    }
};
