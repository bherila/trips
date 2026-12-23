<?php

namespace App\Http\Controllers;

use App\Domain\Access\Sharing;
use App\Domain\Access\Viewer;
use App\Domain\Merged\MergedView;
use App\Domain\Merged\OfferRide;
use App\Models\MergedTrip;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class MergedTripController extends Controller
{
    public function store(Request $request, Sharing $sharing, #[CurrentUser] User $user): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'trips' => ['sometimes', 'array', 'max:'.MergedTrip::MAX_TRIPS],
            'trips.*' => ['string', 'ulid', 'distinct'],
        ]);
        $merged = DB::transaction(function () use ($data, $sharing, $user): MergedTrip {
            $merged = MergedTrip::query()->create(['title' => $data['title'], 'created_by_id' => $user->id]);
            $sharing->addOwner($merged, $user);
            foreach ($data['trips'] ?? [] as $id) {
                $trip = Trip::query()->whereKey($id)->firstOrFail();
                Viewer::of($user, $trip)->mustOwn();
                $merged->trips()->attach($trip->id);
            }

            return $merged;
        });

        return response()->json(['url' => route('merged.show', $merged)], 201);
    }

    public function show(MergedTrip $merged, #[CurrentUser] User $user): View
    {
        $viewer = Viewer::of($user, $merged)->mustSee();
        $mine = Trip::query()->sharedDirectlyWith($user)->whereKeyNot($merged->trips()->pluck('trips.id'))->with('memberships')->orderByDesc('starts_on')->limit(200)->get();
        $view = MergedView::build($user, $merged);

        return view('merged.show', [
            'merged' => $merged,
            'view' => $view,
            'canEdit' => $viewer->canEdit(),
            'isOwner' => $viewer->isOwner(),
            'comments' => TripController::comments($merged, $user),
            'props' => [
                'page' => 'merged',
                'id' => $merged->id,
                'base' => '/merged/'.$merged->id,
                'title' => $merged->title,
                'isOwner' => $viewer->isOwner(),
                'companions' => array_map(fn (array $lane): array => ['id' => $lane['id'], 'name' => $lane['name']], $view['lanes']),
                'myTrips' => TripController::ownTrips($mine, $user),
            ],
        ]);
    }

    public function update(Request $request, MergedTrip $merged, #[CurrentUser] User $user): JsonResponse
    {
        Viewer::of($user, $merged)->mustEdit();
        $merged->update($request->validate(['title' => ['required', 'string', 'max:120']]));

        return response()->json(['ok' => true]);
    }

    public function destroy(MergedTrip $merged, #[CurrentUser] User $user): Response
    {
        Viewer::of($user, $merged)->mustOwn();
        DB::transaction(fn () => $merged->delete());

        return response()->noContent();
    }

    /** Anyone on the merged trip may add a trip of their own. Nobody can add someone else's. */
    public function addTrip(Request $request, MergedTrip $merged, #[CurrentUser] User $user): JsonResponse
    {
        Viewer::of($user, $merged)->mustSee();
        $data = $request->validate(['trip_id' => ['required', 'string', 'ulid']]);
        $trip = Trip::query()->whereKey($data['trip_id'])->firstOrFail();
        Viewer::of($user, $trip)->mustOwn();

        DB::transaction(function () use ($merged, $trip): void {
            MergedTrip::query()->whereKey($merged->id)->lockForUpdate()->first();
            if ($merged->trips()->count() >= MergedTrip::MAX_TRIPS) {
                throw ValidationException::withMessages(['trip_id' => 'A merged trip can line up '.MergedTrip::MAX_TRIPS.' trips.']);
            }
            $merged->trips()->syncWithoutDetaching([$trip->id]);
        });

        return response()->json(['ok' => true], 201);
    }

    /** The merged trip's owner, or whoever owns the trip. */
    public function removeTrip(MergedTrip $merged, Trip $trip, #[CurrentUser] User $user): Response
    {
        $viewer = Viewer::of($user, $merged)->mustSee();
        abort_unless($merged->trips()->whereKey($trip->id)->exists(), 404);
        if (! $viewer->isOwner()) {
            Viewer::of($user, $trip)->mustOwn();
        }
        $merged->removeTrip($trip);

        return response()->noContent();
    }

    public function offerRide(Request $request, MergedTrip $merged, OfferRide $offer, #[CurrentUser] User $user): JsonResponse
    {
        Viewer::of($user, $merged)->mustSee();
        $data = $request->validate(['plan_id' => ['required', 'string', 'ulid'], 'edge' => ['required', 'in:start,end']]);
        $offer->handle($user, $merged, $data['plan_id'], $data['edge'] === 'end' ? 'end' : 'start');

        return response()->json(['ok' => true], 201);
    }
}
