<?php

namespace App\Api\V1\Handlers;

use App\Domain\Access\Viewer;
use App\Domain\Trips\Itinerary;
use App\Domain\Trips\SaveTrip;
use App\Http\Requests\TripChangesRequest;
use App\Http\Requests\TripListRequest;
use App\Http\Requests\TripRequest;
use App\Models\Comment;
use App\Models\ForwardedEmail;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;

/** The trips a person can open. Plans in them have been through PlanPresenter (Itinerary). */
final class TripHandler
{
    public const MAX_TRIPS = 200;

    /** Newest comments given with a trip. */
    public const COMMENTS = 50;

    public function __construct(private readonly SaveTrip $save) {}

    public function index(TripListRequest $request, #[CurrentUser] User $user): JsonResponse
    {
        $past = $request->validated('when') === 'past';
        // A day of grace, as on the website: it may still be that day where the person is.
        $trips = Trip::query()->sharedWith($user)->with(['memberships', 'travelers'])
            ->where('ends_on', $past ? '<' : '>=', now()->subDay()->startOfDay())
            ->orderBy('starts_on', $past ? 'desc' : 'asc')->limit(self::MAX_TRIPS)->get();

        return new JsonResponse(['data' => $trips->map(fn (Trip $trip): array => self::summary($trip) + [
            'role' => (string) $trip->memberships->firstWhere('user_id', $user->id)?->role->value,
            'travelers' => $trip->travelers->pluck('name')->all(),
        ])->values()->all()]);
    }

    public function show(Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        return self::whole(Viewer::of($user, $trip)->mustSee());
    }

    public function store(TripRequest $request, #[CurrentUser] User $user): JsonResponse
    {
        return self::whole(Viewer::of($user, $this->save->create($user, $request->validated())->refresh()), 201);
    }

    public function update(TripChangesRequest $request, Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        $this->save->update($user, $trip, $request->validated());

        return self::whole(Viewer::of($user, $trip));
    }

    /** @return array{id: string, title: string, destination: string|null, starts_on: string, ends_on: string, url: string} */
    private static function summary(Trip $trip): array
    {
        return [
            'id' => $trip->id,
            'title' => $trip->title,
            'destination' => $trip->destination,
            'starts_on' => $trip->starts_on->format('Y-m-d'),
            'ends_on' => $trip->ends_on->format('Y-m-d'),
            'url' => route('trips.show', $trip),
        ];
    }

    private static function whole(Viewer $viewer, int $status = 200): JsonResponse
    {
        $trip = $viewer->trip;
        $view = Itinerary::build($viewer);

        return new JsonResponse(['data' => self::summary($trip) + [
            'role' => (string) $viewer->membership?->role->value,
            'your_traveler_id' => $viewer->traveler()?->id,
            'travelers' => array_map(fn (array $lane): array => ['id' => $lane['id'], 'name' => $lane['name'], 'there' => $lane['detail']], $view['lanes']),
            'together' => $view['together'],
            'plans' => array_column(array_merge(...array_column($view['blocks'], 'rows')), 'plan'),
            'missing_rides' => array_map(fn (array $gap): array => ['plan_id' => $gap['plan_id'], 'message' => $gap['message'].' '.$gap['detail']], $view['gaps']),
            'comments' => $trip->comments()->with('author')->latest('id')->limit(self::COMMENTS)->get()->reverse()->map(fn (Comment $c): array => $c->present($viewer->user))->values()->all(),
            // The trip's private address is not given: whoever holds it can post mail to the trip.
            'emails_waiting' => $viewer->canEdit() ? count(ForwardedEmail::waitingOn($trip)) : null,
        ]], $status);
    }
}
