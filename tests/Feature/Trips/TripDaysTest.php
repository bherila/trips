<?php

namespace Tests\Feature\Trips;

use App\Domain\Access\Role;
use App\Domain\Plans\PlanKind;
use App\Domain\Trips\TripDays;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A trip runs from its first plan to its last, unless someone sets its dates. */
class TripDaysTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-10 12:00');
    }

    /** @return array{string|null, string|null} */
    private function days(Trip $trip): array
    {
        $days = TripDays::of(Trip::query()->findOrFail($trip->id));

        return [$days->first?->format('Y-m-d'), $days->last?->format('Y-m-d')];
    }

    private function undated(User $owner): Trip
    {
        $trip = $this->trip($owner);
        $trip->update(['starts_on' => null, 'ends_on' => null]);

        return $trip->refresh();
    }

    public function test_a_new_trip_needs_no_dates_and_follows_its_plans(): void
    {
        $mary = $this->person('Mary');
        $url = $this->actingAs($mary)->postJson('/trips', ['title' => 'Skiing', 'traveler' => 'Mary', 'starts_on' => null, 'ends_on' => null])->assertCreated()->json('url');
        $trip = Trip::query()->sole();
        self::assertSame([null, null], $this->days($trip));
        $this->get($url)->assertOk()->assertSee('Nothing planned yet');
        $this->get('/trips')->assertOk()->assertSee('Skiing');

        $this->postJson("/trips/{$trip->id}/plans", $this->planInput(['kind' => 'lodging', 'start_date' => '2027-02-01', 'end_date' => '2027-02-05', 'start_time' => null]))->assertCreated();
        $this->postJson("/trips/{$trip->id}/plans", $this->planInput(['start_date' => '2027-02-03']))->assertCreated();
        self::assertSame(['2027-02-01', '2027-02-05'], $this->days($trip));
        $this->get($url)->assertOk()->assertSee('Feb 1 to 5, 2027');

        $trip->plans()->where('kind', 'lodging')->sole()->delete();
        self::assertSame(['2027-02-03', '2027-02-03'], $this->days($trip));
    }

    public function test_dates_someone_sets_stand_until_they_are_given_back_to_the_plans(): void
    {
        $c = $this->christmas();
        $this->actingAs($c['benjamin']);
        self::assertSame(['2026-12-20', '2026-12-28'], $this->days($c['trip']));

        $this->putJson("/trips/{$c['trip']->id}", ['title' => 'Christmas', 'starts_on' => null, 'ends_on' => null])->assertOk();
        self::assertSame(['2026-12-20', '2026-12-27'], $this->days($c['trip']));

        $this->putJson("/trips/{$c['trip']->id}", ['title' => 'Christmas', 'starts_on' => '2026-12-24', 'ends_on' => null])->assertJsonValidationErrors(['ends_on' => 'Give both days']);
        $this->putJson("/trips/{$c['trip']->id}", ['title' => 'Christmas', 'starts_on' => null, 'ends_on' => '2026-12-24'])->assertJsonValidationErrors('starts_on');
    }

    public function test_the_list_sorts_and_files_trips_by_their_days(): void
    {
        $mary = $this->person('Mary');
        [$empty, $later, $sooner, $past] = [$this->undated($mary), $this->undated($mary), $this->undated($mary), $this->undated($mary)];
        foreach ([[$empty, 'Empty'], [$later, 'Later'], [$sooner, 'Sooner'], [$past, 'Long ago']] as [$trip, $title]) {
            $trip->update(['title' => $title]);
        }
        $this->plan($later, PlanKind::Event, 'Dinner', '2027-03-01 18:00');
        $this->plan($sooner, PlanKind::Lodging, 'Hotel', '2026-12-01', '2026-12-12');
        $this->plan($past, PlanKind::Event, 'Dinner', '2026-12-01 18:00');

        $this->actingAs($mary)->get('/trips')->assertSeeInOrder(['In progress', 'Sooner', 'Upcoming', 'Later', 'Empty', 'Past', 'Long ago']);
        $sooner->plans()->sole()->delete();
        $this->get('/trips')->assertDontSee('In progress');
    }

    public function test_a_trip_is_in_progress_from_its_first_day_until_a_day_after_its_last(): void
    {
        $trip = $this->trip($this->person('Mary'), '2026-12-20', '2026-12-28');

        foreach (['2026-12-19 23:59' => 'upcoming', '2026-12-20 00:00' => 'in_progress', '2026-12-29 23:59' => 'in_progress', '2026-12-30 00:00' => 'past'] as $now => $status) {
            $this->travelTo($now);
            self::assertSame($status, TripDays::of($trip)->status()->value, $now);
        }
    }

    public function test_an_empty_trip_with_several_travelers_opens(): void
    {
        $mary = $this->person('Mary');
        $trip = $this->undated($mary);
        $this->travels($trip, 'Katherine', $this->share($trip, $this->person('Katherine'), Role::Editor));

        $this->actingAs($mary)->get("/trips/{$trip->id}")->assertOk()->assertSee('Katherine');
        self::assertNull($this->itinerary($mary, $trip)['together']);
    }

    public function test_the_family_christmas_reads_the_same_without_dates(): void
    {
        $c = $this->christmas();
        $c['trip']->update(['starts_on' => '2026-12-20', 'ends_on' => '2026-12-27']);
        $before = $this->itinerary($c['benjamin'], $c['trip']);
        $c['trip']->update(['starts_on' => null, 'ends_on' => null]);

        self::assertSame($before, $this->itinerary($c['benjamin'], $c['trip']));
    }

    /** With dates taken from the flights, the last one to be added is always at the end of the trip. */
    public function test_a_flight_alone_is_the_way_there_unless_something_says_otherwise(): void
    {
        [$benjamin, $katherine] = [$this->person('Benjamin'), $this->person('Katherine')];
        $trip = $this->undated($benjamin);
        $ben = $trip->travelers()->firstOrFail();
        $kath = $this->travels($trip, 'Katherine', $this->share($trip, $katherine, Role::Editor));
        $detail = fn (): array => array_column($this->itinerary($benjamin, $trip)['lanes'], 'detail', 'name');
        $homeward = fn (): bool => array_column($this->itinerary($benjamin, $trip)['lanes'], 'homeward', 'name')['Benjamin'];

        $this->plan($trip, PlanKind::Flight, 'There', '2026-12-20 09:00', '2026-12-20 14:40', 'America/Denver', ['start_place' => 'DEN', 'end_place' => 'EWR'], [$kath]);
        $there = $this->plan($trip, PlanKind::Flight, 'There too', '2026-12-23 08:00', '2026-12-23 16:25', 'America/Los_Angeles', ['start_place' => 'SFO', 'end_place' => 'JFK'], [$ben]);
        self::assertSame('From SFO, Dec 23', $detail()['Benjamin']);
        self::assertFalse($homeward());

        // Home, because someone landed where it leaves from.
        $there->update(['start_place' => 'EWR', 'end_place' => 'SFO']);
        self::assertSame('Dec 20 to 23', $detail()['Benjamin']);
        self::assertTrue($homeward());

        // Home, because it comes after what everyone does there.
        $there->update(['start_place' => 'JFK']);
        self::assertSame('From JFK, Dec 23', $detail()['Benjamin']);
        self::assertFalse($homeward());
        $this->plan($trip, PlanKind::Event, 'Dinner', '2026-12-21 18:00');
        self::assertSame('Dec 20 to 23', $detail()['Benjamin']);
        self::assertTrue($homeward());

        // The browser cannot tell by the moments when there are none.
        $there->update(['start_has_time' => false, 'end_has_time' => false]);
        self::assertTrue($homeward());

        // A flight there as well makes it one of two.
        $this->plan($trip, PlanKind::Flight, 'At last', '2026-12-20 08:00', '2026-12-20 16:25', more: ['start_place' => 'SFO', 'end_place' => 'JFK'], for: [$ben]);
        self::assertFalse($homeward());
    }
}
