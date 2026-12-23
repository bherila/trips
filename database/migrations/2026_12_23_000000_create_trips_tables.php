<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trips', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('title', 120);
            $table->string('traveler', 80);
            $table->string('destination', 120)->nullable();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->boolean('show_confirmations')->default(false);
            $table->boolean('show_prices')->default(false);
            $table->foreignId('created_by_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('merged_trips', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('title', 120);
            $table->foreignId('created_by_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('merged_trip_trip', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('merged_trip_id')->constrained('merged_trips')->cascadeOnDelete();
            $table->foreignUlid('trip_id')->constrained('trips')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['merged_trip_id', 'trip_id']);
        });

        // Who may open a trip or a merged trip. A row without a user is an invitation that
        // waits for someone to sign in with that proven address.
        Schema::create('memberships', function (Blueprint $table): void {
            $table->id();
            $table->string('shareable_type', 20);
            $table->ulid('shareable_id');
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('email', 254);
            $table->string('role', 10);
            $table->foreignId('invited_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('joined_at')->nullable();
            // Someone without an account: the identity provider's invitation, never its link.
            $table->unsignedBigInteger('provider_invitation_id')->nullable();
            $table->string('invitation_status', 10)->nullable();
            $table->timestamps();
            $table->unique(['shareable_type', 'shareable_id', 'email']);
            $table->index(['user_id', 'shareable_type']);
            $table->index('email');
        });

        Schema::create('plans', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            // Exactly one of the two: a traveler's own plan, or one that belongs to the group.
            $table->foreignUlid('trip_id')->nullable()->constrained('trips')->cascadeOnDelete();
            $table->foreignUlid('merged_trip_id')->nullable()->constrained('merged_trips')->cascadeOnDelete();
            $table->string('kind', 12);
            $table->string('title', 160);
            $table->dateTime('starts_local');
            $table->boolean('start_has_time')->default(true);
            $table->string('start_zone', 64);
            $table->dateTime('starts_at');
            $table->dateTime('ends_local')->nullable();
            $table->boolean('end_has_time')->default(false);
            $table->string('end_zone', 64)->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->string('start_place', 160)->nullable();
            $table->string('end_place', 160)->nullable();
            $table->string('provider', 80)->nullable();
            $table->text('confirmation')->nullable();
            $table->unsignedInteger('price_cents')->nullable();
            $table->char('currency', 3)->nullable();
            $table->text('notes')->nullable();
            // A ride moves with the flight or train it serves: its arrival (end) or departure (start).
            $table->foreignUlid('follows_plan_id')->nullable()->constrained('plans')->nullOnDelete();
            $table->string('follows_edge', 5)->nullable();
            // How long after (or, negative, before) that arrival or departure the ride starts.
            $table->smallInteger('follows_minutes')->nullable();
            $table->boolean('ride_not_needed')->default(false);
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['trip_id', 'starts_at']);
            $table->index(['merged_trip_id', 'starts_at']);
        });

        // Whose trips a ride or a shared plan includes. A shared plan with none is for everyone.
        Schema::create('plan_travelers', function (Blueprint $table): void {
            $table->foreignUlid('plan_id')->constrained('plans')->cascadeOnDelete();
            $table->foreignUlid('trip_id')->constrained('trips')->cascadeOnDelete();
            $table->primary(['plan_id', 'trip_id']);
            $table->index('trip_id');
        });

        Schema::create('comments', function (Blueprint $table): void {
            $table->id();
            $table->string('commentable_type', 20);
            $table->ulid('commentable_id');
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->timestamps();
            $table->index(['commentable_type', 'commentable_id', 'id']);
        });
    }

    public function down(): void
    {
        foreach (['comments', 'plan_travelers', 'plans', 'memberships', 'merged_trip_trip', 'merged_trips', 'trips'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
