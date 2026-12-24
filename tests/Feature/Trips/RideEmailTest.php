<?php

namespace Tests\Feature\Trips;

use App\Domain\Access\Role;
use App\Domain\Access\Sharing;
use App\Jobs\EmailAboutRides;
use App\Mail\RidesMail;
use App\Models\Membership;
use App\Models\Plan;
use App\Models\Traveler;
use App\Models\Trip;
use App\Models\User;
use App\Support\RateLimits;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\PendingMail;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Emails to the driver and the passengers of a ride that changed. As in production, a worker sends
 * them later. In the family Christmas Mary drives, and Benjamin lands at EWR on the 23rd at 4:25 PM.
 */
final class RideEmailTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    /** @var array{benjamin: User, katherine: User, mary: User, trip: Trip, travelers: array{benjamin: Traveler, katherine: Traveler, mary: Traveler}, flight: Plan} */
    private array $c;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'database']);
        $this->travelTo('2026-12-01 12:00');
        $this->c = $this->christmas();
        Mail::fake();
    }

    /** @return array<string, string> what each person was sent once the wait is over, by address */
    private function sent(): array
    {
        $this->travel(EmailAboutRides::WAIT_MINUTES)->minutes();
        self::assertSame(0, Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]));
        self::assertSame(0, DB::table('jobs')->count() + DB::table('failed_jobs')->count());
        $sent = [];
        foreach (Mail::sent(RidesMail::class) as $mail) {
            self::assertArrayNotHasKey($mail->to[0]['address'], $sent, 'One email each.');
            $sent[$mail->to[0]['address']] = (string) $mail->render();
        }
        Mail::fake();
        ksort($sent);

        return $sent;
    }

    /** @param array<string, mixed> $more */
    private function choose(User $as, string $choice, array $more = []): void
    {
        $ride = Plan::query()->where('follows_plan_id', $this->c['flight']->id)->first();
        $this->actingAs($as)->putJson("/trips/{$this->c['trip']->id}/rides", $more + ['plan_id' => $this->c['flight']->id, 'edge' => 'end', 'ride_id' => $ride?->id, 'choice' => $choice])->assertOk();
    }

    private function maryDrives(User $as): Plan
    {
        $this->choose($as, 'driver', ['driver_id' => $this->c['travelers']['mary']->id]);

        return Plan::query()->where('follows_plan_id', $this->c['flight']->id)->sole();
    }

    private function land(string $time, string $day = '2026-12-23'): void
    {
        $this->actingAs($this->c['benjamin'])->putJson("/plans/{$this->c['flight']->id}", $this->planInput([
            'kind' => 'flight', 'title' => 'United 1234', 'start_date' => $day, 'start_time' => '08:00', 'start_zone' => 'America/Los_Angeles',
            'end_date' => $day, 'end_time' => $time, 'end_zone' => 'America/New_York', 'start_place' => 'SFO', 'end_place' => 'EWR',
            'confirmation' => 'BEN123', 'travelers' => [$this->c['travelers']['benjamin']->id],
        ]))->assertOk();
    }

    public function test_the_driver_hears_of_a_new_ride_and_of_a_flight_that_moves_it(): void
    {
        $this->maryDrives($this->c['benjamin']);
        $sent = $this->sent();
        self::assertSame(['mary@example.test'], array_keys($sent), 'Not the one who chose, nor anyone else.');
        self::assertStringContainsString("New: Mary picks up Benjamin\nNow: Wednesday, Dec 23 at 4:50 PM EST, from EWR. On it: Benjamin and Mary.", $sent['mary@example.test']);

        $this->land('18:25');
        $sent = $this->sent();
        self::assertSame(['mary@example.test'], array_keys($sent));
        self::assertStringContainsString("Changed: Mary picks up Benjamin\nNow: Wednesday, Dec 23 at 6:50 PM EST, from EWR. On it: Benjamin and Mary.\nBefore: Wednesday, Dec 23 at 4:50 PM EST, from EWR.", $sent['mary@example.test']);
        self::assertStringNotContainsString('BEN123', $sent['mary@example.test']);
    }

    public function test_several_changes_are_one_email_and_one_that_was_undone_is_none(): void
    {
        $this->maryDrives($this->c['mary']);
        self::assertStringContainsString('New: Mary picks up Benjamin', $this->sent()['benjamin@example.test']);

        $this->land('18:25');
        $this->land('19:25');
        self::assertSame(1, DB::table('jobs')->count());
        $sent = $this->sent()['mary@example.test'];
        self::assertStringContainsString('Now: Wednesday, Dec 23 at 7:50 PM EST', $sent);
        self::assertStringContainsString('Before: Wednesday, Dec 23 at 4:50 PM EST', $sent);

        $this->land('20:25');
        $this->land('19:25');
        self::assertSame([], $this->sent());
    }

    public function test_what_someone_changes_themselves_is_left_out_of_an_email_that_waits(): void
    {
        $ride = $this->maryDrives($this->c['mary']);
        $this->sent();
        $input = $this->planInput(['kind' => 'ride', 'title' => 'Mary picks up Benjamin', 'start_date' => '2026-12-23', 'start_time' => '16:50', 'start_place' => 'EWR', 'travelers' => [$this->c['travelers']['benjamin']->id, $this->c['travelers']['mary']->id]]);
        $save = fn (User $as, array $change) => $this->actingAs($as)->putJson("/plans/{$ride->id}", $change + $input)->assertOk();

        // Benjamin changes the place, then Mary the time: only the place is news to Mary, and only the time to Benjamin.
        $save($this->c['benjamin'], ['start_place' => 'JFK']);
        $save($this->c['mary'], ['start_place' => 'JFK', 'start_time' => '18:00']);
        $sent = $this->sent();
        self::assertStringContainsString("Now: Wednesday, Dec 23 at 6:00 PM EST, from JFK. On it: Benjamin and Mary.\nBefore: Wednesday, Dec 23 at 6:00 PM EST, from EWR.", $sent['mary@example.test']);
        self::assertStringContainsString("Now: Wednesday, Dec 23 at 6:00 PM EST, from JFK. On it: Benjamin and Mary.\nBefore: Wednesday, Dec 23 at 4:50 PM EST, from JFK.", $sent['benjamin@example.test']);

        // Benjamin takes theirs back, so nothing is left but what Mary did.
        $save($this->c['benjamin'], ['start_place' => 'EWR', 'start_time' => '18:00']);
        $this->actingAs($this->c['mary'])->postJson("/trips/{$this->c['trip']->id}/plans", ['title' => 'Groceries', 'start_time' => '10:00', 'travelers' => [$this->c['travelers']['mary']->id]] + $input)->assertCreated();
        $save($this->c['benjamin'], ['start_place' => 'JFK', 'start_time' => '18:00']);
        self::assertSame([], $this->sent());

        // Mary deletes a ride that Benjamin had changed.
        $save($this->c['benjamin'], ['start_time' => '19:00']);
        $this->actingAs($this->c['mary'])->deleteJson("/plans/{$ride->id}")->assertNoContent();
        self::assertSame(['benjamin@example.test'], array_keys($this->sent()));
        self::assertSame(0, Membership::query()->whereNotNull('ride_news')->count());
    }

    public function test_an_email_that_failed_is_sent_whole_the_next_time(): void
    {
        $this->maryDrives($this->c['benjamin']);
        $marys = Membership::query()->where('user_id', $this->c['mary']->id)->sole();
        $works = Mail::getFacadeRoot();
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('The mail provider is down.'));
        try {
            (new EmailAboutRides($marys->id))->handle();
            self::fail('The queue has to know, to try again.');
        } catch (RuntimeException) {
        }
        Mail::swap($works);
        self::assertStringContainsString('New: Mary picks up Benjamin', $this->sent()['mary@example.test']);
    }

    public function test_changes_while_an_email_is_being_sent_are_kept_apart(): void
    {
        $ride = $this->maryDrives($this->c['mary']);
        $this->sent();
        $marys = Membership::query()->where('user_id', $this->c['mary']->id)->sole();
        $input = $this->planInput(['kind' => 'ride', 'title' => 'Mary picks up Benjamin', 'start_date' => '2026-12-23', 'start_time' => '16:50', 'start_place' => 'EWR', 'travelers' => [$this->c['travelers']['benjamin']->id, $this->c['travelers']['mary']->id]]);
        $save = fn (User $as, array $change) => $this->actingAs($as)->putJson("/plans/{$ride->id}", $change + $input)->assertOk();
        $sendWhile = function (Closure $meanwhile, bool $fails) use ($marys): void {
            $works = Mail::getFacadeRoot();
            Mail::shouldReceive('to')->once()->andReturnUsing(function (string $to) use ($meanwhile, $fails, $works): PendingMail {
                $meanwhile();

                return $fails ? throw new RuntimeException('The mail provider is down.') : $works->to($to);
            });
            try {
                (new EmailAboutRides($marys->id))->handle();
                self::assertFalse($fails);
            } catch (RuntimeException) {
                self::assertTrue($fails);
            }
            Mail::swap($works);
        };

        // Mary moves the ride while the email about its place fails: the next one is only about the place.
        $save($this->c['benjamin'], ['start_place' => 'JFK']);
        $sendWhile(fn () => $save($this->c['mary'], ['start_place' => 'JFK', 'start_time' => '18:00']), true);
        $sent = $this->sent()['mary@example.test'];
        self::assertStringContainsString("Now: Wednesday, Dec 23 at 6:00 PM EST, from JFK. On it: Benjamin and Mary.\nBefore: Wednesday, Dec 23 at 6:00 PM EST, from EWR.", $sent);
        self::assertNull($marys->refresh()->ride_news);

        // Both change it while one is sent: the next one is only about what Benjamin did since.
        $save($this->c['benjamin'], ['start_place' => 'LGA', 'start_time' => '18:00']);
        $sendWhile(function () use ($save): void {
            $save($this->c['mary'], ['start_place' => 'LGA', 'start_time' => '19:00']);
            $save($this->c['benjamin'], ['start_place' => 'HPN', 'start_time' => '19:00']);
        }, false);
        self::assertCount(1, Mail::sent(RidesMail::class));
        Mail::fake();
        self::assertStringContainsString("Now: Wednesday, Dec 23 at 7:00 PM EST, from HPN. On it: Benjamin and Mary.\nBefore: Wednesday, Dec 23 at 7:00 PM EST, from LGA.", $this->sent()['mary@example.test']);

        // Only Mary changes it while one is sent: nothing is left to tell.
        $save($this->c['benjamin'], ['start_place' => 'EWR', 'start_time' => '19:00']);
        $sendWhile(fn () => $save($this->c['mary'], ['start_time' => '20:00']), false);
        self::assertNull($marys->refresh()->ride_news);
    }

    public function test_changes_that_may_send_email_have_one_limit_on_the_site(): void
    {
        $this->maryDrives($this->c['benjamin']);
        foreach (range(2, RateLimits::RIDE_NEWS_PER_MINUTE) as $ignored) {
            RateLimiter::hit(md5('ride-news'.'minute:user:'.$this->c['benjamin']->id), 60);
        }
        $this->actingAs($this->c['benjamin'])->deleteJson("/plans/{$this->c['flight']->id}")->assertStatus(429);
        $this->actingAs($this->c['mary'])->deleteJson("/plans/{$this->c['flight']->id}")->assertNoContent();
    }

    public function test_a_ride_with_someone_else_or_without_them_is_news_to_both(): void
    {
        $ride = $this->maryDrives($this->c['mary']);
        $this->sent();
        $this->choose($this->c['benjamin'], 'driver', ['driver_id' => $this->c['travelers']['katherine']->id]);
        $sent = $this->sent();
        self::assertSame(['katherine@example.test', 'mary@example.test'], array_keys($sent));
        self::assertStringContainsString('New: Katherine picks up Benjamin', $sent['katherine@example.test']);
        self::assertStringContainsString("Cancelled, or without you: Mary picks up Benjamin\nIt was: Wednesday, Dec 23 at 4:50 PM EST", $sent['mary@example.test']);

        $this->actingAs($this->c['katherine'])->deleteJson("/plans/{$ride->id}")->assertNoContent();
        self::assertStringContainsString('Cancelled, or without you: Katherine picks up Benjamin', $this->sent()['benjamin@example.test']);

        // The driver leaves the trip, and the passenger is left with a ride nobody drives.
        $this->maryDrives($this->c['benjamin']);
        $this->sent();
        app(Sharing::class)->remove($this->c['mary'], Membership::query()->where('user_id', $this->c['mary']->id)->sole());
        $sent = $this->sent();
        self::assertSame(['benjamin@example.test', 'katherine@example.test'], array_keys($sent), 'Mary was also picking Katherine up.');
        self::assertStringContainsString('On it: Benjamin.', $sent['benjamin@example.test']);
    }

    public function test_only_what_matters_for_a_ride_to_come_is_news(): void
    {
        $ride = $this->maryDrives($this->c['mary']);
        $this->sent();
        $input = $this->planInput(['kind' => 'ride', 'title' => 'Airport run', 'start_date' => '2026-12-23', 'start_time' => '16:50', 'start_place' => 'EWR', 'notes' => 'Bring the big car']);
        $this->actingAs($this->c['mary'])->putJson("/plans/{$ride->id}", $input)->assertOk();
        self::assertSame([], $this->sent());

        $this->travelTo('2026-12-24 12:00');
        $this->putJson("/plans/{$ride->id}", ['start_time' => '17:30'] + $input)->assertOk();
        self::assertSame([], $this->sent(), 'It is over.');
    }

    public function test_the_same_time_in_another_zone_is_news_that_says_so(): void
    {
        $ride = $this->maryDrives($this->c['mary']);
        $this->sent();
        $save = fn (string $zone) => $this->actingAs($this->c['mary'])->putJson("/plans/{$ride->id}", $this->planInput([
            'kind' => 'ride', 'title' => 'Mary picks up Benjamin', 'start_date' => '2026-12-23', 'start_time' => '16:50', 'start_zone' => $zone, 'start_place' => 'EWR',
            'travelers' => [$this->c['travelers']['benjamin']->id, $this->c['travelers']['mary']->id],
        ]))->assertOk();
        $save('America/Chicago');
        self::assertStringContainsString("Now: Wednesday, Dec 23 at 4:50 PM CST, from EWR. On it: Benjamin and Mary.\nBefore: Wednesday, Dec 23 at 4:50 PM EST, from EWR.", $this->sent()['benjamin@example.test']);
        $save('Asia/Shanghai');
        self::assertStringContainsString("Now: Wednesday, Dec 23 at 4:50 PM CST (UTC+08:00), from EWR. On it: Benjamin and Mary.\nBefore: Wednesday, Dec 23 at 4:50 PM CST (UTC-06:00), from EWR.", $this->sent()['benjamin@example.test']);
        $save('America/New_York');
        self::assertCount(1, $this->sent());
        $save('America/Toronto');
        self::assertSame([], $this->sent(), 'The same moment under another name.');
    }

    public function test_what_changed_before_it_was_sent_counts_and_a_day_has_a_limit(): void
    {
        $marys = Membership::query()->where('user_id', $this->c['mary']->id)->sole();
        $times = ['17:00', '18:00', '19:00', '20:00'];
        $this->maryDrives($this->c['benjamin']);
        $this->c['mary']->forceFill(['disabled_at' => now()])->save();
        self::assertSame([], $this->sent());
        $this->c['mary']->forceFill(['disabled_at' => null])->save();

        $this->land($times[0]);
        $marys->update(['ride_emails' => false]);
        self::assertSame([], $this->sent());
        $this->land($times[1]);
        self::assertSame(0, DB::table('jobs')->count(), 'Nothing even waits for someone who does not want it.');
        $marys->update(['ride_emails' => true]);

        $this->land($times[2]);
        self::assertCount(1, $this->sent());
        RateLimiter::increment('ride-emails:'.$marys->id, 86400, EmailAboutRides::PER_DAY);
        $this->land($times[3]);
        self::assertSame([], $this->sent());
    }

    public function test_people_turn_them_off_on_the_page_or_from_the_email(): void
    {
        $url = "/trips/{$this->c['trip']->id}";
        $marys = Membership::query()->where('user_id', $this->c['mary']->id)->sole();
        $this->actingAs($this->c['mary'])->get($url)->assertSee('data-ride-emails="true"', false);
        $this->putJson("{$url}/ride-emails", ['on' => false])->assertOk();
        self::assertSame([false, true], [$marys->refresh()->ride_emails, $marys->comment_emails]);
        $this->get($url)->assertSee('data-ride-emails="false"', false);
        $this->putJson("{$url}/ride-emails", ['on' => true])->assertOk();
        $guest = $this->person('Guest');
        $this->share($this->c['trip'], $guest, Role::Viewer);
        $this->actingAs($guest)->get($url)->assertSee('data-ride-emails=""', false);

        $this->maryDrives($this->c['benjamin']);
        $stop = Str::match('#/ride-emails/\S+#', $this->sent()['mary@example.test']);
        $this->get($stop)->assertOk()->assertSee('Stop emails about your rides');
        $this->post(str_replace('ride-emails', 'comment-emails', $stop))->assertForbidden();
        self::assertTrue($marys->refresh()->ride_emails);
        $this->post($stop)->assertOk()->assertSee('Emails stopped');
        self::assertSame([false, true], [$marys->refresh()->ride_emails, $marys->comment_emails]);
    }
}
