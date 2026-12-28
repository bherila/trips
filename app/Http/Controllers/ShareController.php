<?php

namespace App\Http\Controllers;

use App\Domain\Access\SharedWithMe;
use App\Domain\Access\ShareLink;
use App\Domain\Access\Viewer;
use App\Http\TripPage;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** A trip for anyone with its link (docs/SHARING.md), and the link for those on the trip. */
final class ShareController extends Controller
{
    /** The token in the URL must not leak onward. */
    private const PRIVATE_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ];

    public function show(Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        return self::link(ShareLink::url($user, $trip));
    }

    public function store(Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        return self::link(ShareLink::make($user, $trip));
    }

    public function destroy(Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        ShareLink::stop($user, $trip);

        return self::link(null);
    }

    /** Off the list of trips shared with them. The trip and its link stay. */
    public function forget(string $trip, #[CurrentUser] User $user): Response
    {
        // The same answer for a trip that does not exist and one they did not open.
        abort_unless(SharedWithMe::forget($user, $trip), 404);

        return response()->noContent();
    }

    /** What the link opens, without signing in. Someone on the trip gets their own page of it, and anyone else who is signed in finds it in their list from then on. */
    public function open(Request $request, string $token): Response|RedirectResponse
    {
        $trip = ShareLink::find($token);
        if ($trip === null) {
            return response()->view('trips.shared-ended', [], 404, self::PRIVATE_HEADERS);
        }
        $user = $request->user();
        if ($user instanceof User && Viewer::of($user, $trip)->membership !== null) {
            return redirect()->route('trips.show', ['trip' => $trip, ...$request->only(['traveler', 'part'])])->withHeaders(self::PRIVATE_HEADERS);
        }

        if ($user instanceof User) {
            SharedWithMe::remember($user, $trip);
        }

        return response()->view('trips.shared', TripPage::of(Viewer::byLink($trip), route('shared', ['token' => $token], false), $request->query('traveler')), 200, self::PRIVATE_HEADERS);
    }

    private static function link(?string $url): JsonResponse
    {
        return response()->json(['url' => $url])->header('Cache-Control', 'no-store');
    }
}
