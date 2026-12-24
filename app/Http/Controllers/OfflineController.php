<?php

namespace App\Http\Controllers;

use App\Domain\Trips\TripDays;
use App\Domain\Trips\TripStatus;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** What the browser needs to work without a connection (docs/OFFLINE.md). */
final class OfflineController extends Controller
{
    /**
     * Asked when a page opens and when the connection is back: who is signed in, a token for the
     * writes that waited, and which trips to keep on the device. A trip that is not in `trips` is
     * deleted from it.
     */
    public function state(#[CurrentUser] User $user): JsonResponse
    {
        $trips = Trip::query()->sharedWith($user)->withPlanDays()->latest('id')->limit(500)->get();

        return response()->json([
            'user' => (string) $user->id,
            'csrf' => csrf_token(),
            'build' => (string) Vite::manifestHash(),
            'trips' => $trips->pluck('id')->all(),
            'current' => $trips->filter(fn (Trip $trip): bool => TripDays::of($trip)->status() !== TripStatus::Past)->pluck('id')->values()->all(),
        ])->header('Cache-Control', 'private, no-store');
    }

    /** From the root, so that it covers every page, and never from a cache, so that a fix arrives. */
    public function worker(): BinaryFileResponse
    {
        return response()->file(resource_path('js/worker.js'), ['Content-Type' => 'text/javascript; charset=utf-8', 'Cache-Control' => 'no-cache']);
    }

    /** Shown for a page that is not on the device. It is the same for everyone. */
    public function page(): View
    {
        return view('offline');
    }
}
