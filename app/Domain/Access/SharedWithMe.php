<?php

namespace App\Domain\Access;

use App\Models\Trip;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Facades\DB;

/**
 * The trips someone opened by their link (ShareLink) while signed in, so that they find them again. It
 * gives no access: a trip is on the list only while the link they opened works, and until they join it.
 */
final class SharedWithMe
{
    private const TABLE = 'shared_trips';

    public static function remember(User $user, Trip $trip): void
    {
        DB::table(self::TABLE)->upsert(['user_id' => $user->id, 'trip_id' => $trip->id, 'share_hash' => $trip->share_hash], ['user_id', 'trip_id'], ['share_hash']);
    }

    /** Off their list. Opening the link again puts it back. False when it was not there. */
    public static function forget(User $user, string $trip): bool
    {
        return DB::table(self::TABLE)->where(['user_id' => $user->id, 'trip_id' => $trip])->delete() > 0;
    }

    /** @return Builder<Trip> */
    public static function of(User $user): Builder
    {
        return Trip::query()
            ->whereExists(fn (Query $opened) => $opened->from(self::TABLE)->where('user_id', $user->id)
                ->whereColumn('trip_id', 'trips.id')->whereColumn(self::TABLE.'.share_hash', 'trips.share_hash'))
            ->whereDoesntHave('memberships', fn (Builder $m) => $m->where('user_id', $user->id));
    }
}
