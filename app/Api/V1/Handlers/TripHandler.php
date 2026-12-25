<?php

namespace App\Api\V1\Handlers;

use App\Domain\Access\Viewer;
use App\Domain\Trips\Itinerary;
use App\Domain\Trips\SaveTrip;
use App\Domain\Trips\TripDays;
use App\Domain\Trips\TripStatus;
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
        $when = TripStatus::from($request->validated('when', TripStatus::Upcoming->value));
        $past = $when === TripStatus::Past;
        $trips = Trip::query()->sharedWith($user)->withPlanDays()->with(['memberships', 'travelers'])->latest('id')->limit(500)->get()
            ->filter(fn (Trip $trip): bool => match ($when) {
                TripStatus::Upcoming => TripDays::of($trip)->status() !== TripStatus::Past,
                default => TripDays::of($trip)->status() === $when,
            })
            ->sortBy(fn (Trip $trip): string => TripDays::of($trip)->order(), descending: $past)->take(self::MAX_TRIPS);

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

    /** @return array{id: string, title: string, destination: string|null, starts_on: string|null, ends_on: string|null, status: string, dates_from_plans: bool, url: string} */
    private static function summary(Trip $trip): array
    {
        $days = TripDays::of($trip);

        return [
            'id' => $trip->id,
            'title' => $trip->title,
            'destination' => $trip->destination,
            'starts_on' => $days->first?->format('Y-m-d'),
            'ends_on' => $days->last?->format('Y-m-d'),
            'status' => $days->status()->value,
            'dates_from_plans' => $trip->starts_on === null,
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
            'parts' => $view['parts'],
            'open_items' => $view['open_items'],
            'plans' => array_column($view['items'], 'plan'),
            'missing_rides' => array_map(fn (array $gap): array => ['plan_id' => $gap['plan_id'], 'message' => $gap['message'].' '.$gap['detail']], $view['gaps']),
            'comments' => $trip->comments()->with('author')->latest('id')->limit(self::COMMENTS)->get()->reverse()->map(fn (Comment $c): array => $c->present($viewer->user))->values()->all(),
            // The trip's private address is not given: whoever holds it can post mail to the trip.
            'emails_waiting' => $viewer->canEdit() ? count(ForwardedEmail::waitingOn($trip)) : null,
        ]], $status);
    }
}
