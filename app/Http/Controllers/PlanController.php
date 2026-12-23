<?php

namespace App\Http\Controllers;

use App\Domain\Plans\SavePlan;
use App\Domain\Trips\ArrangeRide;
use App\Http\Requests\ArrangeRideRequest;
use App\Http\Requests\PlanRequest;
use App\Models\Plan;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

final class PlanController extends Controller
{
    public function __construct(private readonly SavePlan $save) {}

    public function store(PlanRequest $request, Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        return response()->json(['id' => $this->save->create($user, $trip, $request->validated())->id], 201);
    }

    public function update(PlanRequest $request, Plan $plan, #[CurrentUser] User $user): JsonResponse
    {
        return response()->json(['id' => $this->save->update($user, $plan, $request->validated())->id]);
    }

    public function destroy(Plan $plan, #[CurrentUser] User $user): Response
    {
        $this->save->delete($user, $plan);

        return response()->noContent();
    }

    /** Says who drives, that nobody needs to, or that it is open again. */
    public function arrangeRide(ArrangeRideRequest $request, Trip $trip, ArrangeRide $rides, #[CurrentUser] User $user): JsonResponse
    {
        $rides->handle($user, $trip, $request->validated());

        return response()->json(['ok' => true]);
    }
}
