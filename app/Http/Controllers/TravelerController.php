<?php

namespace App\Http\Controllers;

use App\Domain\Trips\Travelers;
use App\Http\Requests\TravelerRequest;
use App\Models\Traveler;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** Who is going on a trip. */
final class TravelerController extends Controller
{
    public function __construct(private readonly Travelers $travelers) {}

    public function store(TravelerRequest $request, Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        return response()->json(['id' => $this->travelers->add($user, $trip, $request->validated())->id], 201);
    }

    public function update(TravelerRequest $request, Traveler $traveler, #[CurrentUser] User $user): JsonResponse
    {
        $this->travelers->update($user, $traveler, $request->validated());

        return response()->json(['ok' => true]);
    }

    public function destroy(Traveler $traveler, #[CurrentUser] User $user): Response
    {
        $this->travelers->remove($user, $traveler);

        return response()->noContent();
    }
}
