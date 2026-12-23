<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class AiKeyRequest extends FormRequest
{
    public const PROVIDER = ['required', 'in:anthropic,gemini,meta'];

    public const KEY = ['string', 'min:20', 'max:400', 'regex:/^[\x21-\x7E]+$/'];

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'provider' => self::PROVIDER,
            'key' => ['required', ...self::KEY],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['key.regex' => 'That does not look like an API key.', 'key.min' => 'That does not look like an API key.'];
    }
}
