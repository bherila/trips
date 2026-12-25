<?php

namespace App\Domain\Trips;

use App\Domain\Access\Viewer;
use App\Models\OpenItem;
use App\Models\Plan;
use App\Models\Traveler;
use App\Models\Trip;
use App\Models\TripPart;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What nobody has decided yet (docs/ITINERARY.md). It has no dates and changes nothing about who is there
 * when. A plan that settles it takes its place.
 *
 * @phpstan-type OpenItemArray array{id: string, title: string, kind: string|null, notes: string|null, part_id: string|null, travelers: list<string>}
 */
final class OpenItems
{
    /** Most of them on one trip. */
    public const MAX = 50;

    /** @param array<string, mixed> $data title, kind, notes, part_id and travelers, validated by OpenItemRequest */
    public function add(User $actor, Trip $trip, array $data): OpenItem
    {
        Viewer::of($actor, $trip)->mustEdit();

        return DB::transaction(function () use ($trip, $data): OpenItem {
            Trip::query()->whereKey($trip->id)->lockForUpdate()->first();
            if ($trip->openItems()->count() >= self::MAX) {
                throw ValidationException::withMessages(['title' => 'A trip can have '.self::MAX.' things that are not decided.']);
            }

            return self::save($trip->openItems()->make(), $data);
        });
    }

    /** @param array<string, mixed> $data the whole item, as for add() */
    public function update(User $actor, OpenItem $item, array $data): OpenItem
    {
        Viewer::of($actor, $item->trip)->mustEdit();

        return DB::transaction(function () use ($item, $data): OpenItem {
            Trip::query()->whereKey($item->trip_id)->lockForUpdate()->first();

            return self::save($item, $data);
        });
    }

    public function remove(User $actor, OpenItem $item): void
    {
        Viewer::of($actor, $item->trip)->mustEdit();
        $item->delete();
    }

    /**
     * This plan decides it for the people the plan is for. For anyone else it stays open. One that is gone was
     * decided or removed meanwhile, which is no reason to refuse the plan. As stillOpen() in open.ts.
     */
    public static function settle(Plan $plan, string $id): void
    {
        $item = OpenItem::query()->with(['travelers', 'trip.travelers'])->where('trip_id', $plan->trip_id)->lockForUpdate()->find($id);
        if ($item === null) {
            return;
        }
        $on = $plan->travelers()->pluck('travelers.id')->all();
        $left = $on === [] ? [] : array_diff(self::whose($item), $on);
        $left === [] ? $item->delete() : $item->travelers()->sync($left);
    }

    /** @return OpenItemArray */
    public static function present(OpenItem $item): array
    {
        return [
            'id' => $item->id,
            'title' => $item->title,
            'kind' => $item->kind?->value,
            'notes' => $item->notes,
            'part_id' => $item->part_id,
            'travelers' => array_values($item->travelers->map(fn (Traveler $t): string => $t->id)->all()),
        ];
    }

    /** @return list<OpenItemArray> in the order they were added, and without notes for whoever has only the trip's link */
    public static function of(Viewer $viewer): array
    {
        return array_map(
            fn (OpenItem $item): array => ($viewer->isByLink() ? ['notes' => null] : []) + self::present($item),
            array_values($viewer->trip->openItems->loadMissing('travelers')->sortBy('id')->all()),
        );
    }

    /** @return list<string> ids: those named, or else the people of its part, or else everyone */
    private static function whose(OpenItem $item): array
    {
        $part = $item->part_id === null ? null : TripPart::query()->with('travelers')->find($item->part_id);
        foreach ([$item->travelers, $part?->travelers] as $named) {
            if ($named !== null && $named->isNotEmpty()) {
                return array_values($named->map(fn (Traveler $t): string => $t->id)->all());
            }
        }

        return array_values($item->trip->travelers->map(fn (Traveler $t): string => $t->id)->all());
    }

    /** @param array<string, mixed> $data */
    private static function save(OpenItem $item, array $data): OpenItem
    {
        $wanted = array_values(array_unique(array_filter($data['travelers'] ?? [], is_string(...))));
        if (Traveler::query()->where('trip_id', $item->trip_id)->whereKey($wanted)->count() !== count($wanted)) {
            throw ValidationException::withMessages(['travelers' => 'Choose travelers from this trip.']);
        }
        $part = $data['part_id'] ?? null;
        if ($part !== null && ! TripPart::query()->where('trip_id', $item->trip_id)->whereKey($part)->exists()) {
            throw ValidationException::withMessages(['part_id' => 'That part is not on this trip. Choose another.']);
        }
        $item->fill(['title' => $data['title'], 'kind' => $data['kind'] ?? null, 'notes' => $data['notes'] ?? null, 'part_id' => $part])->save();
        $item->travelers()->sync($wanted);

        return $item->load('travelers');
    }
}
