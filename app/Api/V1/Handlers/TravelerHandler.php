<?php

namespace App\Api\V1\Handlers;

use App\Domain\Access\Viewer;
use App\Domain\Trips\Travelers;
use App\Http\Requests\NewTravelerRequest;
use App\Http\Requests\TravelerChangesRequest;
use App\Models\Traveler;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;

/** Who is going. This gives nobody access to the trip: that is for a person. */
final class TravelerHandler
{
    public function __construct(private readonly Travelers $travelers) {}

    public function store(NewTravelerRequest $request, Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        $you = $request->boolean('you') ? Viewer::of($user, $trip)->membership?->id : null;

        return new JsonResponse(['data' => Travelers::present($this->travelers->add($user, $trip, Arr::except($request->validated(), 'you') + ['membership_id' => $you]))], 201);
    }

    public function update(TravelerChangesRequest $request, Traveler $traveler, #[CurrentUser] User $user): JsonResponse
    {
        $this->travelers->update($user, $traveler, $request->validated());

        return new JsonResponse(['data' => Travelers::present($traveler)]);
    }

    public function destroy(Traveler $traveler, #[CurrentUser] User $user): JsonResponse
    {
        $this->travelers->remove($user, $traveler);

        return new JsonResponse(['data' => ['deleted' => $traveler->id]]);
    }
}
