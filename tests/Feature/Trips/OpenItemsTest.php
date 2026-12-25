<?php

namespace Tests\Feature\Trips;

use App\Domain\Access\Viewer;
use App\Domain\Trips\OpenItems;
use App\Models\OpenItem;
use App\Models\Trip;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** What nobody has decided yet, and the plan that settles it. */
final class OpenItemsTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    /** @return list<list<mixed>> title and travelers of what is still open */
    private function open(Trip $trip): array
    {
        return array_map(fn (array $item): array => [$item['title'], $item['travelers']], OpenItems::of(Viewer::byLink($trip->fresh() ?? $trip)));
    }

    public function test_something_undecided_is_on_the_page_and_changes_no_dates(): void
    {
        $c = $this->christmas();
        $before = $this->itinerary($c['mary'], $c['trip']);
        $part = $c['trip']->parts()->create(['name' => 'Boston']);
        $input = ['title' => 'Hotel in Boston', 'kind' => 'lodging', 'notes' => 'Near the station', 'part_id' => $part->id, 'travelers' => [$c['travelers']['mary']->id]];
        $id = $this->actingAs($c['mary'])->postJson("/trips/{$c['trip']->id}/open-items", $input)->assertCreated()->json('id');

        $page = $this->get("/trips/{$c['trip']->id}")->assertOk();
        self::assertEquals([['id' => $id] + $input], $page->viewData('props')['itinerary']['open_items']);
        self::assertSame($before['lanes'], $this->itinerary($c['mary'], $c['trip'])['lanes']);

        // It outlives its part.
        $this->deleteJson("/parts/{$part->id}")->assertNoContent();
        self::assertNull(OpenItem::query()->sole()->part_id);
        $this->putJson("/open-items/{$id}", ['title' => 'Hotel'])->assertOk();
        self::assertSame([['Hotel', []]], $this->open($c['trip']));
        $this->deleteJson("/open-items/{$id}")->assertNoContent();
        self::assertSame([], $this->open($c['trip']));
    }

    public function test_only_people_who_can_edit_the_trip_change_what_is_open(): void
    {
        $c = $this->christmas();
        $viewer = $this->person('Viewer');
        $this->share($c['trip'], $viewer);
        $item = $c['trip']->openItems()->create(['title' => 'Hotel']);
        foreach ([[$viewer, 403], [$this->person('Stranger'), 404]] as [$user, $status]) {
            foreach ([['POST', "/trips/{$c['trip']->id}/open-items"], ['PUT', "/open-items/{$item->id}"], ['DELETE', "/open-items/{$item->id}"]] as [$method, $path]) {
                $this->actingAs($user)->json($method, $path, ['title' => 'Mine'])->assertStatus($status);
            }
        }
        // A stranger does not learn from a message that it exists.
        $this->putJson("/open-items/{$item->id}", [])->assertNotFound();
        self::assertSame([['Hotel', []]], $this->open($c['trip']));
    }

    public function test_it_takes_only_what_is_on_the_trip(): void
    {
        $c = $this->christmas();
        $other = $this->trip($this->person('Someone'));
        $path = "/trips/{$c['trip']->id}/open-items";
        $this->actingAs($c['mary']);
        foreach ([
            'title' => ['title' => ''],
            'kind' => ['kind' => 'boat'],
            'travelers' => ['travelers' => [$other->travelers()->firstOrFail()->id]],
            'part_id' => ['part_id' => $other->parts()->create(['name' => 'Private'])->id],
        ] as $field => $input) {
            $this->postJson($path, $input + ['title' => 'Hotel'])->assertJsonValidationErrorFor($field);
        }
        foreach (range(1, OpenItems::MAX) as $i) {
            $c['trip']->openItems()->create(['title' => 'Item '.$i]);
        }
        $this->postJson($path, ['title' => 'One more'])->assertJsonValidationErrorFor('title');
    }

    public function test_a_plan_settles_it_for_the_people_it_is_for(): void
    {
        $c = $this->christmas();
        [$ben, $mary, $katherine] = [$c['travelers']['benjamin']->id, $c['travelers']['mary']->id, $c['travelers']['katherine']->id];
        $add = function (array $more) use ($c): void {
            $this->actingAs($c['mary'])->postJson("/trips/{$c['trip']->id}/plans", $this->planInput($more))->assertSuccessful();
        };
        $flights = $c['trip']->openItems()->create(['title' => 'Flights', 'kind' => 'flight']);
        $flights->travelers()->attach([$ben, $mary]);

        $add(['decides' => $flights->id, 'travelers' => [$mary]]);
        self::assertSame([['Flights', [$ben]]], $this->open($c['trip']));
        $add(['decides' => $flights->id, 'travelers' => [$ben, $katherine]]);
        self::assertSame([], $this->open($c['trip']));
        // Someone else was quicker.
        $add(['decides' => $flights->id, 'travelers' => [$ben]]);

        // For everyone on its part, until it is decided for some of them.
        $part = $c['trip']->parts()->create(['name' => 'Boston']);
        $part->travelers()->attach([$ben, $katherine]);
        $hotel = $c['trip']->openItems()->create(['title' => 'Hotel', 'part_id' => $part->id]);
        $add(['decides' => $hotel->id, 'travelers' => [$ben]]);
        self::assertSame([['Hotel', [$katherine]]], $this->open($c['trip']));
        $add(['decides' => $hotel->id, 'travelers' => []]);
        self::assertSame([], $this->open($c['trip']));
    }

    public function test_a_plan_settles_nothing_on_another_trip(): void
    {
        $c = $this->christmas();
        $other = $this->trip($this->person('Someone'));
        $item = $other->openItems()->create(['title' => 'Hotel']);
        $this->actingAs($c['mary'])->postJson("/trips/{$c['trip']->id}/plans", $this->planInput(['decides' => $item->id, 'travelers' => []]))->assertSuccessful();
        self::assertSame([['Hotel', []]], $this->open($other));
    }

    public function test_what_is_open_only_for_someone_who_leaves_goes_with_them(): void
    {
        $c = $this->christmas();
        [$ben, $mary] = [$c['travelers']['benjamin'], $c['travelers']['mary']];
        foreach (['Only Mary' => [$mary->id], 'Both' => [$ben->id, $mary->id], 'Everyone' => []] as $title => $people) {
            $c['trip']->openItems()->create(['title' => $title])->travelers()->attach($people);
        }
        // Nobody is named on these, so they are for the people of their part.
        foreach (["Mary's part" => [$mary->id], 'Both in a part' => [$ben->id, $mary->id]] as $title => $people) {
            $part = $c['trip']->parts()->create(['name' => $title]);
            $part->travelers()->attach($people);
            $c['trip']->openItems()->create(['title' => $title, 'part_id' => $part->id]);
        }
        $this->actingAs($c['benjamin'])->deleteJson("/travelers/{$mary->id}")->assertSuccessful();
        self::assertSame([['Both', [$ben->id]], ['Everyone', []], ['Both in a part', []]], $this->open($c['trip']));
    }

    public function test_what_is_open_in_a_part_that_is_removed_stays_with_its_people(): void
    {
        $c = $this->christmas();
        [$ben, $mary] = [$c['travelers']['benjamin'], $c['travelers']['mary']];
        $part = $c['trip']->parts()->create(['name' => 'Boston']);
        $part->travelers()->attach([$ben->id]);
        $c['trip']->openItems()->create(['title' => 'Hotel', 'part_id' => $part->id]);
        $c['trip']->openItems()->create(['title' => 'Train', 'part_id' => $part->id])->travelers()->attach($mary);
        $this->actingAs($c['mary'])->deleteJson("/parts/{$part->id}")->assertNoContent();
        self::assertSame([['Hotel', [$ben->id]], ['Train', [$mary->id]]], $this->open($c['trip']));
    }
}
