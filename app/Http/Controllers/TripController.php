<?php

namespace App\Http\Controllers;

use App\Domain\Access\Role;
use App\Domain\Access\Sharing;
use App\Domain\Access\Viewer;
use App\Domain\Mail\EmailReader;
use App\Domain\Mail\EmailStatus;
use App\Domain\Mail\TripAddress;
use App\Domain\Merged\MergedView;
use App\Domain\Trips\TripTimeline;
use App\Http\Requests\TripRequest;
use App\Models\AiKey;
use App\Models\Comment;
use App\Models\ForwardedEmail;
use App\Models\Membership;
use App\Models\MergedTrip;
use App\Models\Trip;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class TripController extends Controller
{
    /** Newest comments shown on a page. */
    public const COMMENTS_SHOWN = 200;

    public function index(#[CurrentUser] User $user): View
    {
        $trips = Trip::query()->sharedDirectlyWith($user)->with('memberships.user')->orderBy('starts_on')->limit(500)->get();
        $merged = MergedTrip::query()->sharedDirectlyWith($user)->with('trips')->latest('id')->limit(200)->get();
        $today = now()->subDay()->format('Y-m-d');
        $cards = $trips->map(fn (Trip $trip): array => [
            'id' => $trip->id,
            'title' => $trip->title,
            'traveler' => $trip->traveler,
            'destination' => $trip->destination,
            'dates' => self::dates($trip),
            'past' => $trip->ends_on->format('Y-m-d') < $today,
            'owner' => $trip->owner()?->user_id === $user->id ? null : $trip->owner()?->user?->name,
        ]);

        return view('trips.index', [
            'upcoming' => $cards->where('past', false)->values()->all(),
            'past' => $cards->where('past', true)->reverse()->values()->all(),
            'merged' => $merged->map(fn (MergedTrip $m): array => [
                'id' => $m->id,
                'title' => $m->title,
                'travelers' => $m->trips->pluck('traveler')->values()->all(),
            ])->all(),
            'props' => [
                'page' => 'index',
                'myName' => $user->name,
                'myTrips' => self::ownTrips($trips, $user),
            ],
        ]);
    }

    public function store(TripRequest $request, Sharing $sharing, #[CurrentUser] User $user): JsonResponse
    {
        $trip = DB::transaction(function () use ($request, $sharing, $user): Trip {
            $trip = Trip::query()->create($request->validated() + ['created_by_id' => $user->id]);
            $sharing->addOwner($trip, $user);

            return $trip;
        });

        return response()->json(['url' => route('trips.show', $trip)], 201);
    }

    public function show(Trip $trip, #[CurrentUser] User $user): View
    {
        $viewer = Viewer::of($user, $trip)->mustSee();
        $merged = $trip->mergedTrips()->sharedDirectlyWith($user)->with('trips')->get();

        return view('trips.show', [
            'trip' => $trip,
            'dates' => self::dates($trip),
            'days' => TripTimeline::build($user, $trip),
            'canEdit' => $viewer->canEdit(),
            'isOwner' => $viewer->isOwner(),
            'direct' => $viewer->direct,
            'merged' => $merged->map(fn (MergedTrip $m): array => ['id' => $m->id, 'title' => $m->title])->all(),
            'emails' => $viewer->canEdit() ? $trip->emails()->whereIn('status', EmailStatus::shown())->latest('id')->limit(20)->get()->map(fn (ForwardedEmail $e): array => $e->present())->all() : [],
            'hasMail' => $viewer->canEdit() && TripAddress::domain() !== null,
            'comments' => $viewer->direct ? self::comments($trip, $user) : [],
            'props' => [
                'page' => 'trip',
                'mail' => $viewer->canEdit() ? self::mail($trip, $viewer->isOwner()) : null,
                'id' => $trip->id,
                'base' => '/trips/'.$trip->id,
                'title' => $trip->title,
                'trip' => [
                    'title' => $trip->title,
                    'traveler' => $trip->traveler,
                    'destination' => $trip->destination,
                    'starts_on' => $trip->starts_on->format('Y-m-d'),
                    'ends_on' => $trip->ends_on->format('Y-m-d'),
                    'show_confirmations' => $trip->show_confirmations,
                    'show_prices' => $trip->show_prices,
                ],
                'isOwner' => $viewer->isOwner(),
                'companions' => $merged->flatMap(fn (MergedTrip $m) => $m->trips)->unique('id')->reject(fn (Trip $t): bool => $t->id === $trip->id)
                    ->map(fn (Trip $t): array => ['id' => $t->id, 'name' => $t->traveler])->values()->all(),
            ],
        ]);
    }

    public function update(TripRequest $request, Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        $viewer = Viewer::of($user, $trip)->mustEdit();
        // An editor changes the trip; only its owner decides what viewers may see.
        $trip->update($viewer->isOwner() ? $request->validated() : $request->safe()->except(['show_confirmations', 'show_prices']));

        return response()->json(['ok' => true]);
    }

    public function destroy(Trip $trip, #[CurrentUser] User $user): Response
    {
        Viewer::of($user, $trip)->mustOwn();
        DB::transaction(fn () => $trip->delete());

        return response()->noContent();
    }

    /** @return array{address: string, source: string|null, provider: string|null}|null */
    private static function mail(Trip $trip, bool $isOwner): ?array
    {
        $address = TripAddress::of($trip);

        return $address === null ? null : [
            'address' => $address,
            'source' => EmailReader::source($trip),
            'provider' => $isOwner ? AiKey::query()->whereKey($trip->created_by_id)->value('provider') : null,
        ];
    }

    private static function dates(Trip $trip): string
    {
        $range = MergedView::range(CarbonImmutable::parse($trip->starts_on), CarbonImmutable::parse($trip->ends_on));

        return $trip->ends_on->isSameYear(now()) ? $range : $range.', '.$trip->ends_on->format('Y');
    }

    /**
     * @param  iterable<Trip>  $trips  with memberships loaded
     * @return list<array{id: string, title: string, traveler: string}>
     */
    public static function ownTrips(iterable $trips, User $user): array
    {
        return array_values(collect($trips)
            ->filter(fn (Trip $t): bool => $t->memberships->contains(fn (Membership $m): bool => $m->user_id === $user->id && $m->role === Role::Owner))
            ->map(fn (Trip $t): array => ['id' => $t->id, 'title' => $t->title, 'traveler' => $t->traveler])
            ->all());
    }

    /** @return list<array{id: int, author: string, mine: bool, body: string, at: string}> */
    public static function comments(Trip|MergedTrip $subject, User $user): array
    {
        return array_values($subject->comments()->with('author')->latest('id')->limit(self::COMMENTS_SHOWN)->get()
            ->reverse()->map(fn (Comment $c): array => $c->present($user))->all());
    }
}
