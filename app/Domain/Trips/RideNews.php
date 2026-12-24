<?php

namespace App\Domain\Trips;

use App\Domain\Access\Viewer;
use App\Domain\Plans\PlanKind;
use App\Domain\Plans\PlanPresenter;
use App\Jobs\EmailAboutRides;
use App\Models\Membership;
use App\Models\Plan;
use App\Models\Trip;
use App\Models\User;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Tells the driver and the passengers of a ride when it is new, changed or gone. Whatever may change
 * a ride, also by moving its flight, runs inside watch(). Several changes in a few minutes are one
 * email, and none is sent when a ride is as it was before them.
 *
 * @phpstan-type RideArray array{title: string, when: string, zone: string, places: string|null, by: string|null, travelers: list<string>, names: string, over: string}
 * @phpstan-type Change array{was: RideArray|null, now: RideArray|null}
 */
final class RideNews
{
    /** What makes it news. A new title alone does not. */
    private const COUNTS = ['when', 'zone', 'places', 'by', 'travelers'];

    /**
     * Does this in a transaction with the trip locked, and tells everyone but the person who did it.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function watch(User $actor, Trip $trip, Closure $work): mixed
    {
        return DB::transaction(function () use ($actor, $trip, $work): mixed {
            // First, so that everything read afterwards is what the last change left.
            Trip::query()->whereKey($trip->id)->lockForUpdate()->first();
            $viewer = Viewer::of($actor, $trip);
            $before = self::rides($viewer);
            $result = $work();
            self::tell($viewer, $before, self::rides($viewer));

            return $result;
        });
    }

    /**
     * The rides on a trip, or only those of one traveler, by id. Nothing in it is private.
     *
     * @return array<string, RideArray>
     */
    public static function rides(Viewer $viewer, ?string $traveler = null): array
    {
        $rides = $viewer->trip->plans()->with('travelers')->where('kind', PlanKind::Ride)->orderBy('starts_at')->orderBy('id')->get()
            ->mapWithKeys(fn (Plan $plan): array => [$plan->id => self::ride($plan, $viewer)])->all();

        return $traveler === null ? $rides : self::of($rides, $traveler);
    }

    /**
     * What is different for one person, without rides that are over.
     *
     * @param  array<string, RideArray>  $before  their rides then
     * @param  array<string, RideArray>  $after  and now
     * @return list<Change>
     */
    public static function changes(array $before, array $after): array
    {
        $changes = [];
        foreach ($after + $before as $id => $either) {
            [$was, $now] = [$before[$id] ?? null, $after[$id] ?? null];
            $same = $was !== null && $now !== null && Arr::only($was, self::COUNTS) === Arr::only($now, self::COUNTS);
            if (! $same && now()->lt(max($was['over'] ?? '', $now['over'] ?? ''))) {
                $changes[] = ['was' => $was, 'now' => $now];
            }
        }

        return $changes;
    }

    /**
     * @param  array<string, RideArray>  $before
     * @param  array<string, RideArray>  $after
     */
    private static function tell(Viewer $viewer, array $before, array $after): void
    {
        if (self::changes($before, $after) === []) {
            return;
        }
        $had = [];
        foreach ($viewer->trip->travelers()->whereNotNull('membership_id')->pluck('membership_id', 'id') as $traveler => $membership) {
            $theirs = self::of($before, (string) $traveler);
            if (self::changes($theirs, self::of($after, (string) $traveler)) !== []) {
                $had[(int) $membership] = $theirs;
            }
        }
        $wanted = Membership::query()->whereKey(array_keys($had))->whereNotNull('user_id')->where('user_id', '!=', $viewer->user->id)->where('ride_emails', true)->pluck('id');
        foreach ($wanted as $id) {
            // The change is saved whether or not anyone can be told about it.
            DB::afterCommit(fn () => rescue(function () use ($id, $had): void {
                EmailAboutRides::dispatch($id, $had[$id])->delay(now()->addMinutes(EmailAboutRides::WAIT_MINUTES));
            }));
        }
    }

    /**
     * @param  array<string, RideArray>  $rides
     * @return array<string, RideArray>
     */
    private static function of(array $rides, string $traveler): array
    {
        // A plan with no travelers is for everyone.
        return array_filter($rides, fn (array $ride): bool => $ride['travelers'] === [] || in_array($traveler, $ride['travelers'], true));
    }

    /** @return RideArray */
    private static function ride(Plan $plan, Viewer $viewer): array
    {
        $shown = PlanPresenter::present($plan, $viewer);
        $travelers = $shown['travelers'];
        sort($travelers);

        return [
            'title' => $shown['title'],
            'when' => Carbon::parse($shown['start_date'])->format('l, M j').($shown['start_time'] === null ? '' : ' at '.Carbon::parse($shown['start_time'])->format('g:i A')),
            'zone' => $shown['start_zone'],
            'places' => match (true) {
                $shown['start_place'] !== null && $shown['end_place'] !== null => $shown['route'],
                $shown['start_place'] !== null => 'from '.$shown['start_place'],
                $shown['end_place'] !== null => 'to '.$shown['end_place'],
                default => null,
            },
            'by' => $shown['provider'],
            'travelers' => $travelers,
            'names' => $shown['traveler_names'] === [] ? 'Everyone' : Arr::join($shown['traveler_names'], ', ', ' and '),
            // Without a time it can be any time that day.
            'over' => $plan->starts_at->copy()->addHours($shown['start_time'] === null ? 24 : 0)->toIso8601ZuluString(),
        ];
    }
}
