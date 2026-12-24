<?php

namespace App\Http\Controllers;

use App\Domain\Access\Viewer;
use App\Domain\Trips\CalendarFeed;
use App\Domain\Trips\CalendarLink;
use App\Models\Membership;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** Someone's own plans on a trip in their calendar app (docs/CALENDAR.md). */
final class CalendarController extends Controller
{
    public function show(Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        return self::link(self::membership($user, $trip));
    }

    public function store(Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        $membership = self::membership($user, $trip);
        CalendarLink::make($membership);

        return self::link($membership);
    }

    public function destroy(Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        $membership = self::membership($user, $trip);
        CalendarLink::stop($membership);

        return self::link($membership);
    }

    /** For the calendar app, which cannot sign in. */
    public function feed(string $token): Response
    {
        $membership = CalendarLink::find($token);
        abort_if($membership?->user === null, 404);

        return response(CalendarFeed::of(Viewer::of($membership->user, $membership->trip)), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'inline; filename="trip.ics"',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private static function membership(User $user, Trip $trip): Membership
    {
        return Viewer::of($user, $trip)->mustSee()->membership ?? throw new ModelNotFoundException;
    }

    private static function link(Membership $membership): JsonResponse
    {
        return response()->json(['url' => CalendarLink::url($membership)])->header('Cache-Control', 'no-store');
    }
}
