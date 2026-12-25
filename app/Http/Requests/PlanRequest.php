<?php

namespace App\Http\Requests;

use App\Domain\Access\Viewer;
use App\Domain\Plans\PlanKind;
use App\Domain\Plans\PlanPresenter;
use App\Domain\Trips\Travelers;
use App\Models\Plan;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/**
 * The whole plan, on create and on update. What the person may change is decided in the action.
 * `travelers` is who it is for, and empty means everyone; left out, a new plan gets the usual people
 * (SavePlan) and a saved one keeps its own. `renters` is who rents a car, and counts for no other kind.
 * `part_id` is null while its days and people say which part of the trip it is in. `decides` is the open item this
 * plan settles, and is not kept with it. App\Domain\Mail\SaveBookings holds bookings read from an email to the same rules.
 */
class PlanRequest extends SubjectRequest
{
    /** @return array<string, mixed> a saved plan as the form would send it */
    public static function of(Plan $plan, Viewer $viewer): array
    {
        return Arr::only(PlanPresenter::present($plan, $viewer), array_keys((new self)->rules()));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $date = ['date_format:Y-m-d', 'after:1990-01-01', 'before:2100-01-01'];

        return [
            'kind' => ['required', Rule::enum(PlanKind::class)],
            'title' => ['required', 'string', 'max:160'],
            'start_date' => ['required', ...$date],
            'start_time' => ['nullable', 'date_format:H:i'],
            'start_zone' => ['required', 'string', 'max:64', 'timezone'],
            'end_date' => ['nullable', 'required_with:end_time', ...$date],
            'end_time' => ['nullable', 'date_format:H:i'],
            'end_zone' => ['nullable', 'string', 'max:64', 'timezone'],
            'start_place' => ['nullable', 'string', 'max:160'],
            'end_place' => ['nullable', 'string', 'max:160'],
            'provider' => ['nullable', 'string', 'max:80'],
            'confirmation' => ['nullable', 'string', 'max:120'],
            'price_cents' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'currency' => ['nullable', 'required_with:price_cents', 'string', 'regex:/^[A-Z]{3}$/'],
            'notes' => ['nullable', 'string', 'max:4000'],
            'travelers' => ['sometimes', 'array', 'max:'.Travelers::MAX],
            'travelers.*' => ['string', 'ulid'],
            'renters' => ['sometimes', 'array', 'max:'.Travelers::MAX],
            'renters.*' => ['string', 'ulid'],
            'part_id' => ['sometimes', 'nullable', 'string', 'ulid'],
            'decides' => ['sometimes', 'nullable', 'string', 'ulid'],
        ];
    }
}
