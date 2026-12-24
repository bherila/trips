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
     * What to tell someone now, and what they knew until now, which is null when nothing waits. What
     * others change after this waits for another email. Pass what they knew to putBack() if this one fails.
     *
     * @return array{list<Change>, array<string, RideArray>|null}
     */
    public static function take(Membership $member): array
    {
        return DB::transaction(function () use ($member): array {
            Trip::query()->whereKey($member->trip_id)->lockForUpdate()->first();
            $now = Membership::query()->with(['user', 'trip'])->find($member->id);
            $known = $now?->ride_news;
            if ($now === null || $known === null) {
                return [[], null];
            }
            $now->update(['ride_news' => null]);
            $traveler = Traveler::query()->where('membership_id', $now->id)->first();

            return [$traveler === null || $now->user === null ? [] : self::changes($known, self::rides(Viewer::of($now->user, $now->trip), $traveler->id)), $known];
        });
    }

    /** @param array<string, RideArray>|null $known from take() */
    public static function putBack(Membership $member, ?array $known): void
    {
        Membership::query()->find($member->id)?->update(['ride_news' => $known]);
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
            if ($member->user_id === $viewer->user->id) {
                // They know what they do themselves, so an email that waits leaves it out.
                if ($member->ride_news !== null) {
                    $member->update(['ride_news' => self::learn($member->ride_news, $had, $has)]);
                }
            } elseif ($member->ride_emails && self::changes($had, $has) !== []) {
                if ($member->ride_news === null) {
                    $member->update(['ride_news' => $had]);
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
                    'zone' => $was['zone'] === $is['zone'] ? $knew['zone'] : $is['zone'],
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
