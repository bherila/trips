<?php

namespace Tests\Feature\Trips;

use App\Domain\Access\Viewer;
use App\Domain\Plans\FlightStatus;
use App\Domain\Plans\Leg;
use App\Domain\Plans\PlanKind;
use App\Domain\Plans\PlanPresenter;
use App\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * @phpstan-import-type PlanArray from PlanPresenter
 */
final class FlightCardTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $change
     * @return PlanArray
     */
    private function flight(array $change = []): array
    {
        $owner = $this->person('Mary'.Plan::query()->count());
        $trip = $this->trip($owner);
        $plan = $this->plan($trip, PlanKind::Flight, 'United 649', '2026-12-25 22:35', '2026-12-26 06:59', 'America/Los_Angeles', $change + ['start_place' => 'SFO', 'end_place' => 'EWR']);

        return PlanPresenter::present($plan, Viewer::of($owner, $trip));
    }

    public function test_a_flight_shows_its_two_ends_and_how_long_it_takes(): void
    {
        self::assertSame([
            'from' => ['place' => 'SFO', 'time' => '10:35 PM', 'zone' => 'PST', 'day' => null],
            'to' => ['place' => 'EWR', 'time' => '6:59 AM', 'zone' => 'EST', 'day' => 'Sat, Dec 26'],
            'duration' => '5h 24m',
        ], Leg::of($this->flight()));

        $untimed = Leg::of(['start_time' => null] + $this->flight());
        self::assertSame([null, null, null], [$untimed['from']['time'] ?? null, $untimed['to']['zone'] ?? null, $untimed['duration'] ?? null]);
        self::assertNull(Leg::of(['end_place' => null] + $this->flight()), 'Without both places it reads as before.');
        self::assertNull(Leg::of(['kind' => 'ride'] + $this->flight()));
    }

    public function test_a_flight_links_to_its_status_near_its_day(): void
    {
        $url = 'https://www.flightstats.com/v2/flight-tracker/UA/649?year=2026&month=12&date=25';
        $flight = $this->flight();
        $this->travelTo('2026-12-24 12:00');
        self::assertSame($url, FlightStatus::url($flight));
        foreach (['UA 649', 'UA649', 'United Airlines 649'] as $title) {
            self::assertSame($url, FlightStatus::url(['title' => $title] + $flight), $title);
        }
        self::assertSame($url, FlightStatus::url(['title' => 'Flight 649', 'provider' => 'United'] + $flight));
        self::assertStringContainsString('/B6/12?', (string) FlightStatus::url(['title' => 'JetBlue 12'] + $flight));
        foreach ([['title' => 'Flight home'], ['title' => 'Grandpa Air 7'], ['title' => '649'], ['kind' => 'train']] as $change) {
            self::assertNull(FlightStatus::url($change + $flight));
        }

        foreach (['2026-12-21 12:00' => false, '2026-12-22 12:00' => true, '2026-12-27 12:00' => true, '2026-12-29 12:00' => false] as $now => $shown) {
            $this->travelTo($now);
            self::assertSame($shown ? $url : null, FlightStatus::url($flight), $now);
        }
    }

    public function test_a_flight_is_known_by_its_number_however_it_is_written_and_on_any_day(): void
    {
        $this->travelTo('2026-01-01 12:00');
        $flight = $this->flight();
        foreach (['United 649', 'UA 649', 'UA0649', 'United Airlines #649'] as $title) {
            self::assertSame('UA 649', FlightStatus::flight(['title' => $title] + $flight), $title);
        }
        self::assertSame('UA 649', FlightStatus::flight(['title' => 'Flight 649', 'provider' => 'United'] + $flight));
        foreach ([['title' => 'Flight home'], ['title' => 'Grandpa Air 7'], ['kind' => 'train']] as $change) {
            self::assertNull(FlightStatus::flight($change + $flight));
        }
    }

    public function test_the_page_shows_both(): void
    {
        $this->travelTo('2026-12-22 12:00');
        $c = $this->christmas();
        $this->actingAs($c['benjamin'])->get("/trips/{$c['trip']->id}")->assertOk()
            ->assertSee('5h 25m')->assertSee('UA\/1234?year=2026&amp;month=12&amp;date=23', false);
    }
}
