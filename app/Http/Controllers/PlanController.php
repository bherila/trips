<?php

namespace App\Http\Controllers;

use App\Domain\Access\Viewer;
use App\Domain\Plans\SavePlan;
use App\Http\Requests\PlanRequest;
use App\Models\MergedTrip;
use App\Models\Plan;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

final class PlanController extends Controller
{
    public function __construct(private readonly SavePlan $save) {}

    public function storeOnTrip(PlanRequest $request, Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        return response()->json(['id' => $this->save->create($user, $trip, $request->validated())->id], 201);
    }

    public function storeOnMerged(PlanRequest $request, MergedTrip $merged, #[CurrentUser] User $user): JsonResponse
    {
        return response()->json(['id' => $this->save->create($user, $merged, $request->validated())->id], 201);
    }

    public function update(PlanRequest $request, Plan $plan, #[CurrentUser] User $user): JsonResponse
    {
        return response()->json(['id' => $this->save->update($user, $plan, $request->validated())->id]);
    }

    public function destroy(Plan $plan, #[CurrentUser] User $user): Response
    {
        Viewer::ofPlan($user, $plan)->mustEdit();
        $plan->delete();

        return response()->noContent();
    }

    /** "They'll take a taxi": stop asking who drives this traveler. */
    public function noRideNeeded(Plan $plan, #[CurrentUser] User $user): JsonResponse
    {
        Viewer::ofPlan($user, $plan)->mustEdit();
        $plan->update(['ride_not_needed' => true]);

        return response()->json(['ok' => true]);
    }
}
