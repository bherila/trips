<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trip_parts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('trip_id')->constrained('trips')->cascadeOnDelete();
            $table->string('name', 60);
            // Both or neither.
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->timestamps();
        });

        // Who is on it. A part with none is for everyone, as a plan is.
        Schema::create('trip_part_travelers', function (Blueprint $table): void {
            $table->foreignUlid('trip_part_id')->constrained('trip_parts')->cascadeOnDelete();
            $table->foreignUlid('traveler_id')->constrained('travelers')->cascadeOnDelete();
            $table->primary(['trip_part_id', 'traveler_id']);
            $table->index('traveler_id');
        });

        Schema::table('plans', function (Blueprint $table): void {
            // Only when someone chose it. Otherwise its days and people say (resources/js/trips/parts.ts).
            $table->foreignUlid('part_id')->nullable()->constrained('trip_parts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('part_id');
        });
        Schema::dropIfExists('trip_part_travelers');
        Schema::dropIfExists('trip_parts');
    }
};
