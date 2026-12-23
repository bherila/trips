<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row at most: the site's own key, for people without one.
        Schema::create('shared_ai_key', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('provider', 12);
            $table->text('key');
            $table->unsignedInteger('daily_limit_cents');
            $table->timestamps();
        });

        // What each person spent with it, in millionths of a dollar.
        Schema::create('ai_spend', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('day');
            $table->unsignedBigInteger('cost_micros')->default(0);
            $table->primary(['user_id', 'day']);
            $table->index('day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_spend');
        Schema::dropIfExists('shared_ai_key');
    }
};
