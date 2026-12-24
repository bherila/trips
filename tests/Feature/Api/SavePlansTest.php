<?php

namespace Tests\Feature\Api;

use App\Api\V1\Scopes;
use App\Domain\Access\Role;
use App\Domain\Plans\PlanKind;
use App\Domain\Plans\SavePlan;
use App\Models\Plan;
use App\Models\Trip;
use App\Models\User;
use App\Support\RateLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Trips\BuildsTrips;
use Tests\TestCase;

/** Several plans on one trip, added or changed together. */
final class SavePlansTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    public function test_it_adds_and_changes_plans_in_the_order_given(): void
    {
        $c = $this->christmas();
        $this->connect($c['mary']);
        $new = $this->planInput(['title' => 'Skating', 'start_date' => '2026-12-22']);

        $saved = $this->save($c['trip'], [$new, ['id' => $c['flight']->id, 'notes' => 'Seat 4A', 'price_cents' => null], ['title' => 'Mary drives', 'kind' => 'ride'] + $new])->assertOk();

        self::assertSame(['Skating', 'United 1234', 'Mary drives'], array_column((array) $saved->json('data'), 'title'));
        self::assertSame([[], [$c['travelers']['benjamin']->id], [$c['travelers']['mary']->id]], array_column((array) $saved->json('data'), 'travelers'));
        // What was not sent stays, and null clears, as with one plan.
        $saved->assertJsonPath('data.1.confirmation', 'BEN123')->assertJsonPath('data.1.notes', 'Seat 4A')->assertJsonPath('data.1.price_cents', null)->assertJsonPath('data.1.start_time', '08:00');
        self::assertSame(9, $c['trip']->plans()->count());
        self::assertSame($c['mary']->id, Plan::query()->where('title', 'Skating')->sole()->created_by_id);
    }

    public function test_it_adds_a_drive_and_says_who_may_rent_the_car(): void
    {
        $c = $this->christmas();
        $this->connect($c['mary']);
        [$ben, $mary] = [$c['travelers']['benjamin']->id, $c['travelers']['mary']->id];
        $both = ['start_date' => '2026-12-25', 'travelers' => [$ben, $mary]];
        $plans = [
            $this->planInput($both + ['kind' => 'drive', 'title' => 'Drive to Boston', 'start_place' => 'Newark', 'end_place' => 'Boston']),
            $this->planInput($both + ['kind' => 'car', 'title' => 'SUV', 'renters' => [$mary, $ben]]),
        ];
        $this->save($c['trip'], $plans)->assertOk()->assertJsonPath('data.0.route', 'Newark to Boston')->assertJsonPath('data.1.renter_names', ['Benjamin', 'Mary']);
        $this->tool($c['trip'], $plans)->assertJsonPath('result.isError', false)->assertJsonPath('result.structuredContent.data.1.renter_names', ['Benjamin', 'Mary']);
    }

    public function test_one_mistake_saves_nothing_and_every_mistake_is_named(): void
    {
        $c = $this->christmas();
        $this->connect($c['mary']);
        $plans = [
            $this->planInput(['title' => 'Skating']),
            ['id' => $c['flight']->id, 'title' => 'Moved', 'start_date' => '2026-12-26'],
            ['title' => 'No day', 'kind' => 'event', 'start_zone' => 'America/New_York'],
            $this->planInput(['travelers' => ['01arz3ndektsv4rrffq69g5fav']]),
        ];

        $this->save($c['trip'], $plans)->assertUnprocessable()
            ->assertJsonPath('errors', [
                'plans' => ['Nothing was saved. Correct what is wrong and send all the plans again.'],
                'plans.1.end_date' => ['Plan 2: The end is before the start.'],
                'plans.2.start_date' => ['Plan 3: The start date field is required.'],
                'plans.3.travelers' => ['Plan 4: Choose travelers from this trip.'],
            ]);
        $said = (string) $this->tool($c['trip'], $plans)->assertJsonPath('result.isError', true)->json('result.content.0.text');
        foreach (['Nothing was saved.', 'plans.1.end_date', 'Plan 2: The end is before the start.', 'Plan 3: The start date field is required.', 'Plan 4: '] as $part) {
            self::assertStringContainsString($part, $said);
        }
        $this->assertUntouched($c['flight']);
    }

    public function test_a_plan_on_another_trip_is_as_unknown_as_one_that_does_not_exist(): void
    {
        $c = $this->christmas();
        // Mary can edit the other trip too: a call is still about one trip.
        $other = $this->trip($this->person('Someone'));
        $this->share($other, $c['mary'], Role::Editor);
        $theirs = $this->plan($other, PlanKind::Event, 'Private party', '2026-12-24');
        $this->connect($c['mary']);

        foreach ([$theirs->id, '01arz3ndektsv4rrffq69g5fav'] as $id) {
            $this->save($c['trip'], [$this->planInput(), ['id' => $id, 'title' => 'Mine']])->assertUnprocessable()
                ->assertJsonPath('errors', [
                    'plans' => ['Nothing was saved. Correct what is wrong and send all the plans again.'],
                    'plans.1.id' => ['Plan 2: No plan on this trip has this id. Leave the id out to add a new plan.'],
                ]);
        }
        self::assertSame('Private party', $theirs->refresh()->title);
        $this->assertUntouched($c['flight']);
    }

    public function test_a_plan_can_be_named_only_once(): void
    {
        $c = $this->christmas();
        $this->connect($c['mary']);

        $answer = $this->save($c['trip'], [['id' => $c['flight']->id, 'title' => 'One'], ['id' => strtoupper($c['flight']->id), 'title' => 'Two']])->assertUnprocessable();
        self::assertStringContainsString('Plan 2: another plan here has the same id.', (string) json_encode($answer->json('errors')));
        $this->assertUntouched($c['flight']);
    }

    #[TestWith([0, 422])]
    #[TestWith([20, 200])]
    #[TestWith([21, 422])]
    public function test_it_takes_1_to_20_plans(int $count, int $status): void
    {
        $c = $this->christmas();
        $this->connect($c['mary']);

        $this->save($c['trip'], array_fill(0, $count, $this->planInput()))->assertStatus($status);
        self::assertSame($status === 200 ? 27 : 7, Plan::query()->count());
    }

    public function test_what_is_not_a_list_of_plans_is_refused(): void
    {
        $c = $this->christmas();
        $this->connect($c['mary']);

        foreach ([['a' => $this->planInput()], ['dinner'], [[]], [['id' => null] + $this->planInput()], [['follows_plan_id' => $c['flight']->id] + $this->planInput()]] as $plans) {
            $this->save($c['trip'], $plans)->assertUnprocessable();
        }
        $this->assertUntouched($c['flight']);
    }

    public function test_only_someone_who_can_edit_the_trip_with_a_token_that_may_write(): void
    {
        $c = $this->christmas();
        $plans = [$this->planInput(), ['id' => $c['flight']->id, 'title' => 'Mine']];

        $this->connect($this->person('Stranger'));
        $this->save($c['trip'], $plans)->assertNotFound();
        $this->save($c['trip'], [])->assertNotFound();

        $viewer = $this->person('Viewer');
        $this->share($c['trip'], $viewer);
        $this->connect($viewer);
        $this->save($c['trip'], $plans)->assertForbidden()->assertDontSee('BEN123');
        $this->tool($c['trip'], $plans)->assertJsonPath('result.content.0.text', 'You can view this trip but not change it.');

        $this->connect($c['mary'], [Scopes::MCP_USE, Scopes::TRIPS_READ]);
        $this->save($c['trip'], $plans)->assertForbidden()->assertJsonPath('reason', 'missing_scope');
        $this->assertUntouched($c['flight']);
    }

    public function test_the_trips_limit_counts_every_plan(): void
    {
        $c = $this->christmas();
        $this->connect($c['mary']);
        $row = $c['trip']->plans()->where('title', 'Christmas Eve dinner')->sole()->getAttributes();
        Plan::query()->insert(array_map(fn (int $n): array => ['id' => strtolower((string) str()->ulid()), 'title' => 'Filler'] + $row, range(1, SavePlan::MAX_PLANS - 8)));
        self::assertSame(SavePlan::MAX_PLANS - 1, $c['trip']->plans()->count());

        $this->save($c['trip'], [$this->planInput(), $this->planInput()])->assertUnprocessable()
            ->assertJsonPath('errors', [
                'plans' => ['Nothing was saved. Correct what is wrong and send all the plans again.'],
                'plans.1.title' => ['Plan 2: This trip has reached its limit of 300 plans.'],
            ]);
        self::assertSame(SavePlan::MAX_PLANS - 1, $c['trip']->plans()->count());
        // A change adds nothing to it.
        $this->save($c['trip'], [$this->planInput(), ['id' => $c['flight']->id, 'notes' => 'x']])->assertOk();
    }

    /** A ride 25 minutes after landing moves with the flight, whichever of them comes first. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_a_ride_still_follows_a_flight_changed_in_the_same_call(bool $flightFirst): void
    {
        $c = $this->christmas();
        $ride = $this->ride($c['trip'], $c['flight']);
        $this->connect($c['mary']);
        $plans = [['id' => $c['flight']->id, 'end_time' => '18:00'], ['id' => $ride->id, 'notes' => 'Blue car']];

        $answer = $this->save($c['trip'], $flightFirst ? $plans : array_reverse($plans))->assertOk();
        $shown = array_column((array) $answer->json('data'), null, 'id')[$ride->id];
        self::assertSame(['18:25', 'Blue car', true], [$shown['start_time'], $shown['notes'], $shown['follows']]);
        self::assertSame([$c['flight']->id, 'Blue car'], [$ride->refresh()->follows_plan_id, $ride->notes]);
    }

    public function test_a_ride_given_its_own_time_stops_following(): void
    {
        $c = $this->christmas();
        $ride = $this->ride($c['trip'], $c['flight']);
        $this->connect($c['mary']);

        $this->save($c['trip'], [['id' => $ride->id, 'start_time' => '19:00'], ['id' => $c['flight']->id, 'end_time' => '18:00']])->assertOk()
            ->assertJsonPath('data.0.start_time', '19:00')->assertJsonPath('data.0.follows', false);
    }

    public function test_saving_lists_has_a_limit_of_its_own_and_counts_as_a_write(): void
    {
        $c = $this->christmas();
        $this->connect($c['mary']);
        foreach (range(1, RateLimits::API_PLAN_LISTS_PER_MINUTE) as $ignored) {
            $this->save($c['trip'], [['id' => $c['flight']->id]])->assertOk();
        }
        $this->save($c['trip'], [['id' => $c['flight']->id]])->assertTooManyRequests();

        // Other writes go on, with these taken off what is left.
        $left = $this->patchJson("/api/v1/plans/{$c['flight']->id}", ['notes' => 'x'])->assertOk()->headers->get('X-RateLimit-Remaining');
        self::assertLessThanOrEqual(RateLimits::API_WRITES_PER_MINUTE - RateLimits::API_PLAN_LISTS_PER_MINUTE - 1, (int) $left);
    }

    private function ride(Trip $trip, Plan $flight): Plan
    {
        return $this->plan($trip, PlanKind::Ride, 'Mary picks up Benjamin', '2026-12-23 16:50', more: ['follows_plan_id' => $flight->id, 'follows_edge' => 'end', 'follows_minutes' => 25]);
    }

    private function assertUntouched(Plan $flight): void
    {
        self::assertSame('United 1234', $flight->refresh()->title);
        self::assertSame(7, $flight->trip->plans()->count());
    }

    /** @param list<string>|null $scopes */
    private function connect(User $user, ?array $scopes = null): void
    {
        Passport::actingAs($user, $scopes ?? Scopes::mcp());
        $this->withToken('test');
    }

    /**
     * @param  array<mixed>  $plans
     * @return TestResponse<Response>
     */
    private function save(Trip $trip, array $plans): TestResponse
    {
        return $this->patchJson("/api/v1/trips/{$trip->id}/plans", ['plans' => $plans]);
    }

    /**
     * @param  array<mixed>  $plans
     * @return TestResponse<Response>
     */
    private function tool(Trip $trip, array $plans): TestResponse
    {
        $hello = ['jsonrpc' => '2.0', 'id' => 0, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'Tests', 'version' => '1']]];
        $session = (string) $this->postJson('/api/v1/mcp', $hello)->assertOk()->headers->get('Mcp-Session-Id');

        return $this->postJson('/api/v1/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'plans_save', 'arguments' => ['trip' => $trip->id, 'plans' => $plans]]],
            ['Mcp-Session-Id' => $session, 'Mcp-Protocol-Version' => '2025-06-18'])->assertOk();
    }
}
