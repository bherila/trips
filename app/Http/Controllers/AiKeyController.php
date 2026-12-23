<?php

namespace App\Http\Controllers;

use App\Domain\Mail\EmailReader;
use App\Http\Requests\AiKeyRequest;
use App\Models\AiKey;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** The signed-in person's settings: their own AI key. It can be replaced or removed, never read back. */
final class AiKeyController extends Controller
{
    public const PROVIDERS = ['anthropic' => 'Claude (Anthropic)', 'gemini' => 'Gemini (Google)', 'meta' => 'Muse (Meta)'];

    public function show(#[CurrentUser] User $user): View
    {
        $provider = AiKey::query()->whereKey($user->id)->value('provider');

        return view('settings', [
            'provider' => $provider === null ? null : (self::PROVIDERS[$provider] ?? $provider),
            'source' => EmailReader::source($user),
            'props' => ['page' => 'settings', 'providers' => self::PROVIDERS],
        ]);
    }

    public function update(AiKeyRequest $request, #[CurrentUser] User $user): JsonResponse
    {
        AiKey::query()->updateOrCreate(['user_id' => $user->id], $request->validated());

        return response()->json(['ok' => true]);
    }

    public function destroy(#[CurrentUser] User $user): Response
    {
        AiKey::query()->whereKey($user->id)->delete();

        return response()->noContent();
    }
}
