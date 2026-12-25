<?php

namespace App\Api\V1\Handlers;

use App\Domain\Trips\Parts;
use App\Http\Requests\PartChangesRequest;
use App\Http\Requests\PartRequest;
use App\Models\Trip;
use App\Models\TripPart;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;

final class PartHandler
{
    public function __construct(private readonly Parts $parts) {}

    public function store(PartRequest $request, Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse(['data' => Parts::present($this->parts->add($user, $trip, $request->validated()))], 201);
    }

    public function update(PartChangesRequest $request, TripPart $part, #[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse(['data' => Parts::present($this->parts->update($user, $part, $request->validated()))]);
    }

    public function destroy(TripPart $part, #[CurrentUser] User $user): JsonResponse
    {
        $this->parts->remove($user, $part);

        return new JsonResponse(['data' => ['deleted' => $part->id]]);
    }
}
