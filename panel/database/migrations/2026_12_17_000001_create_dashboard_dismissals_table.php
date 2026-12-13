<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Items of the dashboard's "Needs attention" an administrator chose to
     * ignore, with what they were at the time: an item comes back as soon as
     * what it counts changes (App\Domain\Dashboard\Attention).
     */
    public function up(): void
    {
        Schema::create('dashboard_dismissals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('item', 40);
            $table->string('signature', 64);
            $table->timestamps();

            $table->unique(['user_id', 'item']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dashboard_dismissals');
    }
};
