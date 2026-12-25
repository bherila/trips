<?php

namespace Tests\Feature\Trips;

use App\Domain\Access\Viewer;
use App\Domain\Mail\BookingReport;
use App\Domain\Plans\PlanKind;
use App\Domain\Plans\PlanPresenter;
use App\Domain\Plans\PlanVersion;
use App\Domain\Trips\CalendarFeed;
use App\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** People driving themselves from one part of a trip to another, and who rents the car. */
final class DriveTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    public function test_a_drive_shows_both_ends_and_nobody_is_asked_to_bring_people_to_it(): void
    {
        $c = $this->christmas();
        $before = $this->itinerary($c['mary'], $c['trip']);
        $id = $this->actingAs($c['mary'])->postJson("/trips/{$c['trip']->id}/plans", $this->planInput([
            'kind' => 'drive', 'title' => 'Drive to Boston', 'start_date' => '2026-12-25', 'start_time' => '09:00', 'end_date' => '2026-12-25', 'end_time' => '13:30', 'start_place' => 'Newark', 'end_place' => 'Boston', 'provider' => "Mary's car",
        ]))->assertSuccessful()->json('id');
        $after = $this->itinerary($c['mary'], $c['trip']);

        $drive = collect($after['items'])->firstWhere('plan.id', $id);
        self::assertSame([[$c['travelers']['mary']->id], 'Drive', '4h 30m', 'Boston', null], [$drive['plan']['travelers'] ?? null, $drive['plan']['kind_label'] ?? null, $drive['leg']['duration'] ?? null, $drive['leg']['to']['place'] ?? null, $drive['ride'] ?? null]);
        // Who is on the trip when still comes from flights, trains and people's own dates.
        self::assertSame([$before['lanes'], $before['slots'], $before['gaps'], $before['together']], [$after['lanes'], $after['slots'], $after['gaps'], $after['together']]);

        self::assertStringContainsString('SUMMARY:Drive to Boston\, Newark to Boston', CalendarFeed::of(Viewer::of($c['mary'], $c['trip'])));
    }

    public function test_a_drive_right_after_a_flight_or_before_it_is_the_ride(): void
    {
        $c = $this->christmas();
        $benjamin = [$c['travelers']['benjamin']];
        $gaps = fn (): array => array_values(array_filter(array_column($this->itinerary($c['mary'], $c['trip'])['gaps'], 'message'), fn (string $gap): bool => str_starts_with($gap, 'Benjamin')));
        self::assertCount(2, $gaps());

        // The flight lands at 16:25 on the 23rd, and the one home leaves at 17:00 on the 27th.
        $this->plan($c['trip'], PlanKind::Drive, 'Drive to Boston', '2026-12-23 17:30', '2026-12-23 22:00', more: ['start_place' => 'EWR', 'end_place' => 'Boston'], for: $benjamin);
        self::assertSame(['Benjamin has no ride to EWR on Sunday, Dec 27.'], $gaps());
        $this->plan($c['trip'], PlanKind::Drive, 'Drive to Newark', '2026-12-27 09:00', '2026-12-27 13:30', more: ['start_place' => 'Boston', 'end_place' => 'EWR'], for: $benjamin);
        self::assertSame([], $gaps());
    }

    public function test_a_drive_the_day_before_does_not_turn_a_flight_there_into_the_one_home(): void
    {
        $mary = $this->person('Mary');
        $trip = $this->trip($mary);
        $trip->update(['starts_on' => null, 'ends_on' => null]);
        $this->plan($trip, PlanKind::Flight, 'United 1', '2026-12-21 09:00', '2026-12-21 14:00', more: ['start_place' => 'EWR', 'end_place' => 'DEN']);
        $this->plan($trip, PlanKind::Drive, 'Drive to Newark', '2026-12-20 09:00', '2026-12-20 12:00', more: ['start_place' => 'Boston', 'end_place' => 'Newark']);
        $lane = $this->itinerary($mary, $trip)['lanes'][0];
        self::assertSame([false, '2026-12-21'], [$lane['homeward'], $lane['from']['on']]);
    }

    public function test_an_email_cannot_confirm_a_drive(): void
    {
        $kinds = BookingReport::schema()->toArray()['properties']['kind']['enum'];
        self::assertSame(['flight', 'train', 'lodging', 'car', 'ride', 'event'], $kinds);
    }

    public function test_a_car_can_have_several_renters_until_that_is_decided(): void
    {
        $c = $this->christmas();
        [$ben, $kath, $mary] = [$c['travelers']['benjamin']->id, $c['travelers']['katherine']->id, $c['travelers']['mary']->id];
        $car = $this->planInput(['kind' => 'car', 'title' => 'SUV', 'travelers' => [$ben, $kath, $mary]]);
        $id = $this->actingAs($c['mary'])->postJson("/trips/{$c['trip']->id}/plans", ['renters' => [$kath, $ben, $ben]] + $car)->assertSuccessful()->json('id');
        $plan = Plan::query()->whereKey($id)->sole();
        $names = fn (): array => PlanPresenter::present($plan->refresh()->load('travelers'), Viewer::of($c['mary'], $c['trip']->refresh()))['renter_names'];
        self::assertSame(['Benjamin', 'Katherine'], $names());

        // Whoever changed it from what it was would be told.
        $version = PlanVersion::of($plan);
        $this->putJson("/plans/{$id}", ['renters' => [$kath]] + $car)->assertSuccessful();
        self::assertSame(['Katherine'], $names());
        self::assertNotSame($version, PlanVersion::of($plan));

        // An app or a form from before does not say, and clears nothing.
        $this->putJson("/plans/{$id}", $car)->assertSuccessful();
        self::assertSame(['Katherine'], $names());

        $stranger = $this->travels($this->trip($this->person('Someone')), 'Stranger');
        $this->putJson("/plans/{$id}", ['renters' => [$stranger->id]] + $car)->assertJsonValidationErrors(['renters' => 'Choose travelers from this trip.']);
        self::assertSame(['Katherine'], $names());

        $c['travelers']['katherine']->delete();
        self::assertSame([], $names());
    }

    public function test_only_a_car_has_renters(): void
    {
        $c = $this->christmas();
        $kath = $c['travelers']['katherine']->id;
        $id = $this->actingAs($c['mary'])->postJson("/trips/{$c['trip']->id}/plans", $this->planInput(['renters' => [$kath]]))->assertSuccessful()->json('id');
        self::assertNull(Plan::query()->whereKey($id)->sole()->renters);

        $this->putJson("/plans/{$id}", $this->planInput(['kind' => 'car', 'renters' => [$kath]]))->assertSuccessful();
        self::assertSame([$kath], Plan::query()->whereKey($id)->sole()->renters);
        $this->putJson("/plans/{$id}", $this->planInput(['kind' => 'ride']))->assertSuccessful();
        self::assertNull(Plan::query()->whereKey($id)->sole()->renters);
    }
}
