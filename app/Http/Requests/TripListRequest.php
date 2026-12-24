<?php

namespace App\Http\Requests;

use App\Domain\Trips\TripStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class TripListRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['when' => ['sometimes', 'string', Rule::enum(TripStatus::class)]];
    }
}
