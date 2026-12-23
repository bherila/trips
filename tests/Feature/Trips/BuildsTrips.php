<?php

namespace Tests\Feature\Trips;

use App\Domain\Access\Role;
use App\Domain\Access\Sharing;
use App\Domain\Plans\PlanKind;
use App\Domain\Plans\PlanTimes;
use App\Models\Membership;
use App\Models\MergedTrip;
use App\Models\Plan;
use App\Models\Trip;
use App\Models\User;

trait BuildsTrips
{
    protected function person(string $name): User
    {
        $user = User::factory()->create(['name' => $name, 'email' => strtolower($name).'@example.test']);
        $user->forceFill(['oauth_provider' => 'test', 'oauth_subject' => (string) (1000 + $user->id)])->save();

        return $user;
    }

    protected function trip(User $owner, string $from = '2026-12-20', string $to = '2026-12-28'): Trip
    {
        $trip = Trip::query()->create(['title' => $owner->name."'s Christmas", 'traveler' => $owner->name, 'starts_on' => $from, 'ends_on' => $to, 'created_by_id' => $owner->id]);
        app(Sharing::class)->addOwner($trip, $owner);

        return $trip->refresh();
    }

    protected function share(Trip|MergedTrip $subject, User $user, Role $role = Role::Viewer): Membership
    {
        return Membership::query()->create([
            'shareable_type' => $subject->getMorphClass(), 'shareable_id' => $subject->id,
            'user_id' => $user->id, 'email' => $user->email, 'role' => $role, 'joined_at' => now(),
        ]);
    }

    protected function merge(User $owner, Trip ...$trips): MergedTrip
    {
        $merged = MergedTrip::query()->create(['title' => 'Family Christmas', 'created_by_id' => $owner->id]);
        app(Sharing::class)->addOwner($merged, $owner);
        foreach ($trips as $trip) {
            $merged->trips()->attach($trip->id);
            $user = User::query()->findOrFail($trip->created_by_id);
            if ($user->id !== $owner->id) {
                $this->share($merged, $user);
            }
        }

        return $merged->refresh();
    }

    /** @param array<string, mixed> $more */
    protected function plan(Trip|MergedTrip $subject, PlanKind $kind, string $title, string $start, ?string $end = null, string $zone = 'America/New_York', array $more = []): Plan
    {
        [$startDate, $startTime] = explode(' ', $start) + [1 => null];
        [$endDate, $endTime] = $end === null ? [null, null] : explode(' ', $end) + [1 => null];
        $times = PlanTimes::columns([
            'start_date' => $startDate, 'start_time' => $startTime, 'start_zone' => $zone,
            'end_date' => $endDate, 'end_time' => $endTime, 'end_zone' => 'America/New_York',
        ]);

        return $subject->plans()->create($times + ['kind' => $kind, 'title' => $title] + $more)->refresh();
    }

    /**
     * The family Christmas: Katherine lands on the 20th, Benjamin on the 23rd, Mary lives there and
     * picks both up.
     *
     * @return array{benjamin: User, katherine: User, mary: User, trips: array{benjamin: Trip, katherine: Trip, mary: Trip}, merged: MergedTrip, flight: Plan}
     */
    protected function christmas(): array
    {
        [$benjamin, $katherine, $mary] = [$this->person('Benjamin'), $this->person('Katherine'), $this->person('Mary')];
        $trips = ['benjamin' => $this->trip($benjamin, '2026-12-23', '2026-12-27'), 'katherine' => $this->trip($katherine), 'mary' => $this->trip($mary)];
        $merged = $this->merge($benjamin, $trips['benjamin'], $trips['katherine'], $trips['mary']);

        $flight = $this->plan($trips['benjamin'], PlanKind::Flight, 'United 1234', '2026-12-23 08:00', '2026-12-23 16:25', 'America/Los_Angeles', ['start_place' => 'SFO', 'end_place' => 'EWR', 'confirmation' => 'BEN123', 'price_cents' => 41200, 'currency' => 'USD']);
        $this->plan($trips['benjamin'], PlanKind::Flight, 'United 1235', '2026-12-27 17:00', '2026-12-27 23:30', 'America/New_York', ['start_place' => 'EWR', 'end_place' => 'SFO']);
        $this->plan($trips['katherine'], PlanKind::Flight, 'United 567', '2026-12-20 09:00', '2026-12-20 14:40', 'America/Denver', ['start_place' => 'DEN', 'end_place' => 'EWR', 'confirmation' => 'KATH99']);
        $pickup = $this->plan($trips['mary'], PlanKind::Ride, 'Mary picks up Katherine', '2026-12-20 15:05');
        $pickup->travelers()->sync([$trips['katherine']->id]);
        $this->plan($merged, PlanKind::Event, 'Christmas Eve dinner', '2026-12-24 18:00');
        $this->plan($merged, PlanKind::Event, 'Christmas Day lunch', '2026-12-25 13:00');
        $this->plan($merged, PlanKind::Event, 'Broadway show', '2026-12-26 14:00', null, 'America/New_York', ['confirmation' => 'SHOW1']);

        return compact('benjamin', 'katherine', 'mary', 'trips', 'merged', 'flight');
    }

    /**
     * @param  array<string, mixed>  $more
     * @return array<string, mixed>
     */
    protected function planInput(array $more = []): array
    {
        return $more + ['kind' => 'event', 'title' => 'Dinner', 'start_date' => '2026-12-24', 'start_time' => '18:00', 'start_zone' => 'America/New_York'];
    }
}
