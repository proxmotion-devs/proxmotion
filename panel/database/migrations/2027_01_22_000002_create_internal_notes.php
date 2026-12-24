<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array PERMISSIONS = ['notes.manage' => 'servers.power.start', 'notes.delete' => 'servers.terminate'];

    public function up(): void
    {
        // Staff notes on servers, nodes and clusters (docs/adr/0091).
        Schema::create('internal_notes', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->morphs('subject');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // Kept when the administrator is deleted.
            $table->string('author');
            $table->text('body');
            $table->boolean('is_pinned')->default(false);
            $table->string('edited_by')->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->timestamps();
        });

        $this->grant(true);
    }

    public function down(): void
    {
        $this->grant(false);
        Schema::dropIfExists('internal_notes');
    }

    /** Built-in roles that work on servers may write notes, those that delete servers may delete them. */
    private function grant(bool $grant): void
    {
        foreach (DB::table('roles')->where('is_system', true)->where('is_owner', false)->get() as $role) {
            $held = json_decode($role->permissions ?? '[]', true, 512, JSON_THROW_ON_ERROR);
            $permissions = array_diff($held, array_keys(self::PERMISSIONS));

            foreach ($grant ? self::PERMISSIONS : [] as $permission => $with) {
                if (in_array($with, $held, true) || ($permission === 'notes.manage' && in_array('servers.addresses', $held, true))) {
                    $permissions[] = $permission;
                }
            }

            DB::table('roles')->where('id', $role->id)->update([
                'permissions' => json_encode(array_values($permissions), JSON_THROW_ON_ERROR),
            ]);
        }
    }
};
