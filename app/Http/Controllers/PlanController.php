<?php

namespace App\Http\Controllers;

use App\Domain\Access\Viewer;
use App\Domain\Plans\PlanChanged;
use App\Domain\Plans\PlanPresenter;
use App\Domain\Plans\PlanVersion;
use App\Domain\Plans\SavePlan;
use App\Domain\Trips\ArrangeRide;
use App\Http\Requests\ArrangeRideRequest;
use App\Http\Requests\ChangePlanRequest;
use App\Http\Requests\DeletePlanRequest;
use App\Http\Requests\NewPlanRequest;
use App\Models\Plan;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;

final class PlanController extends Controller
{
    public function __construct(private readonly SavePlan $save) {}

    public function store(NewPlanRequest $request, Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        $plan = $this->save->create($user, $trip, Arr::except($request->validated(), 'id'), $request->validated('id'));

        return response()->json(self::saved($plan), 201);
    }

    public function update(ChangePlanRequest $request, Plan $plan, #[CurrentUser] User $user): JsonResponse
    {
        try {
            return response()->json(self::saved($this->save->update($user, $plan, Arr::except($request->validated(), 'version'), $request->validated('version'))));
        } catch (PlanChanged $changed) {
            return self::changed($changed, $user);
        }
    }

    public function destroy(DeletePlanRequest $request, Plan $plan, #[CurrentUser] User $user): Response|JsonResponse
    {
        try {
            $this->save->delete($user, $plan, $request->validated('version'));
        } catch (PlanChanged $changed) {
            return self::changed($changed, $user);
        }

        return response()->noContent();
    }

    /** @return array{id: string, version: string} */
    private static function saved(Plan $plan): array
    {
        return ['id' => $plan->id, 'version' => PlanVersion::of($plan)];
    }

    /** What the plan says now, so the browser can combine the two changes or ask (resources/js/trips/offline/changes.ts). */
    private static function changed(PlanChanged $changed, User $user): JsonResponse
    {
        return response()->json([
            'message' => $changed->getMessage(),
            'plan' => PlanPresenter::present($changed->plan, Viewer::of($user, $changed->plan->trip)),
            'version' => PlanVersion::of($changed->plan),
        ], 409);
    }

    /** Says who drives, that nobody needs to, or that it is open again. */
    public function arrangeRide(ArrangeRideRequest $request, Trip $trip, ArrangeRide $rides, #[CurrentUser] User $user): JsonResponse
    {
        $rides->handle($user, $trip, $request->validated());

        return response()->json(['ok' => true]);
    }
}
