<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_histories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUlid('trip_id')->nullable()->constrained()->cascadeOnDelete();
            // The working inbox is pruned separately, after 30 days.
            $table->ulid('forwarded_email_id')->nullable()->unique();
            $table->string('operation', 80);
            $table->string('outcome', 80);
            $table->longText('payload')->nullable();
            $table->timestamp('created_at')->index();
            $table->index(['trip_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_histories');
    }
};
