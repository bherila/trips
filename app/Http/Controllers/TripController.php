<?php

namespace App\Http\Controllers;

use App\Domain\Access\SharedWithMe;
use App\Domain\Access\ShareLink;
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
use Closure;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class TripController extends Controller
{
    /** Newest comments shown on a page. */
    public const COMMENTS_SHOWN = 200;

    public function index(#[CurrentUser] User $user): View
    {
        $cards = self::cards(Trip::query()->sharedWith($user)->with('memberships.user'), fn (Trip $trip): array => [
            'href' => route('trips.show', $trip),
            'by' => $trip->owner()?->user_id === $user->id ? null : $trip->owner()?->user?->name,
        ]);
        $shared = self::cards(SharedWithMe::of($user), fn (Trip $trip): array => ['href' => ShareLink::address($trip), 'by' => null]);

        return view('trips.index', [
            'inProgress' => $cards->where('status', TripStatus::InProgress)->values()->all(),
            'upcoming' => $cards->where('status', TripStatus::Upcoming)->values()->all(),
            'past' => $cards->where('status', TripStatus::Past)->reverse()->values()->all(),
            // Those to come first, then the past ones, latest first.
            'shared' => [...$shared->where('status', '!==', TripStatus::Past), ...$shared->where('status', TripStatus::Past)->reverse()],
            'props' => ['page' => 'index', 'myName' => $user->name],
        ]);
    }

    /**
     * @param  Builder<Trip>  $trips
     * @param  Closure(Trip): array{href: string|null, by: string|null}  $more
     * @return Collection<int, array{id: string, title: string, about: string, status: TripStatus, href: string|null, by: string|null}> in the order they happen
     */
    private static function cards(Builder $trips, Closure $more): Collection
    {
        return $trips->withPlanDays()->with('travelers')->latest('id')->limit(500)->get()
            ->sortBy(fn (Trip $trip): string => TripDays::of($trip)->order())
            ->toBase()->map(fn (Trip $trip): array => [
                'id' => $trip->id,
                'title' => $trip->title,
                'about' => implode(' · ', array_filter([$trip->travelers->pluck('name')->join(', '), $trip->destination, TripPage::dates(TripDays::of($trip))])),
                'status' => TripDays::of($trip)->status(),
                ...$more($trip),
            ])->values();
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
