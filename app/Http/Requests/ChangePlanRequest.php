<?php

namespace App\Http\Requests;

/** A changed plan from the site, with the version it was changed from (App\Domain\Plans\PlanVersion). */
final class ChangePlanRequest extends PlanRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return parent::rules() + ['version' => ['sometimes', 'string', 'max:64']];
    }
}
