<?php

namespace App\Http\Controllers;

use App\Domain\Trips\Parts;
use App\Http\Requests\PartRequest;
use App\Models\Trip;
use App\Models\TripPart;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** The parts of a trip. */
final class PartController extends Controller
{
    public function __construct(private readonly Parts $parts) {}

    public function store(PartRequest $request, Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        return response()->json(['id' => $this->parts->add($user, $trip, $request->validated())->id], 201);
    }

    public function update(PartRequest $request, TripPart $part, #[CurrentUser] User $user): JsonResponse
    {
        $this->parts->update($user, $part, $request->validated());

        return response()->json(['ok' => true]);
    }

    public function destroy(TripPart $part, #[CurrentUser] User $user): Response
    {
        $this->parts->remove($user, $part);

        return response()->noContent();
    }
}
