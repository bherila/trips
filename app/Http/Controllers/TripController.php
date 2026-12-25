<?php

namespace App\Http\Controllers;

use App\Domain\Access\Viewer;
use App\Domain\Mail\EmailStatus;
use App\Domain\Mail\ReaderKey;
use App\Domain\Mail\TripAddress;
use App\Domain\Trips\RecentAirports;
use App\Domain\Trips\SaveTrip;
use App\Domain\Trips\TripDays;
use App\Domain\Trips\TripStatus;
use App\Http\Requests\TripRequest;
use App\Http\TripPage;
use App\Models\Comment;
use App\Models\ForwardedEmail;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class TripController extends Controller
{
    /** Newest comments shown on a page. */
    public const COMMENTS_SHOWN = 200;

    public function index(#[CurrentUser] User $user): View
    {
        $trips = Trip::query()->sharedWith($user)->withPlanDays()->with(['memberships.user', 'travelers'])->latest('id')->limit(500)->get()
            ->sortBy(fn (Trip $trip): string => TripDays::of($trip)->order());
        $cards = $trips->map(fn (Trip $trip): array => [
            'id' => $trip->id,
            'title' => $trip->title,
            'travelers' => $trip->travelers->pluck('name')->join(', '),
            'destination' => $trip->destination,
            'dates' => TripPage::dates(TripDays::of($trip)),
            'status' => TripDays::of($trip)->status(),
            'owner' => $trip->owner()?->user_id === $user->id ? null : $trip->owner()?->user?->name,
        ]);

        return view('trips.index', [
            'inProgress' => $cards->where('status', TripStatus::InProgress)->values()->all(),
            'upcoming' => $cards->where('status', TripStatus::Upcoming)->values()->all(),
            'past' => $cards->where('status', TripStatus::Past)->reverse()->values()->all(),
            'props' => ['page' => 'index', 'myName' => $user->name],
        ]);
    }

    public function store(TripRequest $request, SaveTrip $save, #[CurrentUser] User $user): JsonResponse
    {
        return response()->json(['url' => route('trips.show', $save->create($user, $request->validated()))], 201);
    }

    /** `?traveler=` shows one traveler's plans as a list. */
    public function show(Request $request, Trip $trip, #[CurrentUser] User $user): View
    {
        $viewer = Viewer::of($user, $trip)->mustSee();
        $page = TripPage::of($viewer, '/trips/'.$trip->id, $request->query('traveler'));
        $canEdit = $viewer->canEdit();

        return view('trips.show', [
            ...$page,
            'canEdit' => $canEdit,
            'isOwner' => $viewer->isOwner(),
            'emails' => $canEdit ? $trip->emails()->whereIn('status', EmailStatus::shown())->latest('id')->limit(20)->get()->map(fn (ForwardedEmail $e): array => $e->present())->all() : [],
            'hasMail' => $canEdit && TripAddress::domain() !== null,
            'comments' => $trip->comments()->with('author')->latest('id')->limit(self::COMMENTS_SHOWN)->get()->reverse()->map(fn (Comment $c): array => $c->present($user))->values()->all(),
            'commentEmails' => $viewer->membership->comment_emails ?? true,
            // Only someone who is going has rides.
            'rideEmails' => $viewer->traveler() === null ? null : ($viewer->membership->ride_emails ?? true),
            'props' => ['mail' => $canEdit ? self::mail($trip, $user) : null, 'airports' => $canEdit ? RecentAirports::of($user) : []] + $page['props'],
        ]);
    }

    public function update(TripRequest $request, Trip $trip, SaveTrip $save, #[CurrentUser] User $user): JsonResponse
    {
        $save->update($user, $trip, $request->validated());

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
}
