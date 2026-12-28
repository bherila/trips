<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Trips someone opened by their link while signed in (App\Domain\Access\SharedWithMe).
        Schema::create('shared_trips', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('trip_id')->constrained()->cascadeOnDelete();
            // Which link it was: a later one is not theirs until they open it.
            $table->char('share_hash', 64);
            $table->unique(['user_id', 'trip_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shared_trips');
    }
};
