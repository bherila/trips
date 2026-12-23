<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A delivery from the mail provider. VerifyInboundMailToken has authenticated it. One odd item must
 * not lose the others, so App\Domain\Mail\IncomingEmail checks each item's fields instead.
 */
final class InboundMailRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'max:50'],
            'items.*' => ['array', 'max:100'],
        ];
    }
}
