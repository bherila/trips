<?php

namespace App\Http\Requests;

use App\Domain\Plans\PlanKind;
use App\Models\MergedTrip;
use Illuminate\Validation\Rule;

/** The whole plan, on create and on update. What the person may change is decided in the action. */
final class PlanRequest extends SubjectRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::fields() + [
            'travelers' => ['sometimes', 'array', 'max:'.MergedTrip::MAX_TRIPS],
            'travelers.*' => ['string', 'ulid'],
        ];
    }

    /**
     * The plan itself. Bookings read from an email are held to the same rules.
     *
     * @return array<string, mixed>
     */
    public static function fields(): array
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
        ];
    }
}
