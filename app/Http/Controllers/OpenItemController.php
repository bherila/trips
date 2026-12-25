<?php

namespace App\Http\Controllers;

use App\Domain\Trips\OpenItems;
use App\Http\Requests\OpenItemRequest;
use App\Models\OpenItem;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** What is not decided yet on a trip. */
final class OpenItemController extends Controller
{
    public function __construct(private readonly OpenItems $items) {}

    public function store(OpenItemRequest $request, Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        return response()->json(['id' => $this->items->add($user, $trip, $request->validated())->id], 201);
    }

    public function update(OpenItemRequest $request, OpenItem $item, #[CurrentUser] User $user): JsonResponse
    {
        $this->items->update($user, $item, $request->validated());

        return response()->json(['ok' => true]);
    }

    public function destroy(OpenItem $item, #[CurrentUser] User $user): Response
    {
        $this->items->remove($user, $item);

        return response()->noContent();
    }
}
