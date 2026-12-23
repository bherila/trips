<?php

namespace App\Http\Requests;

use App\Domain\Access\Viewer;
use App\Models\Plan;
use App\Models\User;

/** Some of a plan's details. What is left out stays as it is, and null clears an optional one. */
final class PlanChangesRequest extends PlanRequest
{
    protected function prepareForValidation(): void
    {
        [$plan, $user] = [$this->route('plan'), $this->user()];
        if ($plan instanceof Plan && $user instanceof User) {
            $this->mergeIfMissing(self::of($plan, Viewer::of($user, $plan->trip)));
        }
    }
}
