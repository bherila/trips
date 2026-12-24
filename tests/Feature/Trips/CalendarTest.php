<?php

namespace Tests\Feature\Trips;

use App\Domain\Access\Role;
use App\Domain\Access\Sharing;
use App\Domain\Plans\PlanKind;
use App\Models\Membership;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The address a calendar app reads someone's plans from. */
final class CalendarTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    private function link(User $user, Trip $trip): string
    {
        return (string) $this->actingAs($user)->postJson("/trips/{$trip->id}/calendar")->assertOk()->json('url');
    }

    /** @return string as a calendar app reads it, with long lines put together again */
    private function feed(string $url): string
    {
        $this->app->make('auth')->forgetGuards();
        $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=utf-8')->assertHeader('X-Robots-Tag', 'noindex')->assertCookieMissing((string) config('session.cookie'));
        $text = (string) $response->getContent();
        self::assertStringEndsWith("END:VCALENDAR\r\n", $text);
        self::assertSame(0, preg_match('/(?<!\r)\n/', $text));
        self::assertLessThanOrEqual(75, max(array_map(strlen(...), explode("\r\n", $text))));

        return str_replace("\r\n ", '', $text);
    }

    /** @return list<string> */
    private static function titles(string $feed): array
    {
        preg_match_all('/^SUMMARY:(.*)\r$/m', $feed, $found);

        return $found[1];
    }

    public function test_someone_gets_their_own_plans_and_those_for_everyone(): void
    {
        $c = $this->christmas();
        $c['flight']->update(['notes' => 'Door code 4711']);
        $feed = $this->feed($this->link($c['benjamin'], $c['trip']));
        self::assertSame(['United 1234\, SFO to EWR', 'Christmas Eve dinner', 'Christmas Day lunch', 'Broadway show', 'United 1235\, EWR to SFO'], self::titles($feed));
        self::assertStringContainsString("DTSTART:20261223T160000Z\r\nDTEND:20261223T212500Z\r\n", $feed);
        self::assertStringContainsString('X-WR-CALNAME:Benjamin\'s Christmas', $feed);
        // The owner sees these on the page, but this address needs no sign-in.
        foreach (['BEN123', 'SHOW1', '412', '4711'] as $private) {
            self::assertStringNotContainsString($private, $feed);
        }
        self::assertSame(['United 567\, DEN to EWR', 'Mary picks up Katherine', 'Christmas Eve dinner', 'Christmas Day lunch', 'Broadway show'], self::titles($this->feed($this->link($c['katherine'], $c['trip']))));

        $grandma = $this->person('Grandma');
        $this->share($c['trip'], $grandma);
        self::assertCount(7, self::titles($this->feed($this->link($grandma, $c['trip']))), 'Someone who is not going sees every plan.');
    }

    public function test_days_without_times_and_long_stays(): void
    {
        $owner = $this->person('Mary');
        $trip = $this->trip($owner);
        $this->plan($trip, PlanKind::Event, 'Tree', '2026-12-24');
        $this->plan($trip, PlanKind::Lodging, 'Inn', '2026-12-20 15:00', '2026-12-28');
        $this->plan($trip, PlanKind::Lodging, 'Hotel', '2026-12-20 15:00', '2026-12-28 11:00');
        $this->plan($trip, PlanKind::Event, "Lunch; soup, bread \\ tea\r\nEND:VEVENT\u{2028}".str_repeat('é', 60), '2026-12-25 13:00');
        $feed = $this->feed($this->link($owner, $trip));

        self::assertStringContainsString("DTSTART;VALUE=DATE:20261224\r\nDTEND;VALUE=DATE:20261225\r\nSUMMARY:Tree\r\n", $feed);
        self::assertStringContainsString("DTSTART;VALUE=DATE:20261220\r\nDTEND;VALUE=DATE:20261229\r\nSUMMARY:Inn\r\n", $feed);
        self::assertStringContainsString("DTSTART:20261220T200000Z\r\nDTEND:20261228T160000Z\r\nSUMMARY:Hotel\r\n", $feed);
        self::assertSame(2, substr_count($feed, 'TRANSP:TRANSPARENT'));
        self::assertStringContainsString("DTSTART:20261225T180000Z\r\nSUMMARY:Lunch\\; soup\\, bread \\\\ tea\\nEND:VEVENT\\n".str_repeat('é', 60)."\r\n", $feed);
        self::assertSame(4, substr_count($feed, "\r\nEND:VEVENT\r\n"));
    }

    public function test_the_address_is_private_and_ends(): void
    {
        $c = $this->christmas();
        $path = "/trips/{$c['trip']->id}/calendar";
        $this->actingAs($c['mary'])->getJson($path)->assertOk()->assertExactJson(['url' => null]);
        $old = $this->link($c['mary'], $c['trip']);
        $this->getJson($path)->assertExactJson(['url' => $old]);
        $this->actingAs($c['katherine'])->getJson($path)->assertExactJson(['url' => null]);
        $this->actingAs($this->person('Stranger'))->getJson($path)->assertNotFound();
        $this->postJson($path)->assertNotFound();
        $this->deleteJson($path)->assertNotFound();
        $token = basename($old, '.ics');
        self::assertStringNotContainsString($token, (string) json_encode([DB::table('memberships')->get(), Membership::query()->get()]));

        $new = $this->link($c['mary'], $c['trip']);
        $this->get($old)->assertNotFound();
        $this->feed($new);
        $this->get('/api/calendars/'.str_repeat('a', 32).'.ics')->assertNotFound();
        $this->get('/api/calendars/x.ics')->assertNotFound();

        $c['mary']->forceFill(['disabled_at' => now()])->save();
        $this->get($new)->assertNotFound();
        $c['mary']->forceFill(['disabled_at' => null])->save();
        $this->feed($new);
        $this->actingAs($c['mary'])->deleteJson($path)->assertExactJson(['url' => null]);
        $this->get($new)->assertNotFound();

        $last = $this->link($c['mary'], $c['trip']);
        app(Sharing::class)->remove($c['benjamin'], $c['trip']->memberships()->where('user_id', $c['mary']->id)->where('role', Role::Editor)->sole());
        $this->get($last)->assertNotFound();
    }
}
