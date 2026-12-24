<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table): void {
            $table->boolean('ride_emails')->default(true);
            // Their rides as they last knew them, while an email about changes waits.
            $table->mediumText('ride_news')->nullable();
            // The secret part of this person's calendar address for the trip, and how it is looked up.
            $table->text('calendar_token')->nullable();
            $table->char('calendar_hash', 64)->nullable()->unique();
        });
        // Emailed replies that became comments, kept when the comment is deleted.
        Schema::create('posted_replies', function (Blueprint $table): void {
            $table->char('source_key', 64)->primary();
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('posted_replies');
        Schema::table('memberships', function (Blueprint $table): void {
            $table->dropUnique(['calendar_hash']);
            $table->dropColumn(['ride_emails', 'ride_news', 'calendar_token', 'calendar_hash']);
        });
    }
};
