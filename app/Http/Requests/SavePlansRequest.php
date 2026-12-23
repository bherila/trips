<?php

namespace App\Http\Requests;

use App\Domain\Plans\SavePlans;

/** Several plans at once. Each is held to PlanRequest's rules when it is saved (SavePlans). */
final class SavePlansRequest extends SubjectRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $fields = array_filter(array_keys((new PlanRequest)->rules()), fn (string $field): bool => ! str_contains($field, '.'));

        return [
            'plans' => ['required', 'array', 'list', 'max:'.SavePlans::MAX],
            'plans.*' => ['required', 'array:id,'.implode(',', $fields)],
            'plans.*.id' => ['sometimes', 'string', 'ulid', 'distinct:ignore_case'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'plans.*.required' => 'Plan :position is empty.',
            'plans.*.array' => 'Plan :position is not a plan, or has a field that is not accepted.',
            'plans.*.id.ulid' => 'Plan :position: that is not the id of a plan.',
            'plans.*.id.distinct' => 'Plan :position: another plan here has the same id. Put all the changes to one plan together.',
        ];
    }
}
