<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class TripListRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['when' => ['sometimes', 'in:upcoming,past']];
    }
}
