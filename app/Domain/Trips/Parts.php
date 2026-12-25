<?php

namespace App\Domain\Trips;

use App\Domain\Access\Viewer;
use App\Models\Traveler;
use App\Models\Trip;
use App\Models\TripPart;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The parts of a trip, such as a city or a drive (docs/ITINERARY.md). They say who is there when, and
 * the browser puts the plans in them. A trip needs none.
 *
 * @phpstan-type PartArray array{id: string, name: string, starts_on: string|null, ends_on: string|null, travelers: list<string>}
 */
final class Parts
{
    /** Most parts of one trip. */
    public const MAX = 20;

    /** @param array<string, mixed> $data name, starts_on, ends_on and travelers, validated by PartRequest */
    public function add(User $actor, Trip $trip, array $data): TripPart
    {
        Viewer::of($actor, $trip)->mustEdit();

        return DB::transaction(function () use ($trip, $data): TripPart {
            Trip::query()->whereKey($trip->id)->lockForUpdate()->first();
            if ($trip->parts()->count() >= self::MAX) {
                throw ValidationException::withMessages(['name' => 'A trip can have '.self::MAX.' parts.']);
            }

            return self::save($trip->parts()->make(), $data);
        });
    }

    /** @param array<string, mixed> $data the whole part, as for add() */
    public function update(User $actor, TripPart $part, array $data): TripPart
    {
        Viewer::of($actor, $part->trip)->mustEdit();

        return DB::transaction(function () use ($part, $data): TripPart {
            Trip::query()->whereKey($part->trip_id)->lockForUpdate()->first();

            return self::save($part, $data);
        });
    }

    /** Its plans stay on the trip. */
    public function remove(User $actor, TripPart $part): void
    {
        Viewer::of($actor, $part->trip)->mustEdit();
        DB::transaction(function () use ($part): void {
            Trip::query()->whereKey($part->trip_id)->lockForUpdate()->first();
            self::drop($part);
        });
    }

    /** What is not decided stays open for the part's people, not for everyone. The caller holds the trip's lock. */
    public static function drop(TripPart $part): void
    {
        $people = $part->travelers()->pluck('travelers.id')->all();
        foreach ($part->trip->openItems()->where('part_id', $part->id)->whereDoesntHave('travelers')->get() as $item) {
            $item->travelers()->sync($people);
        }
        $part->delete();
    }

    /** @return PartArray */
    public static function present(TripPart $part): array
    {
        return [
            'id' => $part->id,
            'name' => $part->name,
            'starts_on' => $part->starts_on?->format('Y-m-d'),
            'ends_on' => $part->ends_on?->format('Y-m-d'),
            'travelers' => array_values($part->travelers->map(fn (Traveler $t): string => $t->id)->all()),
        ];
    }

    /**
     * In the order they start, and those without dates last.
     *
     * @return list<PartArray>
     */
    public static function of(Trip $trip): array
    {
        return array_map(self::present(...), array_values($trip->parts->loadMissing('travelers')->sortBy(fn (TripPart $p): string => ($p->starts_on?->format('Y-m-d') ?? '9999').$p->id)->all()));
    }

    /** @param array<string, mixed> $data */
    private static function save(TripPart $part, array $data): TripPart
    {
        $wanted = array_values(array_unique(array_filter($data['travelers'] ?? [], is_string(...))));
        if (Traveler::query()->where('trip_id', $part->trip_id)->whereKey($wanted)->count() !== count($wanted)) {
            throw ValidationException::withMessages(['travelers' => 'Choose travelers from this trip.']);
        }
        $part->fill(['name' => $data['name'], 'starts_on' => $data['starts_on'] ?? null, 'ends_on' => $data['ends_on'] ?? null])->save();
        $part->travelers()->sync($wanted);

        return $part->load('travelers');
    }
}
