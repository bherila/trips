<?php

namespace App\Domain\Plans;

use App\Domain\Access\Viewer;
use App\Http\Requests\PlanRequest;
use App\Models\Plan;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Several plans on one trip, added or changed together: all of them, or none if any is wrong. */
final class SavePlans
{
    /** Most plans in one go. */
    public const MAX = 20;

    public function __construct(private readonly SavePlan $save) {}

    /**
     * Each is saved in turn, just as if it had been sent alone. What a change leaves out is therefore
     * read only when its turn comes: a flight earlier in the list may have moved its ride by then.
     *
     * @param  list<array<string, mixed>>  $items  shaped by App\Http\Requests\SavePlansRequest; one with an `id` changes that plan
     * @return list<Plan> in the order given
     *
     * @throws ValidationException with every mistake, under `plans.<index>.<field>`
     */
    public function handle(User $actor, Trip $trip, array $items): array
    {
        $viewer = Viewer::of($actor, $trip)->mustEdit();

        // Someone changing one plan does not lock the trip, so the two can collide: try again.
        return DB::transaction(function () use ($actor, $viewer, $trip, $items): array {
            Trip::query()->whereKey($trip->id)->lockForUpdate()->first();
            $saved = $mistakes = [];
            foreach ($items as $index => $item) {
                try {
                    $saved[] = $this->one($actor, $viewer, $trip, $item)->id;
                } catch (ValidationException $wrong) {
                    foreach ($wrong->errors() as $field => $messages) {
                        $mistakes["plans.{$index}.{$field}"] = array_map(fn (string $message): string => 'Plan '.($index + 1).': '.$message, $messages);
                    }
                }
            }
            if ($mistakes !== []) {
                throw ValidationException::withMessages(['plans' => ['Nothing was saved. Correct what is wrong and send all the plans again.']] + $mistakes);
            }
            // Read at the end, because a later plan can move an earlier one.
            $plans = $trip->plans()->with('travelers')->whereKey($saved)->get();

            return array_map(fn (string $id): Plan => $plans->findOrFail($id), $saved);
        }, attempts: 3);
    }

    /** @param array<string, mixed> $item */
    private function one(User $actor, Viewer $viewer, Trip $trip, array $item): Plan
    {
        $plan = $before = null;
        if (isset($item['id'])) {
            // The same answer for a plan on another trip and for one that does not exist.
            $plan = $trip->plans()->with('travelers')->whereKey($item['id'])->first()
                ?? throw ValidationException::withMessages(['id' => 'No plan on this trip has this id. Leave the id out to add a new plan.']);
            $before = PlanRequest::of($plan, $viewer);
            $item += $before;
        }
        $data = Airports::checked(Validator::make($item, (new PlanRequest)->rules())->validate(), $before);

        return $plan === null ? $this->save->create($actor, $trip, $data) : $this->save->update($actor, $plan, $data);
    }
}
