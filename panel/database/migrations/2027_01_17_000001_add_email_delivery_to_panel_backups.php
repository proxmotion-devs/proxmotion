<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('panel_backups', function (Blueprint $table): void {
            $table->uuid('email_id')->nullable();
            $table->string('email_status', 16)->nullable();
            $table->string('email_error')->nullable();
            $table->timestamp('email_sent_at')->nullable();
            $table->timestamp('email_notice_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('panel_backups', function (Blueprint $table): void {
            $table->dropColumn(['email_id', 'email_status', 'email_error', 'email_sent_at', 'email_notice_at']);
        });
    }
};
