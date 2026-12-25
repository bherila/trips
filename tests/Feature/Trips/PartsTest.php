<?php

namespace Tests\Feature\Trips;

use App\Domain\Access\Role;
use App\Domain\Plans\PlanKind;
use App\Domain\Trips\Parts;
use App\Models\Plan;
use App\Models\Traveler;
use App\Models\Trip;
use App\Models\TripPart;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The parts of a trip, such as a city or a drive, and what they say about who is there when. */
final class PartsTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    /**
     * Some drive from Denver, some fly to Aspen, two have no flight yet, and only some go on to Salt
     * Lake City. Nobody has a way home.
     *
     * @return array{owner: User, trip: Trip, people: array<string, string>, parts: array<string, string>}
     */
    private function skiing(): array
    {
        $owner = $this->person('Benjamin');
        $trip = $this->trip($owner);
        $trip->update(['title' => 'Aspen and Salt Lake City', 'starts_on' => null, 'ends_on' => null]);
        $people = ['Benjamin' => $trip->travelers()->firstOrFail()->id];
        foreach (['Katherine', 'Jack', 'William', 'Mary', 'Elizabeth', 'George', 'Peter'] as $name) {
            $people[$name] = $this->travels($trip, $name)->id;
        }
        $ids = fn (string ...$names): array => array_map(fn (string $name): string => $people[$name], array_values($names));
        $this->actingAs($owner);
        $parts = [];
        foreach ([
            'drive' => ['name' => 'Drive to Aspen', 'starts_on' => '2027-02-12', 'ends_on' => '2027-02-13', 'travelers' => $ids('Katherine', 'Jack', 'William', 'Mary')],
            'aspen' => ['name' => 'Aspen', 'starts_on' => '2027-02-13', 'ends_on' => '2027-02-18', 'travelers' => []],
            'slc' => ['name' => 'Salt Lake City', 'starts_on' => '2027-02-18', 'ends_on' => '2027-02-22', 'travelers' => $ids('Benjamin', 'Katherine', 'William', 'Mary', 'Peter')],
        ] as $key => $part) {
            $parts[$key] = (string) $this->postJson("/trips/{$trip->id}/parts", $part)->assertCreated()->json('id');
        }
        $denver = ['start_zone' => 'America/Denver', 'end_zone' => 'America/Denver'];
        foreach ([
            ['kind' => 'flight', 'title' => 'United 1111', 'start_date' => '2027-02-12', 'start_time' => '09:00', 'start_zone' => 'America/New_York', 'end_date' => '2027-02-12', 'end_time' => '11:30', 'end_zone' => 'America/Denver', 'start_place' => 'EWR', 'end_place' => 'DEN', 'travelers' => $ids('William', 'Mary')],
            ['kind' => 'drive', 'title' => 'Drive to Steamboat Springs', 'start_date' => '2027-02-12', 'start_time' => '13:00', 'end_date' => '2027-02-12', 'end_time' => '16:30', 'start_place' => 'Denver', 'end_place' => 'Steamboat Springs', 'travelers' => $ids('Katherine', 'Jack', 'William', 'Mary')] + $denver,
            ['kind' => 'drive', 'title' => 'Drive to Aspen', 'start_date' => '2027-02-13', 'start_time' => '14:00', 'end_date' => '2027-02-13', 'end_time' => '18:00', 'start_place' => 'Steamboat Springs', 'end_place' => 'Aspen', 'travelers' => $ids('Katherine', 'Jack', 'William', 'Mary')] + $denver,
            ['kind' => 'lodging', 'title' => 'Airbnb in Aspen', 'start_date' => '2027-02-13', 'end_date' => '2027-02-18', 'travelers' => []] + $denver,
            ['kind' => 'flight', 'title' => 'United 2222', 'start_date' => '2027-02-13', 'start_time' => '11:30', 'start_zone' => 'America/Los_Angeles', 'end_date' => '2027-02-13', 'end_time' => '15:05', 'end_zone' => 'America/Denver', 'start_place' => 'SFO', 'end_place' => 'ASE', 'travelers' => $ids('Benjamin')],
            ['kind' => 'event', 'title' => 'Skiing at Snowmass', 'start_date' => '2027-02-15', 'start_time' => '09:00', 'travelers' => []] + $denver,
            ['kind' => 'drive', 'title' => 'Drive to Denver', 'start_date' => '2027-02-18', 'start_time' => '09:00', 'end_date' => '2027-02-18', 'end_time' => '13:00', 'start_place' => 'Aspen', 'end_place' => 'Denver', 'travelers' => $ids('Jack')] + $denver,
            ['kind' => 'drive', 'title' => 'Drive to Salt Lake City', 'start_date' => '2027-02-18', 'start_time' => '10:00', 'end_date' => '2027-02-18', 'end_time' => '17:00', 'start_place' => 'Aspen', 'end_place' => 'Salt Lake City', 'travelers' => $ids('Benjamin', 'Katherine', 'William', 'Mary', 'Peter')] + $denver,
        ] as $plan) {
            $this->postJson("/trips/{$trip->id}/plans", $plan)->assertSuccessful();
        }

        return ['owner' => $owner, 'trip' => $trip->refresh(), 'people' => $people, 'parts' => $parts];
    }

    public function test_parts_say_who_is_there_when_even_without_a_flight(): void
    {
        $c = $this->skiing();
        $view = $this->itinerary($c['owner'], $c['trip']);

        self::assertSame(['Drive to Aspen', 'Aspen', 'Salt Lake City'], array_column($view['parts'], 'name'));
        self::assertSame([
            'Benjamin' => ['2027-02-13', '2027-02-22'],
            'Katherine' => ['2027-02-12', '2027-02-22'],
            'Jack' => ['2027-02-12', '2027-02-18'],
            'William' => ['2027-02-12', '2027-02-22'],
            'Mary' => ['2027-02-12', '2027-02-22'],
            'Elizabeth' => ['2027-02-13', '2027-02-18'],
            'George' => ['2027-02-13', '2027-02-18'],
            'Peter' => ['2027-02-13', '2027-02-22'],
        ], array_combine(array_column($view['lanes'], 'name'), array_map(fn (array $lane): array => [$lane['from']['on'], $lane['until']['on']], $view['lanes'])));
        self::assertSame('Everyone is together from Saturday, Feb 13 to Thursday, Feb 18.', $view['together']);
        self::assertNotContains(true, array_column($view['lanes'], 'homeward'));

        // The last part goes on after the last plan, and so does the trip.
        $page = $this->get("/trips/{$c['trip']->id}")->assertOk();
        self::assertSame(['2027-02-12', '2027-02-22'], array_values($page->viewData('props')['days']));
        $this->get('/trips')->assertOk()->assertSee('Feb 12 to 22');
    }

    public function test_what_someone_says_or_has_for_themselves_still_counts(): void
    {
        $c = $this->skiing();
        $lane = fn (string $name): array => collect($this->itinerary($c['owner'], $c['trip'])['lanes'])->where('name', $name)->sole();
        $elizabeth = Traveler::query()->whereKey($c['people']['Elizabeth'])->sole();

        // A flight the day before the part begins, and dinner on the way home.
        $this->plan($c['trip'], PlanKind::Flight, 'United 3', '2027-02-12 09:00', '2027-02-12 12:00', more: ['start_place' => 'EWR', 'end_place' => 'ASE'], for: [$elizabeth]);
        $this->plan($c['trip'], PlanKind::Event, 'Dinner in Denver', '2027-02-19 18:00', for: [$elizabeth]);
        self::assertSame(['2027-02-12', '2027-02-19', false], [$lane('Elizabeth')['from']['on'], $lane('Elizabeth')['until']['on'], $lane('Elizabeth')['homeward']]);

        $elizabeth->update(['starts_on' => '2027-02-14', 'ends_on' => '2027-02-16']);
        self::assertSame(['2027-02-14', '2027-02-16'], [$lane('Elizabeth')['from']['on'], $lane('Elizabeth')['until']['on']]);
    }

    public function test_a_lone_flight_late_in_someones_parts_is_the_one_home(): void
    {
        $c = $this->skiing();
        $george = Traveler::query()->whereKey($c['people']['George'])->sole();
        $this->plan($c['trip'], PlanKind::Flight, 'United 4', '2027-02-18 12:00', '2027-02-18 16:00', more: ['start_place' => 'ASE', 'end_place' => 'EWR'], for: [$george]);
        $lane = collect($this->itinerary($c['owner'], $c['trip'])['lanes'])->where('name', 'George')->sole();
        self::assertSame([true, '2027-02-13', '2027-02-18'], [$lane['homeward'], $lane['from']['on'], $lane['until']['on']]);
    }

    public function test_parts_that_cannot_say_change_nothing(): void
    {
        $c = $this->christmas();
        $before = $this->itinerary($c['mary'], $c['trip']);
        $path = "/trips/{$c['trip']->id}/parts";
        // For everyone, and then for one of them without dates.
        $this->actingAs($c['mary'])->postJson($path, ['name' => 'Newark', 'starts_on' => '2026-12-22', 'ends_on' => '2026-12-24'])->assertCreated();
        $this->postJson($path, ['name' => 'Boston', 'travelers' => [$c['travelers']['mary']->id]])->assertCreated();
        $after = $this->itinerary($c['mary'], $c['trip']);
        self::assertSame(['Newark', 'Boston'], array_column($after['parts'], 'name'));
        self::assertSame($before['lanes'][2], $after['lanes'][2]);
    }

    public function test_only_people_who_can_edit_the_trip_change_its_parts(): void
    {
        $c = $this->christmas();
        $viewer = $this->person('Viewer');
        $this->share($c['trip'], $viewer);
        $part = $c['trip']->parts()->create(['name' => 'Newark']);
        $part->travelers()->attach($c['travelers']['mary']);
        $calls = [['POST', "/trips/{$c['trip']->id}/parts"], ['PUT', "/parts/{$part->id}"], ['DELETE', "/parts/{$part->id}"]];
        foreach ([[$viewer, 403], [$this->person('Stranger'), 404]] as [$user, $status]) {
            foreach ($calls as [$method, $path]) {
                $this->actingAs($user)->json($method, $path, ['name' => 'Mine'])->assertStatus($status);
            }
        }
        // A stranger does not learn from a message that it exists.
        $this->putJson("/parts/{$part->id}", [])->assertNotFound();
        self::assertSame([['Newark']], [$c['trip']->parts()->pluck('name')->all()]);

        $this->actingAs($c['katherine'])->putJson("/parts/{$part->id}", ['name' => 'Newark and New York', 'starts_on' => '2026-12-20', 'ends_on' => '2026-12-22', 'travelers' => []])->assertOk();
        self::assertSame(['name' => 'Newark and New York', 'starts_on' => '2026-12-20', 'ends_on' => '2026-12-22', 'travelers' => []], array_slice(Parts::present($part->refresh()), 1));
        $this->deleteJson("/parts/{$part->id}")->assertNoContent();
        self::assertSame(0, TripPart::query()->count());
    }

    public function test_a_part_has_both_days_or_neither_and_only_the_trips_own_people(): void
    {
        $c = $this->christmas();
        $other = $this->trip($this->person('Someone'))->travelers()->firstOrFail();
        $path = "/trips/{$c['trip']->id}/parts";
        $this->actingAs($c['mary']);
        foreach ([
            'name' => ['name' => ''],
            'ends_on' => ['starts_on' => '2026-12-20'],
            'starts_on' => ['ends_on' => '2026-12-20'],
            'travelers' => ['travelers' => [$other->id]],
        ] as $field => $input) {
            $this->postJson($path, $input + ['name' => 'Newark'])->assertJsonValidationErrorFor($field);
        }
        $this->postJson($path, ['name' => 'Newark', 'starts_on' => '2026-12-22', 'ends_on' => '2026-12-20'])->assertJsonValidationErrors(['ends_on' => 'It ends before it starts.']);
        foreach (range(1, Parts::MAX) as $i) {
            $c['trip']->parts()->create(['name' => 'Part '.$i]);
        }
        $this->postJson($path, ['name' => 'One more'])->assertJsonValidationErrorFor('name');
    }

    public function test_a_plan_keeps_the_part_someone_chose_until_it_is_gone(): void
    {
        $c = $this->christmas();
        $part = $c['trip']->parts()->create(['name' => 'Newark']);
        $theirs = $this->trip($this->person('Someone'))->parts()->create(['name' => 'Private']);
        $this->actingAs($c['mary']);
        $made = $this->postJson("/trips/{$c['trip']->id}/plans", $this->planInput(['part_id' => $part->id]))->assertSuccessful();
        $plan = Plan::query()->whereKey($made->json('id'))->sole();
        self::assertSame($part->id, $plan->part_id);

        // A page from before there were parts does not send it.
        $kept = $this->putJson("/plans/{$plan->id}", $this->planInput(['title' => 'Late dinner', 'version' => $made->json('version')]))->assertOk();
        self::assertSame($part->id, $plan->refresh()->part_id);
        foreach ([$theirs->id, '01arz3ndektsv4rrffq69g5fav'] as $id) {
            $this->putJson("/plans/{$plan->id}", $this->planInput(['part_id' => $id]))->assertJsonValidationErrors(['part_id' => 'That part is not on this trip.']);
        }

        $this->deleteJson("/parts/{$part->id}")->assertNoContent();
        self::assertNull($plan->refresh()->part_id);
        // Someone who still sees it in the part is told that it changed.
        $this->putJson("/plans/{$plan->id}", $this->planInput(['version' => $kept->json('version')]))->assertConflict()->assertJsonPath('plan.part_id', null);
    }

    public function test_a_part_only_for_someone_who_leaves_the_trip_goes_with_them(): void
    {
        $c = $this->christmas();
        [$ben, $mary] = [$c['travelers']['benjamin'], $c['travelers']['mary']];
        foreach (['Only Mary' => [$mary->id], 'Both' => [$ben->id, $mary->id], 'Everyone' => []] as $name => $people) {
            $c['trip']->parts()->create(['name' => $name])->travelers()->attach($people);
        }
        $this->actingAs($c['benjamin'])->deleteJson("/travelers/{$mary->id}")->assertSuccessful();
        // Not left for everyone, which no traveler would mean.
        self::assertSame([['Both', [$ben->id]], ['Everyone', []]], array_map(fn (array $part): array => [$part['name'], $part['travelers']], Parts::of($c['trip']->refresh())));
    }

    public function test_the_page_offers_parts_only_to_people_who_can_add_them(): void
    {
        $c = $this->christmas();
        $viewer = $this->person('Viewer');
        $this->share($c['trip'], $viewer, Role::Viewer);
        $page = "/trips/{$c['trip']->id}";
        $this->actingAs($viewer)->get($page)->assertDontSee('data-action="add-part"', false);
        $this->actingAs($c['mary'])->get($page)->assertSee('data-action="add-part"', false);
        // From then on the button is with the parts.
        $c['trip']->parts()->create(['name' => 'Newark']);
        $this->get($page)->assertDontSee('data-action="add-part"', false);
    }
}
