<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class AiKeyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'provider' => ['required', 'in:anthropic,gemini,meta'],
            'key' => ['required', 'string', 'min:20', 'max:400', 'regex:/^[\x21-\x7E]+$/'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['key.regex' => 'That does not look like an API key.', 'key.min' => 'That does not look like an API key.'];
    }
}
