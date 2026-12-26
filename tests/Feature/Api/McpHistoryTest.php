<?php

namespace Tests\Feature\Api;

use App\Api\V1\Scopes;
use App\Domain\Plans\PlanKind;
use App\Models\RequestHistory;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Trips\BuildsTrips;
use Tests\TestCase;

final class McpHistoryTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    private string $session;

    public function test_a_rejected_batch_keeps_the_submitted_legs_and_invalid_fields_then_a_retry_names_the_saved_plans(): void
    {
        $user = $this->person('Robin');
        $trip = $this->trip($user);
        $this->connect($user);
        $arguments = ['trip' => $trip->id, 'plans' => [
            $this->planInput(['title' => 'Outbound']),
            $this->planInput(['title' => 'Return', 'start_zone' => 'Invalid/Zone']),
        ]];
        $this->tool('plans_save', $arguments)->assertJsonPath('result.isError', true);
        $failed = RequestHistory::query()->where('operation', 'mcp.plans.save')->sole();
        self::assertSame($user->id, $failed->user_id);
        self::assertSame($trip->id, $failed->trip_id);
        self::assertSame('tool:422', $failed->outcome);
        self::assertEquals($arguments, $failed->payload['arguments']);
        self::assertContains('plans.1.start_zone', $failed->payload['invalid_fields']);
        self::assertStringNotContainsString('Outbound', (string) $failed->getRawOriginal('payload'));
        self::assertSame(0, $trip->plans()->count());

        $arguments['plans'][1]['start_zone'] = 'America/New_York';
        $result = $this->tool('plans_save', $arguments)->assertJsonPath('result.isError', false);
        $saved = RequestHistory::query()->where('operation', 'mcp.plans.save')->where('outcome', 'tool:200')->sole();
        self::assertSame(array_column($result->json('result.structuredContent.data'), 'id'), $saved->payload['plan_ids']);
        self::assertSame(3, RequestHistory::query()->count());
    }

    public function test_a_schema_refusal_keeps_only_recognized_fields_even_inside_a_plan_and_never_credentials(): void
    {
        $user = $this->person('Robin');
        $trip = $this->trip($user);
        $this->connect($user);
        $this->tool('plans_save', ['trip' => $trip->id, 'plans' => [
            ['title' => 'Return', 'token' => 'discard-unknown', 'notes' => ['token' => 'discard-nested']],
        ]]);
        $entry = RequestHistory::query()->where('operation', 'mcp.plans.save')->sole();
        self::assertSame('not_dispatched:200', $entry->outcome);
        self::assertSame('Return', $entry->payload['arguments']['plans'][0]['title']);
        $stored = json_encode($entry->payload, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('discard', $stored);
        self::assertStringNotContainsString($this->session, $stored);
        self::assertSame(0, $trip->plans()->count());
    }

    public function test_foreign_and_unknown_calls_keep_only_metadata_and_reads_do_not_copy_responses(): void
    {
        $trip = $this->trip($this->person('Robin'));
        $user = $this->person('Sunny');
        $mine = $this->trip($user);
        $this->connect($user);
        $this->tool('plans_create', ['trip' => $trip->id] + $this->planInput())->assertJsonPath('result.isError', true);
        $this->tool('not_a_registered_tool', ['trip' => $mine->id, 'notes' => 'ignore me']);
        $this->tool('trips_get', ['trip' => $mine->id])->assertJsonPath('result.isError', false);

        self::assertSame(4, RequestHistory::query()->count());
        self::assertSame(3, RequestHistory::query()->whereNull('trip_id')->whereNull('payload')->count());
        self::assertSame(['arguments' => ['trip' => $mine->id]], RequestHistory::query()->where('trip_id', $mine->id)->sole()->payload);
        self::assertSame(0, RequestHistory::query()->where('operation', 'like', '%not_a_registered_tool%')->count());
    }

    public function test_viewers_can_post_comments_but_cannot_attach_plans_even_on_schema_rejection(): void
    {
        $trip = $this->trip($this->person('Robin'));
        $user = $this->person('Sunny');
        $this->share($trip, $user);
        $this->connect($user);
        $this->tool('plans_save', ['trip' => $trip->id, 'plans' => [['title' => 'Private', 'notes' => ['wrong']]]]);
        $entry = RequestHistory::query()->where('operation', 'mcp.plans.save')->sole();
        self::assertNull($entry->trip_id);
        self::assertNull($entry->payload);

        Queue::fake();
        $this->tool('comments_create', ['trip' => $trip->id, 'body' => 'Good morning'])->assertJsonPath('result.isError', false);
        $comment = RequestHistory::query()->where('operation', 'mcp.comments.create')->sole();
        self::assertSame($trip->id, $comment->trip_id);
        self::assertSame('Good morning', $comment->payload['arguments']['body']);
    }

    public function test_creation_and_child_deletion_keep_the_trip_link_and_are_erased_with_it(): void
    {
        $user = $this->person('Robin');
        $this->connect($user);
        $reply = $this->tool('trips_create', ['title' => 'Weekend'])->assertJsonPath('result.isError', false);
        $trip = Trip::query()->findOrFail((string) $reply->json('result.structuredContent.data.id'));
        $plan = $this->plan($trip, PlanKind::Event, 'Concert', '2026-12-25');
        $this->tool('plans_delete', ['plan' => $plan->id])->assertJsonPath('result.isError', false);
        self::assertSame(2, RequestHistory::query()->where('trip_id', $trip->id)->count());
        self::assertSame(0, $trip->plans()->count());
        $trip->delete();
        self::assertSame(['mcp.initialize'], RequestHistory::query()->pluck('operation')->all());
    }

    private function connect(User $user): void
    {
        Passport::actingAs($user, Scopes::mcp());
        $this->withToken('discard-header');
        $this->session = (string) $this->postJson('/api/v1/mcp', [
            'jsonrpc' => '2.0', 'id' => 0, 'method' => 'initialize', 'params' => [
                'protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'Test', 'version' => '1'],
            ],
        ])->assertOk()->headers->get('Mcp-Session-Id');
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return TestResponse<Response>
     */
    private function tool(string $name, array $arguments): TestResponse
    {
        return $this->postJson('/api/v1/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments],
        ], ['Mcp-Session-Id' => $this->session, 'Mcp-Protocol-Version' => '2025-06-18'])->assertOk();
    }
}
