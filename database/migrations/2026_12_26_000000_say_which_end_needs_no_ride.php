<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** "No ride needed" was one flag for a flight. Both ends can now have a ride, so each has its own. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->boolean('no_ride_before')->default(false);
            $table->boolean('no_ride_after')->default(false);
        });

        // The old flag meant the end where the trip is: after the flight there, before the one home.
        // Its column stays, unused, so the release before this one still runs.
        $rows = DB::table('plans')->join('trips', 'trips.id', '=', 'plans.trip_id')->where('plans.ride_not_needed', true)
            ->get(['plans.id', 'plans.starts_local', 'trips.starts_on', 'trips.ends_on']);
        foreach ($rows as $row) {
            $leaves = Carbon::parse((string) $row->starts_local);
            $there = abs(Carbon::parse((string) $row->starts_on)->diffInDays($leaves)) <= abs(Carbon::parse((string) $row->ends_on)->diffInDays($leaves));
            DB::table('plans')->where('id', $row->id)->update([$there ? 'no_ride_after' : 'no_ride_before' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->dropColumn(['no_ride_before', 'no_ride_after']);
        });
    }
};
