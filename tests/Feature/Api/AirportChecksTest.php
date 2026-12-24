<?php

namespace Tests\Feature\Api;

use App\Api\V1\Scopes;
use App\Domain\Access\Role;
use App\Domain\Plans\PlanKind;
use App\Domain\Trips\RecentAirports;
use App\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Trips\BuildsTrips;
use Tests\TestCase;

/** A flight's airports and time zones (App\Domain\Plans\Airports), and which airports the form suggests. */
final class AirportChecksTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    private const FLIGHT = [
        'kind' => 'flight', 'title' => 'United 1', 'start_date' => '2026-12-23', 'start_time' => '08:00', 'start_zone' => 'America/Los_Angeles', 'start_place' => 'SFO',
        'end_date' => '2026-12-23', 'end_time' => '16:25', 'end_zone' => 'America/New_York', 'end_place' => 'EWR',
    ];

    /** @return array<string, array{array<string, mixed>, array<string, string>}> what is different, and what is said about which field */
    public static function mistakes(): array
    {
        return [
            'the zone of the other end' => [['start_zone' => 'America/New_York'], ['start_zone' => 'SFO is in the time zone America/Los_Angeles.']],
            'both zones' => [['start_zone' => 'UTC', 'end_zone' => 'UTC'], ['start_zone' => 'SFO is in the time zone', 'end_zone' => 'EWR is in the time zone America/New_York.']],
            'no such airport' => [['start_place' => 'QQQ'], ['start_place' => 'No airport has the code QQQ.']],
            'a city, not an airport' => [['end_place' => 'New York'], ['end_place' => 'Use the three-letter code of the airport, such as EWR.']],
            'a code for several airports' => [['end_place' => 'NYC'], ['end_place' => 'No airport has the code NYC.']],
        ];
    }

    /**
     * @param  array<string, mixed>  $wrong
     * @param  array<string, string>  $said
     */
    #[DataProvider('mistakes')]
    public function test_a_program_is_told_what_is_wrong_with_a_flight(array $wrong, array $said): void
    {
        $c = $this->christmas();
        Passport::actingAs($c['mary'], Scopes::mcp());
        $this->withToken('test');
        $url = "/api/v1/trips/{$c['trip']->id}/plans";

        $alone = $this->postJson($url, $wrong + self::FLIGHT)->assertUnprocessable();
        $together = $this->patchJson($url, ['plans' => [$this->planInput(), $wrong + self::FLIGHT]])->assertUnprocessable();
        foreach ($said as $field => $message) {
            self::assertStringContainsString($message, (string) json_encode($alone->json(), JSON_UNESCAPED_SLASHES));
            self::assertStringContainsString('Plan 2: '.$message, (string) json_encode($together->json(), JSON_UNESCAPED_SLASHES));
            self::assertStringContainsString($field, (string) $alone->getContent());
        }
        self::assertSame(7, $c['trip']->plans()->count());
    }

    public function test_a_flight_gets_its_codes_in_capitals_and_the_arrival_zone_that_was_left_out(): void
    {
        $c = $this->christmas();
        Passport::actingAs($c['mary'], Scopes::mcp());
        $this->withToken('test');
        $url = "/api/v1/trips/{$c['trip']->id}/plans";
        $flight = array_diff_key(self::FLIGHT, ['end_zone' => true]);

        $this->postJson($url, ['start_place' => 'sfo', 'end_place' => ' ewr '] + $flight)->assertCreated()
            ->assertJsonPath('data.start_place', 'SFO')->assertJsonPath('data.end_place', 'EWR')->assertJsonPath('data.end_zone', 'America/New_York');
        // Another name for the same clock will do, and so will a flight that says no airport.
        $this->postJson($url, ['end_zone' => 'America/Toronto'] + $flight)->assertCreated()->assertJsonPath('data.end_zone', 'America/Toronto');
        $this->postJson($url, ['start_place' => null, 'end_place' => null, 'start_zone' => 'UTC'] + $flight)->assertCreated();
        // Only a flight goes by airports.
        $this->postJson($url, ['kind' => 'train', 'start_place' => 'NYP', 'start_zone' => 'America/New_York', 'end_place' => 'WAS', 'end_zone' => 'America/New_York'] + $flight)->assertCreated();
    }

    public function test_an_older_flight_can_be_changed_without_putting_it_right(): void
    {
        $c = $this->christmas();
        $flight = $c['flight'];
        $flight->forceFill(['start_place' => 'San Francisco', 'end_zone' => 'America/Chicago'])->save();
        Passport::actingAs($c['mary'], Scopes::mcp());
        $this->withToken('test');

        $this->patchJson("/api/v1/plans/{$flight->id}", ['notes' => 'Seat 4A'])->assertOk();
        $this->patchJson("/api/v1/plans/{$flight->id}", ['end_place' => 'LGA'])->assertUnprocessable();
        $this->patchJson("/api/v1/plans/{$flight->id}", ['start_place' => 'LAX', 'end_zone' => 'America/New_York'])->assertOk()->assertJsonPath('data.start_place', 'LAX');
        $this->patchJson("/api/v1/plans/{$flight->id}", ['start_place' => 'DEN'])->assertUnprocessable();
        self::assertSame('LAX', $flight->refresh()->start_place);
    }

    public function test_an_older_code_in_small_letters_is_not_a_change(): void
    {
        $c = $this->christmas();
        $flight = $c['flight'];
        $flight->forceFill(['start_place' => 'sfo', 'start_zone' => 'UTC'])->save();
        Passport::actingAs($c['mary'], Scopes::mcp());
        $this->withToken('test');

        $this->patchJson("/api/v1/plans/{$flight->id}", ['notes' => 'Seat 4A'])->assertOk()->assertJsonPath('data.start_place', 'SFO');
        $flight->refresh()->forceFill(['start_place' => 'sfo'])->save();
        $this->patchJson("/api/v1/trips/{$c['trip']->id}/plans", ['plans' => [['id' => $flight->id, 'notes' => 'Seat 4B']]])->assertOk();
        $this->patchJson("/api/v1/plans/{$flight->id}", ['start_place' => 'LAX'])->assertUnprocessable();
    }

    public function test_the_website_leaves_the_choice_to_the_person(): void
    {
        $c = $this->christmas();
        $this->actingAs($c['mary'])->postJson("/trips/{$c['trip']->id}/plans", ['start_zone' => 'UTC', 'end_place' => "Bob's airstrip"] + self::FLIGHT)->assertCreated();
        self::assertSame("Bob's airstrip", Plan::query()->where('title', 'United 1')->sole()->end_place);
    }

    public function test_the_form_suggests_the_airports_of_someones_own_flights(): void
    {
        $c = $this->christmas();
        self::assertSame(['EWR', 'SFO'], RecentAirports::of($c['benjamin']));
        self::assertSame(['DEN', 'EWR'], RecentAirports::of($c['katherine']));
        self::assertSame([], RecentAirports::of($c['mary']));

        // On any trip they can open, the latest first, and only real airports.
        $other = $this->trip($c['mary']);
        $membership = $this->share($other, $c['katherine'], Role::Viewer);
        $katherine = $this->travels($other, 'Kate', $membership);
        $this->plan($other, PlanKind::Flight, 'United 9', '2026-12-21 08:00', more: ['start_place' => 'lhr', 'end_place' => 'London'], for: [$katherine]);
        $this->plan($other, PlanKind::Flight, 'Not theirs', '2026-12-21 08:00', more: ['start_place' => 'CDG', 'end_place' => 'NRT'], for: [$other->travelers()->where('name', 'Mary')->firstOrFail()]);
        self::assertSame(['LHR', 'DEN', 'EWR'], RecentAirports::of($c['katherine']));
        $this->actingAs($c['katherine'])->get("/trips/{$c['trip']->id}")->assertOk()->assertSee(e('"airports":["LHR","DEN","EWR"]'), false);
        $this->get("/trips/{$other->id}")->assertOk()->assertSee(e('"airports":[]'), false);

        // A flight for everyone is for whoever is going, not for someone who can only see the trip.
        $this->plan($other, PlanKind::Flight, 'All of us', '2026-12-22 08:00', more: ['start_place' => 'OSL', 'end_place' => 'LHR']);
        $this->share($other, $c['benjamin'], Role::Editor);
        self::assertSame(['OSL', 'LHR', 'DEN', 'EWR'], RecentAirports::of($c['katherine']));
        self::assertSame(['EWR', 'SFO'], RecentAirports::of($c['benjamin']));

        $membership->delete();
        self::assertSame(['DEN', 'EWR'], RecentAirports::of($c['katherine']), 'Not from a trip they can no longer open.');
    }
}
