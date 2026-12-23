<?php

namespace App\Http\Controllers;

use App\Domain\Access\Viewer;
use App\Domain\Plans\SavePlan;
use App\Domain\Trips\OfferRide;
use App\Http\Requests\OfferRideRequest;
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
        Viewer::of($user, $plan->trip)->mustEdit();
        $plan->delete();

        return response()->noContent();
    }

    public function offerRide(OfferRideRequest $request, Trip $trip, OfferRide $offer, #[CurrentUser] User $user): JsonResponse
    {
        $data = $request->validated();

        return response()->json(['id' => $offer->handle($user, $trip, $data['plan_id'], $data['edge'] === 'end' ? 'end' : 'start')->id], 201);
    }

    /** "They'll take a taxi": stop asking who drives the people on it. */
    public function noRideNeeded(Plan $plan, #[CurrentUser] User $user): JsonResponse
    {
        Viewer::of($user, $plan->trip)->mustEdit();
        $plan->update(['ride_not_needed' => true]);

        return response()->json(['ok' => true]);
    }
}
