<?php

namespace Tests\Feature\Trips;

use App\Domain\Access\Role;
use App\Domain\Plans\PlanKind;
use App\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ItineraryTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    public function test_it_lines_up_the_family_christmas(): void
    {
        $c = $this->christmas();
        $view = $this->itinerary($c['benjamin'], $c['trip']);

        $names = array_column($view['lanes'], 'name');
        self::assertEqualsCanonicalizing(['Benjamin', 'Katherine', 'Mary'], $names);
        self::assertSame('Everyone is together from Wednesday, Dec 23 to Sunday, Dec 27.', $view['together']);
        self::assertSame('From SFO, Dec 23 to 27', collect($view['lanes'])->firstWhere('name', 'Benjamin')['detail'] ?? null);
        self::assertSame(['Sun, Dec 20', 'Mon to Tue', 'Wed, Dec 23', 'Thu, Dec 24', 'Fri, Dec 25', 'Sat, Dec 26', 'Sun, Dec 27'], array_column($view['blocks'], 'label'));

        $rows = collect($view['blocks'])->flatMap(fn (array $b): array => $b['rows'])->keyBy('plan.title');
        // The pickup is one card across Mary and Katherine, whose columns are neighbours.
        self::assertSame(2, $rows['Mary picks up Katherine']['span']);
        self::assertTrue($rows['Christmas Eve dinner']['everyone']);
        self::assertSame(3, $rows['Christmas Eve dinner']['span']);
        self::assertSame('8:00 AM PST to 4:25 PM EST', $rows['United 1234']['plan']['when']);

        $here = fn (string $title): array => array_combine($names, $rows[$title]['here']);
        self::assertFalse($here('Mary picks up Katherine')['Benjamin']);
        self::assertTrue($here('Mary picks up Katherine')['Katherine']);
        self::assertTrue($here('Christmas Eve dinner')['Benjamin']);
        // On the quiet days Katherine has arrived and Benjamin has not.
        self::assertSame(['Benjamin' => false, 'Katherine' => true, 'Mary' => true], collect($names)->combine($view['blocks'][1]['here'])->sortKeys()->all());
    }

    /** One kind of trip: alone it is a list, and a second traveler turns it into columns. */
    public function test_a_trip_becomes_side_by_side_with_its_second_traveler(): void
    {
        $benjamin = $this->person('Benjamin');
        $trip = $this->trip($benjamin);
        $url = "/trips/{$trip->id}";
        $this->actingAs($benjamin)->postJson("{$url}/plans", $this->planInput(['kind' => 'flight', 'title' => 'United 1234', 'start_date' => '2026-12-20']))->assertCreated();
        $this->postJson("{$url}/plans", $this->planInput())->assertCreated();
        $this->get($url)->assertOk()->assertSee('United 1234')->assertDontSee('trip-grid')->assertDontSee('no ride');

        $this->postJson("{$url}/travelers", ['name' => 'Junior'])->assertCreated();
        $this->get($url)->assertOk()->assertSee('trip-grid')->assertSee('Benjamin has no ride');
        // The flight stays Benjamin's. The dinner is for whoever is on the trip.
        self::assertSame(['Benjamin'], Plan::query()->where('kind', PlanKind::Flight)->sole()->travelers->pluck('name')->all());

        $junior = $trip->travelers()->where('name', 'Junior')->value('id');
        $this->get("{$url}?traveler={$junior}")->assertOk()->assertSee('Dinner')->assertDontSee('United 1234')->assertDontSee('trip-grid');
    }

    public function test_a_plan_is_for_the_people_chosen_or_the_usual_ones(): void
    {
        $c = $this->christmas();
        $url = "/trips/{$c['trip']->id}/plans";
        $names = fn (string $id): array => Plan::query()->findOrFail($id)->travelers->pluck('name')->sort()->values()->all();
        $this->actingAs($c['mary']);
        self::assertSame(['Mary'], $names($this->postJson($url, $this->planInput(['kind' => 'car']))->json('id')));
        self::assertSame([], $names($this->postJson($url, $this->planInput(['kind' => 'lodging']))->json('id')));
        self::assertSame([], $names($this->postJson($url, $this->planInput(['kind' => 'flight', 'travelers' => []]))->json('id')), 'Everyone is on it.');

        $id = $this->postJson($url, $this->planInput(['travelers' => [$c['travelers']['mary']->id, $c['travelers']['katherine']->id]]))->json('id');
        self::assertSame(['Katherine', 'Mary'], $names($id));
        $this->putJson("/plans/{$id}", $this->planInput(['title' => 'Lunch']))->assertOk();
        self::assertSame(['Katherine', 'Mary'], $names($id), 'Leaving travelers out keeps them.');

        $stranger = $this->trip($this->person('Friend'))->travelers()->firstOrFail();
        $this->putJson("/plans/{$id}", $this->planInput(['travelers' => [$stranger->id]]))->assertJsonValidationErrors('travelers');
    }

    public function test_it_says_who_has_no_ride_until_someone_offers_or_none_is_needed(): void
    {
        $c = $this->christmas();
        $gaps = $this->itinerary($c['mary'], $c['trip'])['gaps'];
        self::assertSame(['Benjamin has no ride from EWR on Wednesday, Dec 23.', 'Benjamin has no ride to EWR on Sunday, Dec 27.'], array_column($gaps, 'message'));
        self::assertTrue($gaps[0]['can_drive']);
        self::assertFalse($this->itinerary($c['benjamin'], $c['trip'])['gaps'][0]['can_drive'], 'He is on the plane.');

        $url = "/trips/{$c['trip']->id}/rides";
        $this->actingAs($c['mary'])->postJson($url, ['plan_id' => $c['flight']->id, 'edge' => 'end'])->assertCreated();
        $ride = Plan::query()->where('follows_plan_id', $c['flight']->id)->firstOrFail();
        self::assertSame('Mary picks up Benjamin', $ride->title);
        self::assertSame(['Benjamin', 'Mary'], $ride->travelers->pluck('name')->sort()->values()->all());
        self::assertSame('2026-12-23 16:50', $ride->starts_local->format('Y-m-d H:i'));
        $this->postJson($url, ['plan_id' => $c['flight']->id, 'edge' => 'end'])->assertJsonValidationErrors('plan');

        $this->actingAs($c['benjamin'])->postJson("/plans/{$gaps[1]['plan_id']}/no-ride-needed")->assertOk();
        self::assertSame([], $this->itinerary($c['mary'], $c['trip'])['gaps']);
    }

    public function test_people_on_one_flight_need_one_ride_and_none_when_everyone_is_on_it(): void
    {
        $c = $this->christmas();
        $junior = $this->travels($c['trip'], 'Junior');
        $c['flight']->travelers()->attach($junior->id);
        $gap = $this->itinerary($c['mary'], $c['trip'])['gaps'][0];
        self::assertSame('Benjamin and Junior have no ride from EWR on Wednesday, Dec 23.', $gap['message']);
        $this->actingAs($c['mary'])->postJson("/trips/{$c['trip']->id}/rides", ['plan_id' => $c['flight']->id, 'edge' => 'end'])->assertCreated();
        self::assertSame('Mary picks up Benjamin and Junior', Plan::query()->where('follows_plan_id', $c['flight']->id)->value('title'));

        $family = $this->trip($this->person('Parent'));
        $this->travels($family, 'Child');
        $this->plan($family, PlanKind::Flight, 'Out', '2026-12-20 09:00', '2026-12-20 12:00');
        self::assertSame([], $this->itinerary($family->memberships()->firstOrFail()->user ?? $c['mary'], $family)['gaps']);
    }

    public function test_a_ride_moves_with_its_flight_until_its_driver_picks_a_time(): void
    {
        $c = $this->christmas();
        $this->actingAs($c['mary'])->postJson("/trips/{$c['trip']->id}/rides", ['plan_id' => $c['flight']->id, 'edge' => 'end'])->assertCreated();
        $ride = Plan::query()->where('follows_plan_id', $c['flight']->id)->firstOrFail();
        $flight = fn (string $arrives, ?string $time): array => $this->planInput(['kind' => 'flight', 'title' => 'United 1234', 'start_date' => '2026-12-23', 'start_time' => '08:00', 'start_zone' => 'America/Los_Angeles', 'end_date' => $arrives, 'end_time' => $time, 'end_zone' => 'America/New_York']);

        // Delayed past midnight: the ride follows onto the next day.
        $this->actingAs($c['benjamin'])->putJson("/plans/{$c['flight']->id}", $flight('2026-12-24', '00:10'))->assertOk();
        self::assertSame('2026-12-24 00:35', $ride->refresh()->starts_local->format('Y-m-d H:i'));

        // Losing the arrival time says nothing about when to be there.
        $this->putJson("/plans/{$c['flight']->id}", $flight('2026-12-24', null))->assertOk();
        self::assertSame('2026-12-24 00:35', $ride->refresh()->starts_local->format('Y-m-d H:i'));

        // Known again, and earlier: 25 minutes after it, not a shift from the missing time.
        $this->putJson("/plans/{$c['flight']->id}", $flight('2026-12-23', '16:00'))->assertOk();
        self::assertSame('2026-12-23 16:25', $ride->refresh()->starts_local->format('Y-m-d H:i'));

        $this->actingAs($c['mary'])->putJson("/plans/{$ride->id}", $this->planInput(['kind' => 'ride', 'title' => $ride->title, 'start_date' => '2026-12-24', 'start_time' => '01:00']))->assertOk();
        self::assertNull($ride->refresh()->follows_plan_id);
    }

    public function test_a_ride_needs_an_arrival_time_and_a_driver_who_is_going(): void
    {
        $c = $this->christmas();
        $c['flight']->update(['end_has_time' => false]);
        self::assertFalse($this->itinerary($c['mary'], $c['trip'])['gaps'][0]['can_drive']);
        $url = "/trips/{$c['trip']->id}/rides";
        $this->actingAs($c['mary'])->postJson($url, ['plan_id' => $c['flight']->id, 'edge' => 'end'])->assertJsonValidationErrors(['plan' => 'arrival time']);

        $friend = $this->person('Friend');
        $this->share($c['trip'], $friend, Role::Editor);
        $this->actingAs($friend)->postJson($url, ['plan_id' => $c['flight']->id, 'edge' => 'start'])->assertJsonValidationErrors(['plan' => 'yourself as a traveler']);
    }

    public function test_people_whose_visits_only_share_a_date_are_not_together(): void
    {
        $c = $this->christmas();
        $katherine = [$c['travelers']['katherine']];
        $this->plan($c['trip'], PlanKind::Flight, 'Home', '2026-12-23 09:00', '2026-12-23 11:30', for: $katherine);
        self::assertNull($this->itinerary($c['mary'], $c['trip'])['together']);
        Plan::query()->where('title', 'Home')->delete();
        $this->plan($c['trip'], PlanKind::Flight, 'Home', '2026-12-23 20:00', '2026-12-23 23:00', for: $katherine);
        self::assertSame('Everyone is together on Wednesday, Dec 23.', $this->itinerary($c['mary'], $c['trip'])['together']);
    }

    public function test_someone_without_a_flight_can_have_their_own_dates(): void
    {
        $c = $this->christmas();
        $this->actingAs($c['mary'])->putJson("/travelers/{$c['travelers']['mary']->id}", ['name' => 'Mary', 'starts_on' => '2026-12-26', 'ends_on' => '2026-12-25'])->assertJsonValidationErrors('ends_on');
        $this->putJson("/travelers/{$c['travelers']['mary']->id}", ['name' => 'Grandma', 'starts_on' => '2026-12-24', 'ends_on' => '2026-12-26'])->assertOk();
        $view = $this->itinerary($c['mary'], $c['trip']);
        self::assertSame('Everyone is together from Thursday, Dec 24 to Saturday, Dec 26.', $view['together']);
        self::assertSame('Dec 24 to 26', collect($view['lanes'])->firstWhere('name', 'Grandma')['detail'] ?? null);
    }

    public function test_a_date_without_a_time_is_the_whole_day_not_midnight(): void
    {
        $c = $this->christmas();
        $benjamin = [$c['travelers']['benjamin']];
        $home = Plan::query()->where('title', 'United 1235')->firstOrFail();
        $home->update(['start_has_time' => false, 'starts_local' => '2026-12-27 00:00:00', 'starts_at' => '2026-12-27 05:00:00']);
        $this->plan($c['trip'], PlanKind::Event, 'Brunch', '2026-12-27 11:00');
        $view = $this->itinerary($c['mary'], $c['trip']);

        $brunch = collect($view['blocks'])->flatMap(fn (array $b): array => $b['rows'])->firstWhere('plan.title', 'Brunch');
        self::assertTrue(array_combine(array_column($view['lanes'], 'name'), $brunch['here'] ?? [])['Benjamin']);

        // Any ride that day will do, and only that day.
        $toEwr = 'Benjamin has no ride to EWR on Sunday, Dec 27.';
        $ride = $this->plan($c['trip'], PlanKind::Ride, 'Taxi', '2026-12-26 20:00', for: $benjamin);
        self::assertContains($toEwr, array_column($this->itinerary($c['mary'], $c['trip'])['gaps'], 'message'));
        $ride->delete();
        $this->plan($c['trip'], PlanKind::Ride, 'Taxi', '2026-12-27 14:00', for: $benjamin);
        self::assertNotContains($toEwr, array_column($this->itinerary($c['mary'], $c['trip'])['gaps'], 'message'));
    }

    public function test_a_rental_car_counts_only_while_it_is_held(): void
    {
        $c = $this->christmas();
        // The flight home is at 17:00 on the 27th.
        foreach (['2026-12-26 18:00' => true, '2026-12-27 14:00' => false, '2026-12-26' => true, '2026-12-27' => false] as $return => $missing) {
            $car = $this->plan($c['trip'], PlanKind::Car, 'Rental', '2026-12-23 17:00', $return, for: [$c['travelers']['benjamin']]);
            $gaps = array_column($this->itinerary($c['mary'], $c['trip'])['gaps'], 'message');
            self::assertSame($missing, in_array('Benjamin has no ride to EWR on Sunday, Dec 27.', $gaps, true), "Returned {$return}");
            $car->delete();
        }
    }

    public function test_a_connection_is_one_journey(): void
    {
        $c = $this->christmas();
        $mary = [$c['travelers']['mary']];
        $this->plan($c['trip'], PlanKind::Flight, 'First leg', '2026-12-20 06:00', '2026-12-20 09:00', more: ['end_place' => 'ORD'], for: $mary);
        $this->plan($c['trip'], PlanKind::Flight, 'Second leg', '2026-12-20 10:30', '2026-12-20 13:00', more: ['end_place' => 'EWR'], for: $mary);

        $gaps = array_filter($this->itinerary($c['mary'], $c['trip'])['gaps'], fn (array $g): bool => str_contains($g['message'], 'Mary'));
        self::assertSame([], $gaps, 'Nobody has to collect Mary from the connection, and her own ride at 15:05 covers EWR.');
    }

    public function test_the_number_of_queries_does_not_grow_with_travelers_or_plans(): void
    {
        $c = $this->christmas();
        $count = function () use ($c): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->itinerary($c['benjamin'], $c['trip']);

            return count(DB::getQueryLog());
        };
        $before = $count();
        foreach (['Ann', 'Bob', 'Cy'] as $name) {
            $this->plan($c['trip'], PlanKind::Flight, "{$name}'s flight", '2026-12-21 09:00', '2026-12-21 12:00', for: [$this->travels($c['trip'], $name)]);
        }
        self::assertSame($before, $count());
    }
}
