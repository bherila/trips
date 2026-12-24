<?php

namespace App\Domain\Trips;

use App\Domain\Plans\Airports;
use App\Domain\Plans\PlanKind;
use App\Models\Plan;
use App\Models\Traveler;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/** The airports of someone's own flights, for the plan form to suggest: on trips they can open, the latest first. */
final class RecentAirports
{
    private const FLIGHTS = 20;

    private const MAX = 8;

    /** @return list<string> their codes */
    public static function of(User $user): array
    {
        $them = fn (): Builder => Traveler::query()->join('memberships', 'memberships.id', '=', 'travelers.membership_id')->where('memberships.user_id', $user->id);
        $flights = Plan::query()
            ->where('kind', PlanKind::Flight)
            ->whereIn('trip_id', Trip::query()->sharedWith($user)->select('id'))
            ->where(fn (Builder $mine) => $mine->where('created_by_id', $user->id)
                ->orWhereHas('travelers', fn (Builder $t) => $t->whereIn('travelers.id', $them()->select('travelers.id')))
                // No travelers means everyone who is going.
                ->orWhere(fn (Builder $all) => $all->whereDoesntHave('travelers')->whereIn('trip_id', $them()->select('travelers.trip_id'))))
            ->latest('id')->limit(self::FLIGHTS)->get(['id', 'start_place', 'end_place']);
        $codes = [];
        foreach ($flights as $flight) {
            foreach ([$flight->start_place, $flight->end_place] as $place) {
                $code = Airports::code($place);
                if ($code !== null && Airports::zone($code) !== null && ! in_array($code, $codes, true)) {
                    $codes[] = $code;
                }
            }
        }

        return array_slice($codes, 0, self::MAX);
    }
}
