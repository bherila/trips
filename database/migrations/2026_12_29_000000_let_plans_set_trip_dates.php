<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A trip without dates of its own takes them from its plans. Existing trips keep the dates they have. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trips', function (Blueprint $table): void {
            $table->date('starts_on')->nullable()->change();
            $table->date('ends_on')->nullable()->change();
        });
    }

    public function down(): void
    {
        foreach (DB::table('trips')->whereNull('starts_on')->get(['id', 'created_at']) as $trip) {
            $plans = DB::table('plans')->where('trip_id', $trip->id);
            $first = substr((string) ((clone $plans)->min('starts_local') ?? $trip->created_at), 0, 10);
            $last = substr((string) max((clone $plans)->max('starts_local'), (clone $plans)->max('ends_local'), $first), 0, 10);
            DB::table('trips')->where('id', $trip->id)->update(['starts_on' => $first, 'ends_on' => $last]);
        }
        Schema::table('trips', function (Blueprint $table): void {
            $table->date('starts_on')->nullable(false)->change();
            $table->date('ends_on')->nullable(false)->change();
        });
    }
};
