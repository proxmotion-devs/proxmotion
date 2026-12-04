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
        Schema::table('operating_systems', function (Blueprint $table) {
            $table->string('kernel_family', 16)->default('linux');
        });

        DB::table('operating_systems')->where('platform', 'windows')->update(['kernel_family' => 'windows']);
        DB::table('operating_systems')->where('platform', 'linux')
            ->where(fn ($systems) => $systems->where('slug', 'freebsd')->orWhere('slug', 'like', 'freebsd-%'))
            ->update(['kernel_family' => 'freebsd']);
    }

    public function down(): void
    {
        Schema::table('operating_systems', function (Blueprint $table) {
            $table->dropColumn('kernel_family');
        });
    }
};
