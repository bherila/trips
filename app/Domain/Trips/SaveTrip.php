<?php

namespace App\Domain\Trips;

use App\Domain\Access\Sharing;
use App\Domain\Access\Viewer;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/** Input for both comes from App\Http\Requests\TripRequest. */
final class SaveTrip
{
    public function __construct(private readonly Sharing $sharing, private readonly Travelers $travelers) {}

    /**
     * Whoever makes a trip owns it, and is its first traveler unless they leave their name out.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data): Trip
    {
        return DB::transaction(function () use ($actor, $data): Trip {
            $trip = Trip::query()->create(Arr::except($data, 'traveler') + ['created_by_id' => $actor->id]);
            $owner = $this->sharing->addOwner($trip, $actor);
            if (isset($data['traveler'])) {
                $this->travelers->add($actor, $trip, ['name' => $data['traveler'], 'membership_id' => $owner->id]);
            }

            return $trip;
        });
    }

    /**
     * An editor changes the trip; only its owner decides what viewers may see.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, Trip $trip, array $data): void
    {
        $viewer = Viewer::of($actor, $trip)->mustEdit();
        $trip->update(Arr::except($data, $viewer->isOwner() ? ['traveler'] : ['traveler', 'show_confirmations', 'show_prices']));
    }
}
