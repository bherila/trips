<?php

namespace Tests\Feature\Trips;

use App\Domain\Access\Role;
use App\Domain\Access\Viewer;
use App\Domain\Plans\PlanKind;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** The address that shows a trip to anyone, without signing in. */
final class ShareLinkTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    private function link(User $user, Trip $trip): string
    {
        return (string) $this->actingAs($user)->postJson("/trips/{$trip->id}/share")->assertOk()->json('url');
    }

    /** @return TestResponse<Response> as a browser that is not signed in gets it */
    private function open(string $url): TestResponse
    {
        $this->app->make('auth')->forgetGuards();
        $this->flushSession();

        return $this->get($url);
    }

    /**
     * @param  TestResponse<Response>  $page
     * @return array<string, mixed>
     */
    private static function props(TestResponse $page): array
    {
        preg_match('/id="trip-app" data-props="([^"]*)"/', (string) $page->getContent(), $found);

        return json_decode(html_entity_decode($found[1] ?? '', ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_anyone_with_the_link_sees_the_trip_without_its_private_details(): void
    {
        $c = $this->christmas();
        // Also when the owner shows these to people who can only view the trip.
        $c['trip']->update(['show_confirmations' => true, 'show_prices' => true, 'destination' => 'New Jersey']);
        $c['flight']->update(['notes' => 'Door code 4711']);
        $c['trip']->openItems()->create(['title' => 'Where to ski', 'notes' => 'Ask for the discount 8822']);
        $c['trip']->comments()->create(['author_id' => $c['mary']->id, 'body' => 'I will bring the pie']);
        $url = $this->link($c['katherine'], $c['trip']);

        $page = $this->open($url)->assertOk()->assertSee("Benjamin's Christmas")->assertSee('New Jersey')
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
        self::assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $props = self::props($page);
        self::assertTrue($props['shared']);
        self::assertSame([false, false, null, null], [$props['canEdit'], $props['isOwner'], $props['me'], $props['mail']]);
        self::assertSame(parse_url($url, PHP_URL_PATH), $props['base']);
        self::assertCount(7, $props['itinerary']['items']);
        self::assertSame(['Benjamin', 'Katherine', 'Mary'], array_column($props['itinerary']['lanes'], 'name'));
        self::assertSame(['Where to ski'], array_column($props['itinerary']['open_items'], 'title'));
        self::assertSame([false], array_unique(array_column(array_column($props['itinerary']['items'], 'plan'), 'can_edit')));
        $private = ['BEN123', 'KATH99', 'SHOW1', '412.00', '41200', '4711', '8822', 'the pie', 'example.test"', 'data-action'];
        foreach ($private as $detail) {
            $page->assertDontSee($detail, false);
        }
        $this->open($url.'?traveler='.$c['travelers']['mary']->id)->assertOk()->assertSee("Only Mary's plans.", false);

        // Signed in without being on the trip is no different.
        $this->actingAs($this->person('Stranger'))->get($url)->assertOk()->assertDontSee('BEN123');
        $this->get("/trips/{$c['trip']->id}")->assertNotFound();
        // Someone on the trip gets their own page.
        $this->actingAs($c['katherine'])->get($url.'?part=x')->assertRedirect(route('trips.show', ['trip' => $c['trip'], 'part' => 'x']));
    }

    public function test_everyone_on_the_trip_shares_one_link_and_can_turn_it_off(): void
    {
        $c = $this->christmas();
        $viewer = $this->person('Grandma');
        $this->share($c['trip'], $viewer, Role::Viewer);
        $path = "/trips/{$c['trip']->id}/share";
        $this->actingAs($viewer)->getJson($path)->assertExactJson(['url' => null]);
        $url = $this->link($viewer, $c['trip']);
        self::assertSame($url, $this->link($c['benjamin'], $c['trip']));
        $this->actingAs($c['mary'])->getJson($path)->assertExactJson(['url' => $url]);
        $this->getJson("/trips/{$c['trip']->id}/members")->assertJsonPath('shared', true);

        $this->actingAs($this->person('Stranger'))->getJson($path)->assertNotFound();
        $this->postJson($path)->assertNotFound();
        $this->deleteJson($path)->assertNotFound();
        $this->open($url)->assertOk();
        $this->postJson($path)->assertUnauthorized();

        $token = basename($url);
        self::assertStringNotContainsString($token, (string) json_encode([DB::table('trips')->get(), Trip::query()->get()]));

        $this->actingAs($viewer)->deleteJson($path)->assertExactJson(['url' => null]);
        $this->open($url)->assertNotFound()->assertSee('This link no longer works')->assertDontSee('Christmas');
        $next = $this->link($c['mary'], $c['trip']);
        self::assertNotSame($url, $next);
        $this->open($url)->assertNotFound();
        $this->open($next)->assertOk();
        $this->open('/shared/x')->assertNotFound();

        $this->actingAs($c['benjamin'])->deleteJson("/trips/{$c['trip']->id}")->assertNoContent();
        $this->open($next)->assertNotFound();
    }

    public function test_the_link_changes_nothing(): void
    {
        $owner = $this->person('Mary');
        $trip = $this->trip($owner);
        $plan = $this->plan($trip, PlanKind::Event, 'Dinner', '2026-12-24 18:00');
        $url = $this->link($owner, $trip);
        $this->open($url)->assertOk();
        foreach (['POST', 'PUT', 'DELETE'] as $method) {
            $this->json($method, $url)->assertMethodNotAllowed();
        }
        $this->deleteJson("/plans/{$plan->id}")->assertUnauthorized();
        $this->postJson("/trips/{$trip->id}/comments", ['body' => 'Hello'])->assertUnauthorized();
        $viewer = Viewer::byLink($trip);
        self::assertSame([false, false, null], [$viewer->canEdit(), $viewer->isOwner(), $viewer->traveler()]);
    }

    public function test_whoever_opened_a_link_finds_the_trip_in_their_list(): void
    {
        $c = $this->christmas();
        $url = $this->link($c['benjamin'], $c['trip']);
        $path = (string) parse_url($url, PHP_URL_PATH);
        $visitor = $this->person('Visitor');
        $list = fn (User $user): TestResponse => $this->actingAs($user)->get('/trips')->assertOk();
        $list($visitor)->assertDontSee('Shared with me');

        $this->get($url)->assertOk()->assertSee('You can find it again in');
        $this->get($url)->assertOk();
        self::assertSame(1, DB::table('shared_trips')->count());
        $list($visitor)->assertSee('Shared with me')->assertSee("Benjamin's Christmas")->assertSee($url, false)->assertSee('Remove from my list')
            ->assertDontSee("/trips/{$c['trip']->id}\"", false)->assertDontSee('BEN123');
        // It is a list and gives nothing else.
        $this->get("/trips/{$c['trip']->id}")->assertNotFound();
        $this->getJson('/offline/state')->assertJsonPath('trips', []);
        $list($this->person('Someone else'))->assertDontSee('Christmas');
        // Those on the trip have it among their own.
        $this->actingAs($c['mary'])->get($url)->assertRedirect();
        $list($c['mary'])->assertDontSee('Shared with me')->assertSee('Shared by Benjamin');

        $this->actingAs($this->person('Another'))->deleteJson("/shared-trips/{$c['trip']->id}")->assertNotFound();
        $this->actingAs($visitor)->deleteJson("/shared-trips/{$c['trip']->id}")->assertNoContent();
        $list($visitor)->assertDontSee('Christmas');
        $this->open($path)->assertOk();
    }

    public function test_the_list_ends_with_the_link_that_was_opened(): void
    {
        $c = $this->christmas();
        $visitor = $this->person('Visitor');
        $sees = fn (): bool => str_contains((string) $this->actingAs($visitor)->get('/trips')->assertOk()->getContent(), 'Shared with me');
        $first = $this->link($c['benjamin'], $c['trip']);
        $this->actingAs($visitor)->get($first)->assertOk();
        self::assertTrue($sees());

        $this->actingAs($c['benjamin'])->deleteJson("/trips/{$c['trip']->id}/share")->assertOk();
        self::assertFalse($sees());
        $next = $this->link($c['benjamin'], $c['trip']);
        self::assertFalse($sees(), 'A new link is for whoever gets it.');
        $this->actingAs($visitor)->get($next)->assertOk();
        self::assertTrue($sees());

        $this->share($c['trip'], $visitor, Role::Viewer);
        self::assertFalse($sees(), 'It is among their own trips now.');
        $this->actingAs($visitor)->get('/trips')->assertSee('Shared by Benjamin');
    }

    public function test_a_visitor_can_sign_in_to_keep_the_trip(): void
    {
        $owner = $this->person('Mary');
        $url = $this->link($owner, $this->trip($owner));
        config(['bherila-auth.oauth_client.client_id' => null]);
        $this->open($url)->assertOk()->assertDontSee('Have an account?');
        config([
            'bherila-auth.oauth_client.provider' => 'example',
            'bherila-auth.oauth_client.base_url' => 'https://id.example.test',
            'bherila-auth.oauth_client.client_id' => 'client',
            'bherila-auth.oauth_client.client_secret' => 'secret',
            'bherila-auth.oauth_client.redirect_uri' => 'http://localhost/oauth/callback',
        ]);
        $path = (string) parse_url($url, PHP_URL_PATH);
        $this->open($url)->assertOk()->assertSee('Have an account?')->assertSee(route('login', ['redirect' => $path]), false);
        $this->get(route('login', ['redirect' => $path]))->assertOk()->assertSessionHas('url.intended', $url);
        self::assertSame(0, DB::table('shared_trips')->count());
    }
}
