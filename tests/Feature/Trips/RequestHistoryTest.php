<?php

namespace Tests\Feature\Trips;

use App\Domain\Mail\EmailStatus;
use App\Domain\Mail\ReplyAddress;
use App\Domain\Mail\TripAddress;
use App\Models\ForwardedEmail;
use App\Models\RequestHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class RequestHistoryTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['trip_mail.domain' => 'trips.example.test', 'trip_mail.brevo.token' => 'test-inbound']);
        Queue::fake();
    }

    /** @param array<string,mixed> $item */
    private function deliver(array $item, int $filed = 1): void
    {
        $this->postJson('/api/inbound-mail/brevo', ['items' => [$item]], ['Authorization' => 'Bearer test-inbound'])
            ->assertOk()->assertJsonPath('filed', $filed);
    }

    public function test_the_copy_outlives_the_inbox_without_reopening_it_or_archiving_credentials(): void
    {
        $user = $this->person('Morgan');
        $trip = $this->trip($user);
        $item = ['Recipients' => [TripAddress::of($trip)], 'From' => 'agent@example.test', 'Subject' => 'New booking',
            'RawTextBody' => 'Flight to the coast', 'Headers' => ['Authorization' => 'private-header'],
            'Attachments' => [['Name' => 'ticket.pdf', 'DownloadToken' => 'private-download']]];
        $this->deliver($item);
        $email = ForwardedEmail::query()->sole();
        $email->finish(EmailStatus::Nothing, 'No bookings were found in it.');
        self::assertNull($email->refresh()->content);
        self::assertSame([], ForwardedEmail::waitingOn($trip));
        $this->deliver($item, 0);
        $this->travel(31)->days();
        self::assertSame(0, Artisan::call('model:prune', ['--model' => [ForwardedEmail::class]]));
        self::assertSame(0, ForwardedEmail::query()->count());
        $copy = RequestHistory::query()->where('operation', 'mail.forward')->whereNotNull('payload')->sole();
        self::assertSame('nothing', $copy->outcome);
        self::assertSame('Flight to the coast', $copy->payload['text']);
        self::assertSame(['ticket.pdf'], $copy->payload['attachments']);
        self::assertStringNotContainsString('Flight to the coast', (string) $copy->getRawOriginal('payload'));
        self::assertArrayNotHasKey('payload', $copy->toArray());
        foreach (['private-download', 'private-header', 'test-inbound', (string) $trip->mail_token] as $secret) {
            self::assertStringNotContainsString($secret, json_encode($copy->payload, JSON_THROW_ON_ERROR));
        }
        self::assertSame(1, RequestHistory::query()->where('outcome', 'duplicate')->count());
        $this->actingAs($user)->get('/settings')->assertOk()->assertSee('Delete my history')->assertDontSee('Flight to the coast');
    }

    public function test_clearing_is_personal_and_a_pending_import_cannot_bring_back_deleted_history(): void
    {
        $user = $this->person('Morgan');
        $trip = $this->trip($user);
        $other = $this->person('Alex');
        $member = $this->share($trip, $other);
        $this->deliver(['Recipients' => [TripAddress::of($trip)], 'From' => 'agent@example.test', 'RawTextBody' => 'Pending']);
        $this->deliver(['Recipients' => [ReplyAddress::of($member)], 'From' => $other->email, 'RawTextBody' => "Arriving soon\n> quoted"]);
        RequestHistory::record($user->id, null, 'mcp.initialize', '200');
        $this->deleteJson('/request-history')->assertUnauthorized();
        $this->actingAs($user)->deleteJson('/request-history', ['user_id' => $other->id])->assertNoContent();
        $this->get('/settings')->assertOk()->assertSee('You have no saved diagnostic history.')->assertDontSee('Delete my history');
        $email = ForwardedEmail::query()->sole();
        self::assertSame('Pending', $email->content['text']);
        $email->finish(EmailStatus::Nothing, 'No changes');
        $remaining = RequestHistory::query()->sole();
        self::assertSame($other->id, $remaining->user_id);
        self::assertSame('Arriving soon', $remaining->payload['text']);
        self::assertSame(1, $trip->comments()->count());
        $trip->delete();
        self::assertSame(0, RequestHistory::query()->count());
    }

    public function test_pre_auth_rejections_log_the_route_and_status_only(): void
    {
        $log = Log::spy();
        $this->withToken('untrusted')->postJson('/api/inbound-mail/brevo', ['items' => [['RawTextBody' => 'private']]])->assertUnauthorized();
        $this->postJson('/api/v1/mcp', [['jsonrpc' => '2.0', 'id' => 1, 'method' => 'private']])->assertUnauthorized();
        foreach (['inbound-mail' => 401, 'api.v1.mcp' => 401] as $route => $status) {
            $log->shouldHaveReceived('notice')->with('Inbound request rejected.', ['route' => $route, 'status' => $status])->once();
        }
        self::assertSame(0, RequestHistory::query()->count());
    }

    public function test_unknown_mail_is_counted_without_keeping_its_body(): void
    {
        $this->deliver(['Recipients' => ['other@example.test'], 'RawTextBody' => 'unrelated'], 0);
        self::assertNull(RequestHistory::query()->sole()->payload);
    }

    public function test_history_expires_twelve_calendar_months_after_receipt_and_cascades_with_accounts(): void
    {
        $user = $this->person('Morgan');
        $this->travelTo(now()->setDate(2026, 3, 1)->startOfDay());
        RequestHistory::record($user->id, null, 'mcp.initialize', '200');
        $this->travel(1)->day();
        RequestHistory::record($user->id, null, 'mcp.initialize', '400');
        $this->travelTo(now()->setDate(2027, 3, 1));
        self::assertSame(0, Artisan::call('model:prune', ['--model' => [RequestHistory::class]]));
        self::assertSame('400', RequestHistory::query()->sole()->outcome);
        $user->delete();
        self::assertSame(0, DB::table('request_histories')->count());
    }
}
