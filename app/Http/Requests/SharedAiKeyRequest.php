<?php

namespace App\Http\Requests;

use App\Domain\Access\SiteAdmin;
use App\Domain\Mail\AiSpend;
use App\Models\SharedAiKey;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/** The site's AI key and what each person may spend with it. Without a key, the saved one stays. */
final class SharedAiKeyRequest extends FormRequest
{
    public function authorize(SiteAdmin $admin): bool
    {
        $user = $this->user();

        return $user instanceof User && $admin->allows($user);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $saved = SharedAiKey::current()?->provider;

        return [
            'provider' => [...AiKeyRequest::PROVIDER, function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ! AiSpend::knowsPrice($value)) {
                    $fail('This site has no price for that service, so it could not keep to a limit.');
                }
            }],
            'key' => [$saved !== null && $saved === $this->input('provider') ? 'nullable' : 'required', ...AiKeyRequest::KEY],
            'daily_limit_cents' => ['required', 'integer', 'min:1', 'max:10000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return (new AiKeyRequest)->messages() + [
            'daily_limit_cents.required' => 'Enter an amount.',
            'daily_limit_cents.min' => 'Enter at least $0.01.',
            'daily_limit_cents.max' => 'Enter at most $100.',
        ];
    }
}
