<?php

namespace Tests\Feature\Trips;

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

        self::assertSame(['Benjamin', 'Katherine', 'Mary'], array_column($view['lanes'], 'name'));
        self::assertSame('Everyone is together from Wednesday, Dec 23 to Sunday, Dec 27.', $view['together']);
        // Benjamin's flights say when they are there, to the minute. Mary has only the trip's dates.
        self::assertSame(['From SFO, Dec 23 to 27', ['at' => '2026-12-23T21:25:00Z', 'on' => '2026-12-23'], ['at' => '2026-12-27T22:00:00Z', 'on' => '2026-12-27']], [$view['lanes'][0]['detail'], $view['lanes'][0]['from'], $view['lanes'][0]['until']]);
        self::assertSame([['at' => null, 'on' => '2026-12-20'], ['at' => null, 'on' => '2026-12-28']], [$view['lanes'][2]['from'], $view['lanes'][2]['until']]);

        $items = collect($view['items'])->keyBy('plan.title');
        self::assertSame(['United 567', 'Mary picks up Katherine', 'United 1234', 'Christmas Eve dinner', 'Christmas Day lunch', 'Broadway show', 'United 1235'], $items->keys()->all());
        self::assertSame(['8:00 AM PST to 4:25 PM EST', '2026-12-23T16:00:00Z', '2026-12-23T21:25:00Z'], [$items['United 1234']['plan']['when'], $items['United 1234']['starts_at'], $items['United 1234']['ends_at']]);
    }

    public function test_it_says_what_people_call_the_time_zones(): void
    {
        $mary = $this->person('Mary');
        $trip = $this->trip($mary);
        $this->plan($trip, PlanKind::Flight, 'United 837', '2026-12-25 11:00', '2026-12-26 15:30', 'America/Los_Angeles')->update(['end_zone' => 'Asia/Tokyo']);
        $this->plan($trip, PlanKind::Event, 'Dinner', '2026-12-27 18:00', null, 'America/Sao_Paulo');

        self::assertSame([['PST', 'JST'], ['UTC-03', 'UTC-03']], array_column($this->itinerary($mary, $trip)['items'], 'zones'));
    }

    public function test_a_second_traveler_joins_a_trip(): void
    {
        $benjamin = $this->person('Benjamin');
        $trip = $this->trip($benjamin);
        $url = "/trips/{$trip->id}";
        $this->actingAs($benjamin)->postJson("{$url}/plans", $this->planInput(['kind' => 'flight', 'title' => 'United 1234', 'start_date' => '2026-12-20']))->assertCreated();
        $this->postJson("{$url}/plans", $this->planInput())->assertCreated();
        $this->get($url)->assertOk()->assertSee('United 1234')->assertSee('Add ride from the airport');

        $this->postJson("{$url}/travelers", ['name' => 'Junior'])->assertCreated();
        $this->get($url)->assertOk()->assertDontSee('has no ride');
        self::assertSame(['Benjamin', 'Junior'], array_column($this->itinerary($benjamin, $trip)['lanes'], 'name'));
        // The flight stays Benjamin's. The dinner is for whoever is on the trip.
        self::assertSame(['Benjamin'], Plan::query()->where('kind', PlanKind::Flight)->sole()->travelers->pluck('name')->all());

        $junior = $trip->travelers()->where('name', 'Junior')->value('id');
        $this->get("{$url}?traveler={$junior}")->assertOk()->assertSee("Only Junior's plans", false)->assertSee(e("\"only\":\"{$junior}\""), false);
        $this->get("{$url}?traveler=nobody")->assertOk()->assertSee(e('"only":null'), false);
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
        self::assertSame(['at' => null, 'on' => '2026-12-27'], collect($this->itinerary($c['mary'], $c['trip'])['lanes'])->firstWhere('name', 'Benjamin')['until'] ?? null);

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
