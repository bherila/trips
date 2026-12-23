<?php

namespace App\Http\Controllers;

use App\Domain\Access\Sharing;
use App\Domain\Access\Viewer;
use App\Domain\Mail\EmailStatus;
use App\Domain\Mail\ReaderKey;
use App\Domain\Mail\TripAddress;
use App\Domain\Trips\Itinerary;
use App\Domain\Trips\Travelers;
use App\Http\Requests\TripRequest;
use App\Models\Comment;
use App\Models\ForwardedEmail;
use App\Models\Traveler;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

final class TripController extends Controller
{
    /** Newest comments shown on a page. */
    public const COMMENTS_SHOWN = 200;

    public function index(#[CurrentUser] User $user): View
    {
        $trips = Trip::query()->sharedWith($user)->with(['memberships.user', 'travelers'])->orderBy('starts_on')->limit(500)->get();
        $today = now()->subDay()->format('Y-m-d');
        $cards = $trips->map(fn (Trip $trip): array => [
            'id' => $trip->id,
            'title' => $trip->title,
            'travelers' => $trip->travelers->pluck('name')->join(', '),
            'destination' => $trip->destination,
            'dates' => self::dates($trip),
            'past' => $trip->ends_on->format('Y-m-d') < $today,
            'owner' => $trip->owner()?->user_id === $user->id ? null : $trip->owner()?->user?->name,
        ]);

        return view('trips.index', [
            'upcoming' => $cards->where('past', false)->values()->all(),
            'past' => $cards->where('past', true)->reverse()->values()->all(),
            'props' => ['page' => 'index', 'myName' => $user->name],
        ]);
    }

    /** Whoever makes a trip owns it, and is its first traveler unless they leave their name out. */
    public function store(TripRequest $request, Sharing $sharing, Travelers $travelers, #[CurrentUser] User $user): JsonResponse
    {
        $data = $request->validated();
        $trip = DB::transaction(function () use ($data, $sharing, $travelers, $user): Trip {
            $trip = Trip::query()->create(Arr::except($data, 'traveler') + ['created_by_id' => $user->id]);
            $owner = $sharing->addOwner($trip, $user);
            if (isset($data['traveler'])) {
                $travelers->add($user, $trip, ['name' => $data['traveler'], 'membership_id' => $owner->id]);
            }

            return $trip;
        });

        return response()->json(['url' => route('trips.show', $trip)], 201);
    }

    /** `?traveler=` shows one traveler's plans as a list. */
    public function show(Request $request, Trip $trip, #[CurrentUser] User $user): View
    {
        $viewer = Viewer::of($user, $trip)->mustSee();
        $view = Itinerary::build($viewer);
        $only = $trip->travelers->firstWhere('id', $request->query('traveler'));

        return view('trips.show', [
            'trip' => $trip,
            'dates' => self::dates($trip),
            'view' => $only === null ? $view : Itinerary::only($view, $only->id),
            'only' => $only?->name,
            'canEdit' => $viewer->canEdit(),
            'isOwner' => $viewer->isOwner(),
            'emails' => $viewer->canEdit() ? $trip->emails()->whereIn('status', EmailStatus::shown())->latest('id')->limit(20)->get()->map(fn (ForwardedEmail $e): array => $e->present())->all() : [],
            'hasMail' => $viewer->canEdit() && TripAddress::domain() !== null,
            'comments' => $trip->comments()->with('author')->latest('id')->limit(self::COMMENTS_SHOWN)->get()->reverse()->map(fn (Comment $c): array => $c->present($user))->values()->all(),
            'commentEmails' => $viewer->membership->comment_emails ?? true,
            'props' => [
                'page' => 'trip',
                'mail' => $viewer->canEdit() ? self::mail($trip, $user) : null,
                'id' => $trip->id,
                'base' => '/trips/'.$trip->id,
                'title' => $trip->title,
                'trip' => [
                    'title' => $trip->title,
                    'destination' => $trip->destination,
                    'starts_on' => $trip->starts_on->format('Y-m-d'),
                    'ends_on' => $trip->ends_on->format('Y-m-d'),
                    'show_confirmations' => $trip->show_confirmations,
                    'show_prices' => $trip->show_prices,
                ],
                'isOwner' => $viewer->isOwner(),
                'canEdit' => $viewer->canEdit(),
                'travelers' => $trip->travelers->map(fn (Traveler $t): array => ['id' => $t->id, 'name' => $t->name])->values()->all(),
                'me' => $viewer->traveler()?->id,
            ],
        ]);
    }

    public function update(TripRequest $request, Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        $viewer = Viewer::of($user, $trip)->mustEdit();
        // An editor changes the trip; only its owner decides what viewers may see.
        $trip->update($request->safe()->except($viewer->isOwner() ? ['traveler'] : ['traveler', 'show_confirmations', 'show_prices']));

        return response()->json(['ok' => true]);
    }

    public function destroy(Trip $trip, #[CurrentUser] User $user): Response
    {
        Viewer::of($user, $trip)->mustOwn();
        DB::transaction(fn () => $trip->delete());

        return response()->noContent();
    }

    /** @return array{address: string, source: string}|null */
    private static function mail(Trip $trip, User $user): ?array
    {
        $address = TripAddress::of($trip);

        return $address === null ? null : [
            'address' => $address,
            'source' => ReaderKey::source($user)->value,
        ];
    }

    private static function dates(Trip $trip): string
    {
        $range = Itinerary::range($trip->starts_on, $trip->ends_on);

        return $trip->ends_on->isSameYear(now()) ? $range : $range.', '.$trip->ends_on->format('Y');
    }
}
