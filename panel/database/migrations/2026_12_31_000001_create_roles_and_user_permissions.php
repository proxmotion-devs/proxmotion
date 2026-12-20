<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Roles and per-user permissions (docs/adr/0067 §1). Every existing user
 * becomes an Owner with unrestricted scope, so upgrading changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name')->unique();
            $table->text('description')->nullable();
            $table->json('permissions')->nullable();
            $table->boolean('is_system')->default(false);
            $table->boolean('is_owner')->default(false);
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('role_id')->nullable()->after('locale')->constrained()->nullOnDelete();
            $table->json('permissions_allow')->nullable()->after('role_id');
            $table->json('permissions_deny')->nullable()->after('permissions_allow');
            $table->boolean('scope_all')->default(false)->after('permissions_deny');
            $table->unsignedInteger('access_version')->default(0)->after('scope_all');
        });

        Role::ensureBuiltIn();

        DB::table('users')->update([
            'role_id' => Role::owner()->id,
            'scope_all' => true,
        ]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('role_id');
            $table->dropColumn(['permissions_allow', 'permissions_deny', 'scope_all', 'access_version']);
        });
        Schema::dropIfExists('roles');
    }
};
