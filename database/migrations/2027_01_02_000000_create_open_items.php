<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What nobody has decided yet. It becomes a plan once someone does.
        Schema::create('open_items', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('trip_id')->constrained('trips')->cascadeOnDelete();
            $table->string('title', 160);
            $table->string('kind', 16)->nullable();
            $table->string('notes', 1000)->nullable();
            $table->foreignUlid('part_id')->nullable()->constrained('trip_parts')->nullOnDelete();
            $table->timestamps();
        });

        // Whose it is. With none it is for everyone, as a plan is.
        Schema::create('open_item_travelers', function (Blueprint $table): void {
            $table->foreignUlid('open_item_id')->constrained('open_items')->cascadeOnDelete();
            $table->foreignUlid('traveler_id')->constrained('travelers')->cascadeOnDelete();
            $table->primary(['open_item_id', 'traveler_id']);
            $table->index('traveler_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('open_item_travelers');
        Schema::dropIfExists('open_items');
    }
};
