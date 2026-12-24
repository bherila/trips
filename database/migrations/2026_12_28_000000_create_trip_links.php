<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Links an owner shares themselves, each to bring one person onto a trip. The identity
        // provider decides whether one still works; BWH\Auth\Invitations\HasInviteLink keeps the copy.
        Schema::create('trip_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('trip_id')->constrained('trips')->cascadeOnDelete();
            $table->string('role', 10);
            // Who it is for, when the owner said: they become this traveler.
            $table->foreignUlid('traveler_id')->nullable()->constrained('travelers')->nullOnDelete();
            $table->foreignId('created_by_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('joined_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('provider_link_id')->unique();
            $table->char('code_hash', 64)->unique();
            $table->text('code')->nullable();
            $table->text('provider_url')->nullable();
            $table->string('status', 16)->default('active');
            $table->dateTime('expires_at');
            $table->dateTime('status_checked_at')->nullable();
            $table->dateTime('joined_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trip_links');
    }
};
