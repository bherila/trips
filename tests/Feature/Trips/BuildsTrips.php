<?php

namespace Tests\Feature\Trips;

use App\Domain\Access\Role;
use App\Domain\Access\Sharing;
use App\Domain\Access\Viewer;
use App\Domain\Plans\PlanKind;
use App\Domain\Plans\PlanTimes;
use App\Domain\Trips\Itinerary;
use App\Models\Membership;
use App\Models\Plan;
use App\Models\Traveler;
use App\Models\Trip;
use App\Models\User;

/** @phpstan-import-type View from Itinerary */
trait BuildsTrips
{
    protected function person(string $name): User
    {
        $user = User::factory()->create(['name' => $name, 'email' => strtolower($name).'@example.test']);
        $user->forceFill(['oauth_provider' => 'test', 'oauth_subject' => (string) (1000 + $user->id)])->save();

        return $user;
    }

    /** A trip whose owner is its one traveler. */
    protected function trip(User $owner, string $from = '2026-12-20', string $to = '2026-12-28'): Trip
    {
        $trip = Trip::query()->create(['title' => $owner->name."'s Christmas", 'starts_on' => $from, 'ends_on' => $to, 'created_by_id' => $owner->id]);
        $this->travels($trip, $owner->name, app(Sharing::class)->addOwner($trip, $owner));

        return $trip->refresh();
    }

    protected function share(Trip $trip, User $user, Role $role = Role::Viewer): Membership
    {
        return $trip->memberships()->create(['user_id' => $user->id, 'email' => $user->email, 'role' => $role, 'joined_at' => now()]);
    }

    /** @param array<string, mixed> $more */
    protected function travels(Trip $trip, string $name, ?Membership $as = null, array $more = []): Traveler
    {
        return $trip->travelers()->create($more + ['name' => $name, 'membership_id' => $as?->id]);
    }

    /**
     * @param  array<string, mixed>  $more
     * @param  list<Traveler>  $for  none means everyone
     */
    protected function plan(Trip $trip, PlanKind $kind, string $title, string $start, ?string $end = null, string $zone = 'America/New_York', array $more = [], array $for = []): Plan
    {
        [$startDate, $startTime] = explode(' ', $start) + [1 => null];
        [$endDate, $endTime] = $end === null ? [null, null] : explode(' ', $end) + [1 => null];
        $times = PlanTimes::columns([
            'start_date' => $startDate, 'start_time' => $startTime, 'start_zone' => $zone,
            'end_date' => $endDate, 'end_time' => $endTime, 'end_zone' => 'America/New_York',
        ]);
        $plan = $trip->plans()->create($times + ['kind' => $kind, 'title' => $title] + $more);
        $plan->travelers()->sync(array_map(fn (Traveler $t): string => $t->id, $for));

        return $plan->refresh();
    }

    /** @return View */
    protected function itinerary(User $user, Trip $trip): array
    {
        return Itinerary::build(Viewer::of($user, Trip::query()->findOrFail($trip->id)));
    }

    /**
     * The family Christmas: Katherine lands on the 20th, Benjamin on the 23rd, Mary lives there and
     * picks Katherine up. Benjamin made the trip; the others can edit it.
     *
     * @return array{benjamin: User, katherine: User, mary: User, trip: Trip, travelers: array{benjamin: Traveler, katherine: Traveler, mary: Traveler}, flight: Plan}
     */
    protected function christmas(): array
    {
        [$benjamin, $katherine, $mary] = [$this->person('Benjamin'), $this->person('Katherine'), $this->person('Mary')];
        $trip = $this->trip($benjamin);
        $travelers = [
            'benjamin' => $trip->travelers()->firstOrFail(),
            'katherine' => $this->travels($trip, 'Katherine', $this->share($trip, $katherine, Role::Editor)),
            'mary' => $this->travels($trip, 'Mary', $this->share($trip, $mary, Role::Editor)),
        ];

        $flight = $this->plan($trip, PlanKind::Flight, 'United 1234', '2026-12-23 08:00', '2026-12-23 16:25', 'America/Los_Angeles', ['start_place' => 'SFO', 'end_place' => 'EWR', 'confirmation' => 'BEN123', 'price_cents' => 41200, 'currency' => 'USD'], [$travelers['benjamin']]);
        $this->plan($trip, PlanKind::Flight, 'United 1235', '2026-12-27 17:00', '2026-12-27 23:30', 'America/New_York', ['start_place' => 'EWR', 'end_place' => 'SFO'], [$travelers['benjamin']]);
        $this->plan($trip, PlanKind::Flight, 'United 567', '2026-12-20 09:00', '2026-12-20 14:40', 'America/Denver', ['start_place' => 'DEN', 'end_place' => 'EWR', 'confirmation' => 'KATH99'], [$travelers['katherine']]);
        $this->plan($trip, PlanKind::Ride, 'Mary picks up Katherine', '2026-12-20 15:05', for: [$travelers['mary'], $travelers['katherine']]);
        $this->plan($trip, PlanKind::Event, 'Christmas Eve dinner', '2026-12-24 18:00');
        $this->plan($trip, PlanKind::Event, 'Christmas Day lunch', '2026-12-25 13:00');
        $this->plan($trip, PlanKind::Event, 'Broadway show', '2026-12-26 14:00', more: ['confirmation' => 'SHOW1']);

        return ['benjamin' => $benjamin, 'katherine' => $katherine, 'mary' => $mary, 'trip' => $trip->refresh(), 'travelers' => $travelers, 'flight' => $flight];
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
