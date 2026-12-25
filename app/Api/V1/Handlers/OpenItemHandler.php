<?php

namespace App\Api\V1\Handlers;

use App\Domain\Trips\OpenItems;
use App\Http\Requests\OpenItemChangesRequest;
use App\Http\Requests\OpenItemRequest;
use App\Models\OpenItem;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;

final class OpenItemHandler
{
    public function __construct(private readonly OpenItems $items) {}

    public function store(OpenItemRequest $request, Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse(['data' => OpenItems::present($this->items->add($user, $trip, $request->validated()))], 201);
    }

    public function update(OpenItemChangesRequest $request, OpenItem $item, #[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse(['data' => OpenItems::present($this->items->update($user, $item, $request->validated()))]);
    }

    public function destroy(OpenItem $item, #[CurrentUser] User $user): JsonResponse
    {
        $this->items->remove($user, $item);

        return new JsonResponse(['data' => ['deleted' => $item->id]]);
    }
}
