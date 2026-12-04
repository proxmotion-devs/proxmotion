<?php

use App\Enums\GuestType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['packages', 'servers'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('guest_type', 8)->default(GuestType::Qemu->value);
            });
        }

        Schema::table('nodes', function (Blueprint $table) {
            $table->boolean('lxc_provisioning_enabled')->default(false);
        });

        Schema::create('lxc_template_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('os_template_id')->constrained()->cascadeOnDelete();
            $table->foreignId('node_id')->constrained()->cascadeOnDelete();
            $table->string('volume_id');
            $table->unique(['os_template_id', 'node_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lxc_template_sources');

        Schema::table('nodes', function (Blueprint $table) {
            $table->dropColumn('lxc_provisioning_enabled');
        });

        foreach (['packages', 'servers'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('guest_type');
            });
        }
    }
};
