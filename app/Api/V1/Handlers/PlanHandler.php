<?php

namespace App\Api\V1\Handlers;

use App\Domain\Access\Viewer;
use App\Domain\Plans\Airports;
use App\Domain\Plans\PlanPresenter;
use App\Domain\Plans\SavePlan;
use App\Domain\Plans\SavePlans;
use App\Http\Requests\PlanChangesRequest;
use App\Http\Requests\PlanRequest;
use App\Http\Requests\SavePlansRequest;
use App\Models\Plan;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;

final class PlanHandler
{
    public function __construct(private readonly SavePlan $save) {}

    public function store(PlanRequest $request, Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        return self::answer($this->save->create($user, $trip, Airports::checked($request->validated())), $trip, $user, 201);
    }

    public function update(PlanChangesRequest $request, Plan $plan, #[CurrentUser] User $user): JsonResponse
    {
        return self::answer($this->save->update($user, $plan, Airports::checked($request->validated(), PlanRequest::of($plan, Viewer::of($user, $plan->trip)))), $plan->trip, $user);
    }

    public function save(SavePlansRequest $request, Trip $trip, SavePlans $save, #[CurrentUser] User $user): JsonResponse
    {
        $plans = $save->handle($user, $trip, $request->validated('plans'));
        $viewer = Viewer::of($user, $trip);

        return new JsonResponse(['data' => array_map(fn (Plan $plan): array => PlanPresenter::present($plan, $viewer), $plans)]);
    }

    public function destroy(Plan $plan, #[CurrentUser] User $user): JsonResponse
    {
        $this->save->delete($user, $plan);

        return new JsonResponse(['data' => ['deleted' => $plan->id]]);
    }

    private static function answer(Plan $plan, Trip $trip, User $user, int $status = 200): JsonResponse
    {
        return new JsonResponse(['data' => PlanPresenter::present($plan->refresh()->load('travelers'), Viewer::of($user, $trip))], $status);
    }
}
