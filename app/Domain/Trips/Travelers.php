<?php

namespace App\Domain\Trips;

use App\Domain\Access\Viewer;
use App\Models\Membership;
use App\Models\Traveler;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Who is going on a trip. Whether they can open it here is App\Domain\Access\Sharing's business. */
final class Travelers
{
    /** Most travelers on one trip (the grid has a column for each). */
    public const MAX = 12;

    /** @param array<string, mixed> $data name, starts_on, ends_on and membership_id, validated by TravelerRequest */
    public function add(User $actor, Trip $trip, array $data): Traveler
    {
        Viewer::of($actor, $trip)->mustEdit();

        return DB::transaction(function () use ($trip, $data): Traveler {
            Trip::query()->whereKey($trip->id)->lockForUpdate()->first();
            if ($trip->travelers()->count() >= self::MAX) {
                throw ValidationException::withMessages(['name' => 'A trip can have '.self::MAX.' travelers.']);
            }
            $membership = $data['membership_id'] ?? null;
            if ($membership !== null && (! $trip->memberships()->whereKey($membership)->exists() || $trip->travelers()->where('membership_id', $membership)->exists())) {
                throw ValidationException::withMessages(['name' => 'That person is already going, or is no longer on this trip.']);
            }

            return $trip->travelers()->create($data);
        });
    }

    /** @param array<string, mixed> $data name, starts_on and ends_on, validated by TravelerRequest */
    public function update(User $actor, Traveler $traveler, array $data): void
    {
        Viewer::of($actor, $traveler->trip)->mustEdit();
        $traveler->update(['name' => $data['name'], 'starts_on' => $data['starts_on'] ?? null, 'ends_on' => $data['ends_on'] ?? null]);
    }

    /** The person just invited is this traveler, who was only a name until now. */
    public function link(User $actor, Membership $membership, string $travelerId): void
    {
        Viewer::of($actor, $membership->trip)->mustEdit();
        $linked = Traveler::query()->where('trip_id', $membership->trip_id)->whereNull('membership_id')->whereKey($travelerId)->update(['membership_id' => $membership->id]);
        if ($linked === 0) {
            throw ValidationException::withMessages(['email' => 'That traveler has already joined, or is no longer on this trip.']);
        }
    }

    public function remove(User $actor, Traveler $traveler): void
    {
        Viewer::of($actor, $traveler->trip)->mustEdit();
        RideNews::watch($actor, $traveler->trip, fn () => self::forget($traveler));
    }

    /** @return array{id: string, name: string, starts_on: string|null, ends_on: string|null} */
    public static function present(Traveler $traveler): array
    {
        return [
            'id' => $traveler->id,
            'name' => $traveler->name,
            'starts_on' => $traveler->starts_on?->format('Y-m-d'),
            'ends_on' => $traveler->ends_on?->format('Y-m-d'),
        ];
    }

    /** Someone who loses access is not going either. */
    public static function forgetMember(Membership $membership): void
    {
        $traveler = Traveler::query()->where('membership_id', $membership->id)->first();
        if ($traveler !== null) {
            self::forget($traveler);
        }
    }

    /** No travelers on a plan, a part or something undecided means everyone, so one only for this person goes with them. */
    private static function forget(Traveler $traveler): void
    {
        Trip::query()->whereKey($traveler->trip_id)->lockForUpdate()->first();
        $only = fn (Builder $one): Builder => $one->whereHas('travelers', fn (Builder $t) => $t->whereKey($traveler->id))
            ->whereDoesntHave('travelers', fn (Builder $t) => $t->whereKeyNot($traveler->id));
        $traveler->trip->plans()->where($only)->delete();
        // Before the open items: one that names nobody is for the people of its part.
        $traveler->trip->parts()->where($only)->with('trip')->get()->each(Parts::drop(...));
        $traveler->trip->openItems()->where($only)->delete();
        $traveler->delete();
    }
}
