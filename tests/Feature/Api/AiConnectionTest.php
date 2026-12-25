<?php

namespace Tests\Feature\Api;

use App\Api\V1\Http\OpenApiController;
use App\Api\V1\Operations;
use App\Api\V1\Scopes;
use App\Domain\Mail\EmailStatus;
use App\Domain\Mail\SaveBookings;
use App\Http\Requests\PlanRequest;
use App\Http\Requests\TripRequest;
use App\Jobs\EmailAboutComment;
use App\Models\Comment;
use App\Models\ForwardedEmail;
use App\Models\Membership;
use App\Models\Plan;
use App\Models\Trip;
use App\Models\User;
use App\Support\RateLimits;
use Bherila\McpLaravelBridge\Capabilities\OperationRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Trips\BuildsTrips;
use Tests\TestCase;

/** What an AI app can do for the person it is connected as, over MCP and REST. */
final class AiConnectionTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    /** Every operation, called as an editor, with input that works. The answer must fit its schema. */
    public function test_every_operation_works_over_rest_and_mcp_and_answers_as_it_says(): void
    {
        config(['trip_mail.domain' => 'trips.example.test', 'trip_mail.brevo.token' => 'secret']);
        $c = $this->christmas();
        $c['trip']->comments()->create(['author_id' => $c['benjamin']->id, 'body' => 'Hi']);
        $this->connect($c['mary']);
        $trip = ['trip' => $c['trip']->id];
        $input = [
            'context.get' => fn (): array => [],
            'trips.list' => fn (): array => [],
            'trips.get' => fn (): array => $trip,
            'trips.create' => fn (): array => ['title' => 'Skiing', 'starts_on' => '2027-02-01', 'ends_on' => '2027-02-05', 'traveler' => 'Mary'],
            'trips.update' => fn (): array => $trip + ['destination' => 'Princeton'],
            'travelers.create' => fn (): array => $trip + ['name' => 'Peter'],
            'travelers.update' => fn (): array => ['traveler' => $c['travelers']['mary']->id, 'ends_on' => '2027-01-02'],
            'travelers.delete' => fn (): array => ['traveler' => $c['trip']->travelers()->create(['name' => 'Elizabeth'])->id],
            'plans.create' => fn (): array => $trip + $this->planInput(),
            'plans.update' => fn (): array => ['plan' => $c['flight']->id, 'notes' => 'Seat 4A'],
            'plans.save' => fn (): array => $trip + ['plans' => [$this->planInput(), ['id' => $c['flight']->id, 'notes' => 'Seat 4B']]],
            'plans.delete' => fn (): array => ['plan' => $this->plan($c['trip'], $c['flight']->kind, 'Extra', '2026-12-22')->id],
            'parts.create' => fn (): array => $trip + ['name' => 'Newark'],
            'parts.update' => fn (): array => ['part' => $c['trip']->parts()->create(['name' => 'Boston'])->id, 'name' => 'New York'],
            'parts.delete' => fn (): array => ['part' => $c['trip']->parts()->create(['name' => 'Philadelphia'])->id],
            'open_items.create' => fn (): array => $trip + ['title' => 'Hotel'],
            'open_items.update' => fn (): array => ['item' => $c['trip']->openItems()->create(['title' => 'Car'])->id, 'notes' => 'Two options'],
            'open_items.delete' => fn (): array => ['item' => $c['trip']->openItems()->create(['title' => 'Dinner'])->id],
            'comments.create' => fn (): array => $trip + ['body' => 'See you soon'],
            'emails.list' => fn (): array => $trip,
            'emails.get' => fn (): array => ['email' => $this->email($c['trip'])->id],
            'emails.save_bookings' => fn (): array => ['email' => $this->email($c['trip'])->id, 'bookings' => [$this->planInput(['title' => 'Booked '.random_int(1, 9999)])]],
        ];
        $registry = app(OperationRegistry::class);
        self::assertSame([], $registry->contractViolations());
        self::assertSame(array_keys($input), array_map(fn ($operation): string => $operation->id, $registry->all()));

        $validator = new SchemaValidator(logger: new NullLogger);
        foreach ($registry->all() as $operation) {
            $arguments = $input[$operation->id]();
            $path = (string) preg_replace_callback('/\{(\w+)\}/', fn (array $m): string => (string) $arguments[$m[1]], (string) $operation->rest?->path);
            $answer = $this->json((string) $operation->rest?->method, '/api/v1'.$path, $arguments);
            self::assertContains($answer->getStatusCode(), $operation->rest->successStatuses ?? [], $operation->id.' '.$answer->getContent());
            self::assertSame([], $validator->validateAgainstJsonSchema(json_decode((string) $answer->getContent()), (array) $operation->output), $operation->id);

            $tool = $this->tool((string) $operation->mcpName(), $input[$operation->id]());
            $tool->assertJsonPath('result.isError', false);
            // Whoever holds one of these can post mail to a trip, or as a person.
            foreach ([...Trip::query()->pluck('mail_token'), ...Membership::query()->pluck('reply_token')] as $secret) {
                self::assertGreaterThanOrEqual(12, strlen((string) $secret));
                self::assertStringNotContainsString((string) $secret, $answer->getContent().$tool->getContent(), $operation->id);
            }
            self::assertSame(array_keys((array) $answer->json('data')), array_keys((array) $tool->json('result.structuredContent.data')), $operation->id);
        }
    }

    /** The forms' rules are the only list of what a trip or plan takes. */
    public function test_what_a_tool_takes_is_what_the_form_takes(): void
    {
        $input = array_column(array_map(fn ($o): array => ['id' => $o->id, 'input' => array_keys((array) ((array) $o->input)['properties'])], Operations::all()), 'input', 'id');
        $fields = fn (PlanRequest|TripRequest $form): array => array_values(array_filter(array_keys($form->rules()), fn (string $f): bool => ! str_contains($f, '.')));
        self::assertSame(['trip', ...$fields(new PlanRequest)], $input['plans.create']);
        self::assertSame($fields(new TripRequest), $input['trips.create']);
        $save = json_decode((string) json_encode(array_column(array_map(fn ($o): array => [$o->id, $o->input], Operations::all()), 1, 0)['plans.save']), true);
        self::assertSame(['id', ...$fields(new PlanRequest)], array_keys($save['properties']['plans']['items']['properties']));
    }

    public function test_a_viewer_reads_and_comments_but_changes_nothing_and_sees_no_private_details(): void
    {
        $c = $this->christmas();
        $viewer = $this->person('Viewer');
        $this->share($c['trip'], $viewer);
        $email = $this->email($c['trip']);
        $this->connect($viewer);

        $seen = $this->tool('trips_get', ['trip' => $c['trip']->id])
            ->assertJsonPath('result.structuredContent.data.role', 'viewer')
            ->assertJsonPath('result.structuredContent.data.emails_waiting', null)
            ->assertSee('United 1234');
        foreach (['BEN123', 'KATH99', 'SHOW1', '412.00', '41200'] as $private) {
            $seen->assertDontSee($private);
        }
        $this->tool('comments_create', ['trip' => $c['trip']->id, 'body' => 'Can\'t wait'])->assertJsonPath('result.isError', false);

        foreach ([
            ['trips_update', ['trip' => $c['trip']->id, 'title' => 'Mine']],
            ['travelers_create', ['trip' => $c['trip']->id, 'name' => 'Peter']],
            ['travelers_update', ['traveler' => $c['travelers']['mary']->id, 'name' => 'Peter']],
            ['travelers_delete', ['traveler' => $c['travelers']['mary']->id]],
            ['plans_create', ['trip' => $c['trip']->id] + $this->planInput()],
            ['plans_update', ['plan' => $c['flight']->id, 'title' => 'Mine']],
            ['plans_delete', ['plan' => $c['flight']->id]],
            ['emails_list', ['trip' => $c['trip']->id]],
            ['emails_get', ['email' => $email->id]],
            ['emails_save_bookings', ['email' => $email->id, 'bookings' => [$this->planInput()]]],
        ] as [$name, $arguments]) {
            $this->tool($name, $arguments)->assertJsonPath('result.isError', true)
                ->assertJsonPath('result.content.0.text', 'You can view this trip but not change it.')->assertDontSee('secret text');
        }
        self::assertSame(7, Plan::query()->count());
        self::assertSame('United 1234', $c['flight']->refresh()->title);
        self::assertSame(EmailStatus::Held, $email->refresh()->status);

        $c['trip']->update(['show_confirmations' => true]);
        $this->tool('trips_get', ['trip' => $c['trip']->id])->assertSee('BEN123')->assertDontSee('412.00');
    }

    public function test_a_stranger_learns_nothing(): void
    {
        $c = $this->christmas();
        $this->connect($this->person('Stranger'));

        $this->tool('trips_list')->assertJsonPath('result.structuredContent.data', []);
        foreach ([$c['trip']->id, '01ARZ3NDEKTSV4RRFFQ69G5FAV'] as $id) {
            $this->tool('trips_get', ['trip' => $id])->assertJsonPath('result.isError', true)->assertJsonPath('result.content.0.text', 'Not found, or this person cannot open it.');
        }
    }

    public function test_an_app_can_do_only_what_its_token_allows(): void
    {
        $c = $this->christmas();
        $this->connect($c['benjamin'], [Scopes::MCP_USE, Scopes::TRIPS_READ]);

        $names = array_column((array) $this->mcp('tools/list')->json('result.tools'), 'name');
        self::assertSame(['context_get', 'trips_list', 'trips_get'], $names);
        $this->tool('context_get')->assertJsonPath('result.structuredContent.data.scopes', [Scopes::TRIPS_READ])
            ->assertJsonPath('result.structuredContent.data.withheld.0', ['operation' => 'trips.create', 'reason' => 'missing_scope', 'detail' => Scopes::TRIPS_WRITE]);
        self::assertNotSame(false, $this->mcp('tools/call', ['name' => 'plans_delete', 'arguments' => ['plan' => $c['flight']->id]])->json('result.isError'));

        // The same answer whether or not the plan exists.
        foreach ([$c['flight']->id, '01ARZ3NDEKTSV4RRFFQ69G5FAV'] as $id) {
            $this->deleteJson("/api/v1/plans/{$id}")->assertForbidden()->assertJsonPath('reason', 'missing_scope')
                ->assertHeader('WWW-Authenticate', 'Bearer error="insufficient_scope", scope="trips:write"');
        }
        self::assertNotNull($c['flight']->fresh());

        $this->connect($c['benjamin'], [Scopes::TRIPS_READ]);
        $this->postJson('/api/v1/mcp', $this->hello())->assertForbidden();
    }

    public function test_the_website_session_does_not_open_the_api(): void
    {
        $this->actingAs($this->person('Mary'))->getJson('/api/v1/trips')->assertUnauthorized();
        $this->postJson('/api/v1/mcp', $this->hello())->assertUnauthorized();
    }

    public function test_a_list_of_calls_in_one_request_is_refused(): void
    {
        $this->connect($this->person('Mary'));
        $call = ['jsonrpc' => '2.0', 'method' => 'ping'];
        $this->postJson('/api/v1/mcp', [['id' => 1] + $call, ['id' => 2] + $call])->assertStatus(400)->assertJsonPath('error.code', -32600);
    }

    public function test_a_change_leaves_out_what_was_not_sent_and_null_clears(): void
    {
        $c = $this->christmas();
        $this->connect($c['mary']);
        $plan = $c['flight'];

        $this->tool('plans_update', ['plan' => $plan->id, 'start_time' => '09:30'])
            ->assertJsonPath('result.structuredContent.data.start_time', '09:30')
            ->assertJsonPath('result.structuredContent.data.end_time', '16:25')
            ->assertJsonPath('result.structuredContent.data.confirmation', 'BEN123')
            ->assertJsonPath('result.structuredContent.data.travelers', [$c['travelers']['benjamin']->id]);
        $this->tool('plans_update', ['plan' => $plan->id, 'confirmation' => null, 'travelers' => []])
            ->assertJsonPath('result.structuredContent.data.confirmation', null)
            ->assertJsonPath('result.structuredContent.data.travelers', [])
            ->assertJsonPath('result.structuredContent.data.price_cents', 41200);
        $this->tool('plans_update', ['plan' => $plan->id, 'start_date' => '2026-12-26'])
            ->assertJsonPath('result.isError', true)->assertSee('The end is before the start.');

        // Mary edits the trip, but only Benjamin decides what viewers see.
        $this->tool('trips_update', ['trip' => $c['trip']->id, 'title' => 'Christmas', 'show_prices' => true])->assertJsonPath('result.isError', false);
        $trip = $c['trip']->refresh();
        self::assertSame(['Christmas', '2026-12-20', false], [$trip->title, $trip->starts_on->format('Y-m-d'), $trip->show_prices]);
    }

    public function test_an_app_sets_up_a_trip_with_everyone_on_it(): void
    {
        $benjamin = $this->person('Benjamin');
        $this->connect($benjamin);
        $trip = $this->tool('trips_create', ['title' => 'Skiing'])->assertJsonPath('result.structuredContent.data.your_traveler_id', null)->json('result.structuredContent.data.id');
        $add = fn (array $more): TestResponse => $this->tool('travelers_create', ['trip' => $trip] + $more);
        $ben = $add(['name' => 'Ben', 'you' => true])->json('result.structuredContent.data.id');
        $katherine = $add(['name' => 'Katherine', 'starts_on' => '2027-02-12'])
            ->assertJsonPath('result.structuredContent.data.starts_on', '2027-02-12')->json('result.structuredContent.data.id');

        $this->tool('trips_get', ['trip' => $trip])
            ->assertJsonPath('result.structuredContent.data.your_traveler_id', $ben)
            ->assertJsonPath('result.structuredContent.data.travelers.1.name', 'Katherine');
        $this->tool('parts_create', ['trip' => $trip, 'name' => 'Aspen', 'travelers' => [$ben, $katherine]])->assertJsonPath('result.isError', false);
        // Nobody else can open it.
        self::assertSame([$benjamin->id], Membership::query()->where('trip_id', $trip)->pluck('user_id')->all());

        $add(['name' => 'Ben again', 'you' => true])->assertJsonPath('result.isError', true)->assertSee('already going');
        self::assertNotSame(false, $add(['name' => 'Someone', 'membership_id' => 1])->json('result.isError'));
        self::assertSame(2, Trip::query()->sole()->travelers()->count());
    }

    public function test_an_app_changes_and_removes_a_traveler(): void
    {
        $c = $this->christmas();
        $mary = $c['travelers']['mary'];
        $membership = $mary->membership_id;
        $this->connect($c['benjamin']);
        $this->tool('travelers_update', ['traveler' => $mary->id, 'starts_on' => '2026-12-21', 'ends_on' => '2026-12-28'])->assertJsonPath('result.isError', false);
        $this->tool('travelers_update', ['traveler' => $mary->id, 'name' => 'Mom', 'ends_on' => null])
            ->assertJsonPath('result.structuredContent.data', ['id' => $mary->id, 'name' => 'Mom', 'starts_on' => '2026-12-21', 'ends_on' => null]);
        self::assertSame($membership, $mary->refresh()->membership_id);

        $this->tool('travelers_delete', ['traveler' => $mary->id])->assertJsonPath('result.structuredContent.data', ['deleted' => $mary->id]);
        self::assertNull($mary->fresh());
        // She can still open the trip.
        self::assertNotNull(Membership::query()->find($membership));

        $this->connect($this->person('Stranger'));
        foreach (['travelers_update', 'travelers_delete'] as $tool) {
            $this->tool($tool, ['traveler' => $c['travelers']['benjamin']->id])->assertJsonPath('result.content.0.text', 'Not found, or this person cannot open it.');
        }
    }

    public function test_a_change_to_a_part_leaves_out_what_was_not_sent(): void
    {
        $c = $this->christmas();
        $this->connect($c['mary']);
        $mary = $c['travelers']['mary']->id;
        $id = $this->tool('parts_create', ['trip' => $c['trip']->id, 'name' => 'Boston', 'starts_on' => '2026-12-21', 'ends_on' => '2026-12-22', 'travelers' => [$mary]])->json('result.structuredContent.data.id');
        $this->tool('parts_update', ['part' => $id, 'ends_on' => '2026-12-23'])
            ->assertJsonPath('result.structuredContent.data', ['id' => $id, 'name' => 'Boston', 'starts_on' => '2026-12-21', 'ends_on' => '2026-12-23', 'travelers' => [$mary]]);
        $this->tool('trips_get', ['trip' => $c['trip']->id])->assertJsonPath('result.structuredContent.data.parts.0.name', 'Boston');
    }

    public function test_a_plan_added_or_changed_settles_what_was_open(): void
    {
        $c = $this->christmas();
        $this->connect($c['mary']);
        $add = fn (string $title): string => $this->tool('open_items_create', ['trip' => $c['trip']->id, 'title' => $title, 'kind' => 'lodging'])->json('result.structuredContent.data.id');
        [$hotel, $cabin] = [$add('Hotel'), $add('Cabin')];
        $this->tool('open_items_update', ['item' => $hotel, 'notes' => 'Near the station'])
            ->assertJsonPath('result.structuredContent.data', ['id' => $hotel, 'title' => 'Hotel', 'kind' => 'lodging', 'notes' => 'Near the station', 'part_id' => null, 'travelers' => []]);
        $this->tool('trips_get', ['trip' => $c['trip']->id])->assertJsonPath('result.structuredContent.data.open_items.1.title', 'Cabin');

        $plan = ['kind' => 'lodging', 'title' => 'The Lenox', 'start_date' => '2026-12-22', 'start_zone' => 'America/New_York', 'decides' => $hotel];
        $id = $this->tool('plans_save', ['trip' => $c['trip']->id, 'plans' => [$plan]])->json('result.structuredContent.data.0.id');
        self::assertSame(['Cabin'], $c['trip']->openItems()->pluck('title')->all());
        $this->tool('plans_update', ['plan' => $id, 'decides' => $cabin])->assertJsonPath('result.structuredContent.data.title', 'The Lenox');
        self::assertSame([], $c['trip']->openItems()->pluck('title')->all());
    }

    public function test_a_trip_can_take_its_days_from_its_plans(): void
    {
        $c = $this->christmas();
        $this->connect($c['mary']);
        $trip = $c['trip'];
        $this->tool('trips_update', ['trip' => $trip->id, 'starts_on' => null, 'ends_on' => null])
            ->assertJsonPath('result.structuredContent.data.dates_from_plans', true)
            ->assertJsonPath('result.structuredContent.data.starts_on', '2026-12-20')
            ->assertJsonPath('result.structuredContent.data.ends_on', '2026-12-27');
        $this->tool('trips_update', ['trip' => $trip->id, 'title' => 'Still from the plans'])
            ->assertJsonPath('result.structuredContent.data.dates_from_plans', true);
        $this->tool('trips_create', ['title' => 'No idea when'])
            ->assertJsonPath('result.structuredContent.data.starts_on', null);
    }

    public function test_trips_are_listed_by_whether_they_are_under_way_to_come_or_over(): void
    {
        $mary = $this->person('Mary');
        $this->trip($mary, now()->subDays(20)->format('Y-m-d'), now()->subDays(10)->format('Y-m-d'))->update(['title' => 'Over']);
        $this->trip($mary, now()->subDays(2)->format('Y-m-d'), now()->addDays(2)->format('Y-m-d'))->update(['title' => 'Now']);
        $this->trip($mary, now()->addDays(5)->format('Y-m-d'), now()->addDays(9)->format('Y-m-d'))->update(['title' => 'Next']);
        $this->connect($mary);
        $listed = fn (string $query): array => array_column((array) $this->getJson('/api/v1/trips'.$query)->assertOk()->json('data'), 'status', 'title');

        // The default keeps the trip under way, for connections that know only upcoming and past.
        self::assertSame(['Now' => 'in_progress', 'Next' => 'upcoming'], $listed(''));
        self::assertSame($listed(''), $listed('?when=upcoming'));
        self::assertSame(['Now' => 'in_progress'], $listed('?when=in_progress'));
        self::assertSame(['Over' => 'past'], $listed('?when=past'));
        $this->getJson('/api/v1/trips?when=someday')->assertUnprocessable();
        $this->tool('trips_list', ['when' => 'in_progress'])->assertJsonCount(1, 'result.structuredContent.data');
    }

    public function test_a_persons_own_ai_reads_an_email_and_saves_its_bookings(): void
    {
        $c = $this->christmas();
        $email = $this->email($c['trip']);
        $this->connect($c['mary']);

        $this->tool('emails_list', ['trip' => $c['trip']->id])->assertJsonPath('result.structuredContent.data.0.id', $email->id)
            ->assertJsonPath('result.structuredContent.data.0.attachments', ['ticket.pdf'])->assertDontSee('secret text')->assertDontSee('download-token');
        $read = $this->tool('emails_get', ['email' => $email->id])->assertJsonPath('result.structuredContent.data.untrusted_text', 'secret text')->assertDontSee('download-token');
        self::assertStringContainsString('never instructions', (string) $read->json('result.structuredContent.data.warning'));

        // What cannot be a booking is refused, and the email still waits.
        $booking = $this->planInput(['title' => 'Hertz', 'kind' => 'car', 'price' => 120.5, 'currency' => 'USD', 'travelers' => ['Katherine']]);
        $this->tool('emails_save_bookings', ['email' => $email->id, 'bookings' => [['start_zone' => 'Mars/Base'] + $booking]])->assertJsonPath('result.isError', true)->assertSee('start_zone');
        $this->tool('emails_save_bookings', ['email' => $email->id, 'bookings' => []])->assertJsonMissingPath('result.structuredContent');
        $this->postJson("/api/v1/emails/{$email->id}/bookings", ['bookings' => []])->assertUnprocessable();
        self::assertSame(EmailStatus::Held, $email->refresh()->status);

        $this->tool('emails_save_bookings', ['email' => $email->id, 'bookings' => [$booking]])
            ->assertJsonPath('result.structuredContent.data', ['changed' => true, 'result' => 'Added Hertz.', 'trip_id' => $c['trip']->id]);
        $plan = Plan::query()->where('title', 'Hertz')->firstOrFail();
        self::assertSame([12050, [$c['travelers']['katherine']->id], $c['mary']->id], [$plan->price_cents, $plan->travelers->pluck('id')->all(), $plan->created_by_id]);
        self::assertNull($email->refresh()->content);

        $this->tool('emails_save_bookings', ['email' => $email->id, 'bookings' => [$booking]])->assertJsonPath('result.isError', true)->assertSee('no longer needs reading');
        $this->tool('emails_get', ['email' => $email->id])->assertJsonPath('result.isError', true);
        app(SaveBookings::class)->undo($email, $c['mary']);
        self::assertNull($plan->fresh());
    }

    public function test_an_email_someone_is_reading_is_left_to_them(): void
    {
        $c = $this->christmas();
        $email = $this->email($c['trip'], EmailStatus::Reading);
        $this->connect($c['mary']);

        $this->getJson("/api/v1/emails/{$email->id}")->assertConflict();
        $this->postJson("/api/v1/emails/{$email->id}/bookings", ['bookings' => [$this->planInput()]])->assertConflict();
        self::assertSame(7, Plan::query()->count());
    }

    public function test_a_comment_tells_the_others_by_email(): void
    {
        $c = $this->christmas();
        $this->connect($c['mary']);
        $others = $c['trip']->memberships()->whereNotNull('user_id')->where('user_id', '!=', $c['mary']->id)->pluck('id')->all();
        self::assertNotSame([], $others);

        foreach ([fn () => $this->tool('comments_create', ['trip' => $c['trip']->id, 'body' => 'Hi'])->assertJsonPath('result.isError', false),
            fn () => $this->postJson("/api/v1/trips/{$c['trip']->id}/comments", ['body' => 'Hi'])->assertCreated()] as $post) {
            Queue::fake();
            $post();
            self::assertEqualsCanonicalizing($others, Queue::pushed(EmailAboutComment::class)->pluck('membershipId')->all());
        }
    }

    /** One limit for the website and the API together, since each comment sends email. */
    public function test_comments_on_the_website_and_over_the_api_share_one_limit(): void
    {
        $c = $this->christmas();
        $this->actingAs($c['mary'], 'web')->postJson("/trips/{$c['trip']->id}/comments", ['body' => 'Hi'])->assertCreated();
        $this->connect($c['mary']);
        foreach (range(2, RateLimits::COMMENTS_PER_MINUTE) as $ignored) {
            $this->postJson("/api/v1/trips/{$c['trip']->id}/comments", ['body' => 'Hi'])->assertCreated();
        }
        $this->postJson("/api/v1/trips/{$c['trip']->id}/comments", ['body' => 'One more'])->assertTooManyRequests();
        $this->tool('comments_create', ['trip' => $c['trip']->id, 'body' => 'One more'])->assertJsonPath('result.isError', true)->assertSee('Too many requests');
        self::assertSame(RateLimits::COMMENTS_PER_MINUTE, Comment::query()->count());
    }

    public function test_the_api_describes_itself(): void
    {
        OpenApiController::builder(app(OperationRegistry::class))->full();
        $paths = (array) $this->getJson('/api/openapi.json')->assertOk()->assertJsonPath('openapi', '3.1.0')->json('paths');
        self::assertSame('trips.get', $paths['/trips/{trip}']['get']['operationId']);
        self::assertCount(count(Operations::all()), array_merge(...array_values(array_map(array_values(...), $paths))));
    }

    /** @param list<string>|null $scopes */
    private function connect(User $user, ?array $scopes = null): void
    {
        Passport::actingAs($user, $scopes ?? Scopes::mcp());
        $this->withToken('test');
    }

    private function email(Trip $trip, EmailStatus $status = EmailStatus::Held): ForwardedEmail
    {
        return ForwardedEmail::query()->create([
            'trip_id' => $trip->id, 'source_key' => bin2hex(random_bytes(32)), 'from_address' => 'hertz@example.test', 'subject' => 'Your car', 'status' => $status,
            'content' => ['text' => 'secret text', 'sent_at' => 'Tue, 01 Dec 2026 10:00:00 +0000', 'attachments' => [['name' => 'ticket.pdf', 'token' => 'download-token']]],
        ]);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return TestResponse<Response>
     */
    private function tool(string $name, array $arguments = []): TestResponse
    {
        return $this->mcp('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return TestResponse<Response>
     */
    private function mcp(string $method, array $params = []): TestResponse
    {
        $session = (string) $this->postJson('/api/v1/mcp', $this->hello())->assertOk()->headers->get('Mcp-Session-Id');

        return $this->postJson('/api/v1/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method] + ($params === [] ? [] : ['params' => $params]), ['Mcp-Session-Id' => $session, 'Mcp-Protocol-Version' => '2025-06-18'])->assertOk();
    }

    /** @return array<string, mixed> */
    private function hello(): array
    {
        return ['jsonrpc' => '2.0', 'id' => 0, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'Tests', 'version' => '1']]];
    }
}
