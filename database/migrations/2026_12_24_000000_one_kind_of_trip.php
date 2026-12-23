<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * One kind of trip, with any number of travelers, replaces a trip per traveler plus group trips
 * that lined them up. Existing trips keep their one traveler.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('merged_trips')->exists()) {
            throw new RuntimeException('This database has group trips, which this migration cannot convert. Delete them first; the trips in them are kept.');
        }
        $members = DB::table('memberships')->where('shareable_type', 'trip')->orderBy('id')->get();
        $comments = DB::table('comments')->where('commentable_type', 'trip')->orderBy('id')->get();

        Schema::drop('memberships');
        // Who may open a trip. A row without a user is an invitation that waits for someone to sign
        // in with that proven address.
        Schema::create('memberships', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('trip_id')->constrained('trips')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('email', 254);
            $table->string('role', 10);
            $table->foreignId('invited_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('joined_at')->nullable();
            // Someone without an account: the identity provider's invitation, never its link.
            $table->unsignedBigInteger('provider_invitation_id')->nullable();
            $table->string('invitation_status', 10)->nullable();
            $table->timestamps();
            $table->unique(['trip_id', 'email']);
            $table->index('email');
        });
        foreach ($members as $row) {
            DB::table('memberships')->insert(['trip_id' => $row->shareable_id] + self::without($row, 'shareable_id', 'shareable_type'));
        }

        Schema::drop('comments');
        Schema::create('comments', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('trip_id')->constrained('trips')->cascadeOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->timestamps();
        });
        foreach ($comments as $row) {
            DB::table('comments')->insert(['trip_id' => $row->commentable_id] + self::without($row, 'commentable_id', 'commentable_type'));
        }

        // Someone who is going, whether or not they can open the trip here.
        Schema::create('travelers', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('trip_id')->constrained('trips')->cascadeOnDelete();
            $table->foreignId('membership_id')->nullable()->unique()->constrained('memberships')->nullOnDelete();
            $table->string('name', 80);
            // Only when they are not there for the whole trip.
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->timestamps();
        });

        Schema::drop('plan_travelers');
        // Who a plan is for. A plan with none is for everyone.
        Schema::create('plan_travelers', function (Blueprint $table): void {
            $table->foreignUlid('plan_id')->constrained('plans')->cascadeOnDelete();
            $table->foreignUlid('traveler_id')->constrained('travelers')->cascadeOnDelete();
            $table->primary(['plan_id', 'traveler_id']);
        });
        foreach (DB::table('trips')->get() as $trip) {
            $id = (string) Str::ulid();
            DB::table('travelers')->insert([
                'id' => $id, 'trip_id' => $trip->id, 'name' => $trip->traveler, 'created_at' => now(), 'updated_at' => now(),
                'membership_id' => DB::table('memberships')->where('trip_id', $trip->id)->where('role', 'owner')->value('id'),
            ]);
            $theirs = DB::table('plans')->where('trip_id', $trip->id)->whereNotIn('kind', ['lodging', 'event'])->pluck('id');
            DB::table('plan_travelers')->insert($theirs->map(fn ($plan): array => ['plan_id' => $plan, 'traveler_id' => $id])->all());
        }

        // The foreign key goes before the index it uses.
        Schema::table('plans', fn (Blueprint $table) => $table->dropForeign(['merged_trip_id']));
        Schema::table('plans', function (Blueprint $table): void {
            $table->dropIndex(['merged_trip_id', 'starts_at']);
            $table->dropColumn('merged_trip_id');
        });
        Schema::table('plans', fn (Blueprint $table) => $table->foreignUlid('trip_id')->nullable(false)->change());
        Schema::table('trips', fn (Blueprint $table) => $table->dropColumn('traveler'));
        Schema::drop('merged_trip_trip');
        Schema::drop('merged_trips');
    }

    public function down(): void
    {
        throw new RuntimeException('Trips with several travelers cannot be turned back into one trip each. Restore a backup instead.');
    }

    /** @return array<string, mixed> */
    private static function without(object $row, string ...$columns): array
    {
        return array_diff_key((array) $row, array_flip($columns));
    }
};
