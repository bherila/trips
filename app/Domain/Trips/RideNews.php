<?php

namespace App\Domain\Trips;

use App\Domain\Access\Viewer;
use App\Domain\Plans\PlanKind;
use App\Domain\Plans\PlanPresenter;
use App\Jobs\EmailAboutRides;
use App\Models\Membership;
use App\Models\Plan;
use App\Models\Traveler;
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
 * @phpstan-type RideArray array{title: string, when: string, offset: string|null, places: string|null, by: string|null, travelers: list<string>, names: string, over: string}
 * @phpstan-type Change array{was: RideArray|null, now: RideArray|null}
 */
final class RideNews
{
    /** What makes it news. A new title alone does not. */
    private const COUNTS = ['when', 'offset', 'places', 'by', 'travelers'];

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
     * What to tell someone now. Call told() once they were. Until then it is all still to be told,
     * except what they change themselves.
     *
     * @return list<Change>
     */
    public static function untold(Membership $member): array
    {
        return self::locked($member, function (Membership $to, ?array $rides): array {
            $known = $to->ride_news['unsent'] ?? $to->ride_news['known'] ?? null;
            $changes = $known === null || $rides === null || ! $to->ride_emails ? [] : self::changes($known, $rides);
            $to->update(['ride_news' => $changes === [] ? null : ['known' => $rides, 'unsent' => $known]]);

            return $changes;
        }) ?? [];
    }

    /** They know what untold() said. What others changed since then waits for the next email. */
    public static function told(Membership $member): void
    {
        self::locked($member, function (Membership $to, ?array $rides): void {
            $known = $to->ride_news['known'] ?? null;
            $to->update(['ride_news' => $known === null || $rides === null || self::changes($known, $rides) === [] ? null : ['known' => $known, 'unsent' => null]]);
        });
    }

    /**
     * With the trip locked, so that nobody changes a ride meanwhile.
     *
     * @template T
     *
     * @param  Closure(Membership, array<string, RideArray>|null): T  $work  gets their rides now, or null when they are not traveling or may not sign in
     * @return T|null
     */
    private static function locked(Membership $member, Closure $work): mixed
    {
        return DB::transaction(function () use ($member, $work): mixed {
            Trip::query()->whereKey($member->trip_id)->lockForUpdate()->first();
            $to = Membership::query()->with(['user', 'trip'])->find($member->id);
            if ($to === null) {
                return null;
            }
            $traveler = Traveler::query()->where('membership_id', $to->id)->first();

            return $work($to, $traveler === null || $to->user?->canLogin() !== true ? null : self::rides(Viewer::of($to->user, $to->trip), $traveler->id));
        });
    }

    /**
     * @param  array<string, RideArray>  $before
     * @param  array<string, RideArray>  $after
     */
    private static function tell(Viewer $viewer, array $before, array $after): void
    {
        if ($before === $after) {
            return;
        }
        $travelers = $viewer->trip->travelers()->whereNotNull('membership_id')->pluck('id', 'membership_id');
        foreach (Membership::query()->whereKey($travelers->keys())->whereNotNull('user_id')->get() as $member) {
            $traveler = (string) $travelers[$member->id];
            [$had, $has] = [self::of($before, $traveler), self::of($after, $traveler)];
            if ($member->user_id === $viewer->user?->id) {
                // They know what they do themselves, so an email that waits leaves it out.
                if ($member->ride_news !== null) {
                    ['known' => $known, 'unsent' => $unsent] = $member->ride_news;
                    $member->update(['ride_news' => ['known' => self::learn($known, $had, $has), 'unsent' => $unsent === null ? null : self::learn($unsent, $had, $has)]]);
                }
            } elseif ($member->ride_emails && self::changes($had, $has) !== []) {
                if ($member->ride_news === null) {
                    $member->update(['ride_news' => ['known' => $had, 'unsent' => null]]);
                }
                // The change is saved whether or not anyone can be told about it.
                DB::afterCommit(fn () => rescue(function () use ($member): void {
                    EmailAboutRides::dispatch($member->id)->delay(now()->addMinutes(EmailAboutRides::WAIT_MINUTES));
                }));
            }
        }
    }

    /**
     * What someone knows of their rides after changing them: what others changed is still news.
     *
     * @param  array<string, RideArray>  $known
     * @param  array<string, RideArray>  $had
     * @param  array<string, RideArray>  $has
     * @return array<string, RideArray>
     */
    private static function learn(array $known, array $had, array $has): array
    {
        foreach ($has + $had as $id => $either) {
            [$was, $is] = [$had[$id] ?? null, $has[$id] ?? null];
            if ($is === null) {
                unset($known[$id]);
            } elseif ($was === null) {
                $known[$id] = $is;
            } elseif (isset($known[$id])) {
                $knew = $known[$id];
                $known[$id] = [
                    'title' => $was['title'] === $is['title'] ? $knew['title'] : $is['title'],
                    'when' => $was['when'] === $is['when'] ? $knew['when'] : $is['when'],
                    'offset' => $was['offset'] === $is['offset'] ? $knew['offset'] : $is['offset'],
                    'places' => $was['places'] === $is['places'] ? $knew['places'] : $is['places'],
                    'by' => $was['by'] === $is['by'] ? $knew['by'] : $is['by'],
                    'travelers' => $was['travelers'] === $is['travelers'] ? $knew['travelers'] : $is['travelers'],
                    'names' => $was['names'] === $is['names'] ? $knew['names'] : $is['names'],
                    'over' => $was['over'] === $is['over'] ? $knew['over'] : $is['over'],
                ];
            }
        }

        return $known;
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
            'when' => Carbon::parse($shown['start_date'])->format('l, M j').($shown['start_time'] === null ? '' : ' at '.Carbon::parse($shown['start_time'])->format('g:i A').' '.PlanPresenter::zone($plan->starts_at, $shown['start_zone'])),
            // CST is Chicago's and Shanghai's.
            'offset' => $shown['start_time'] === null ? null : 'UTC'.$plan->starts_at->copy()->setTimezone($shown['start_zone'])->format('P'),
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
