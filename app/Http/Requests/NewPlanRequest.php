<?php

namespace App\Http\Requests;

/** A new plan from the site. The browser names it, so that sending it twice adds it once (docs/OFFLINE.md). */
final class NewPlanRequest extends PlanRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return parent::rules() + ['id' => ['sometimes', 'string', 'ulid', 'lowercase']];
    }
}
