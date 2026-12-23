<?php

namespace App\Domain\Merged;

use App\Models\Plan;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Trips that share a merged trip. A ride on someone's own trip may only carry its companions. */
final class Companions
{
    /** @return Collection<int, mixed> trip ids */
    public static function of(string $tripId): Collection
    {
        return DB::table('merged_trip_trip')
            ->whereIn('merged_trip_id', DB::table('merged_trip_trip')->select('merged_trip_id')->where('trip_id', $tripId))
            ->where('trip_id', '!=', $tripId)
            ->pluck('trip_id');
    }

    /**
     * Call after trips leave a merged trip. Takes people out of rides, theirs or others', that no
     * longer share one. The ride stays, but stops moving with a flight its driver can no longer see.
     *
     * @param  list<string>  $tripIds
     */
    public static function dropLost(array $tripIds): void
    {
        $lost = DB::table('plan_travelers as rider')
            ->join('plans as ride', 'ride.id', '=', 'rider.plan_id')
            ->leftJoin('plans as followed', 'followed.id', '=', 'ride.follows_plan_id')
            ->whereNotNull('ride.trip_id')
            ->where(fn (Builder $q) => $q->whereIn('ride.trip_id', $tripIds)->orWhereIn('rider.trip_id', $tripIds))
            ->whereNotExists(fn (Builder $q) => $q->from('merged_trip_trip as a')
                ->join('merged_trip_trip as b', 'b.merged_trip_id', '=', 'a.merged_trip_id')
                ->whereColumn('a.trip_id', 'ride.trip_id')->whereColumn('b.trip_id', 'rider.trip_id'))
            ->get(['rider.plan_id', 'rider.trip_id', 'followed.trip_id as followed_trip_id']);

        foreach ($lost as $row) {
            DB::table('plan_travelers')->where('plan_id', $row->plan_id)->where('trip_id', $row->trip_id)->delete();
            if ($row->followed_trip_id === $row->trip_id) {
                Plan::query()->whereKey($row->plan_id)->update(['follows_plan_id' => null, 'follows_edge' => null, 'follows_minutes' => null]);
            }
        }
    }
}
