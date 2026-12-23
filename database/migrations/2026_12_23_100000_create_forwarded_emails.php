<?php

use App\Domain\Mail\TripAddress;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trips', function (Blueprint $table): void {
            $table->string('mail_token', 32)->nullable()->unique();
        });
        foreach (DB::table('trips')->whereNull('mail_token')->pluck('id') as $id) {
            DB::table('trips')->where('id', $id)->update(['mail_token' => TripAddress::newToken()]);
        }

        Schema::create('forwarded_emails', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('trip_id')->constrained('trips')->cascadeOnDelete();
            // One row per message and trip, so a delivery the mail provider repeats changes nothing.
            $table->char('source_key', 64)->unique();
            // Whose rights its plans are saved with: the sender, or whoever approved it.
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('from_address', 320);
            $table->string('subject', 255);
            $table->string('status', 12);
            $table->string('note', 500)->nullable();
            // Encrypted. The content goes once the email has been read.
            $table->longText('content')->nullable();
            $table->longText('changes')->nullable();
            $table->timestamps();
            $table->index(['trip_id', 'status']);
            $table->index('updated_at');
        });

        Schema::create('ai_keys', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->string('provider', 12);
            $table->text('key');
            $table->timestamps();
        });

        Schema::create('ai_spend', function (Blueprint $table): void {
            $table->char('month', 7)->primary();
            $table->unsignedBigInteger('cost_micros')->default(0);
            $table->unsignedInteger('requests')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['ai_spend', 'ai_keys', 'forwarded_emails'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('trips', function (Blueprint $table): void {
            $table->dropUnique(['mail_token']);
            $table->dropColumn('mail_token');
        });
    }
};
