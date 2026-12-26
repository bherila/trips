<?php

namespace App\Http\Controllers;

use App\Domain\Access\ConnectedApps;
use App\Domain\Access\SiteAdmin;
use App\Domain\Mail\AiSpend;
use App\Domain\Mail\ReaderKey;
use App\Http\Requests\AiKeyRequest;
use App\Models\AiKey;
use App\Models\RequestHistory;
use App\Models\SharedAiKey;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** The signed-in person's settings. Keys can be replaced or removed, never read back. */
final class AiKeyController extends Controller
{
    public const PROVIDERS = ['anthropic' => 'Claude (Anthropic)', 'gemini' => 'Gemini (Google)', 'meta' => 'Muse (Meta)'];

    public function show(SiteAdmin $admin, ConnectedApps $apps, #[CurrentUser] User $user): View
    {
        $shared = SharedAiKey::current();
        $isAdmin = $admin->allows($user);
        $provider = AiKey::query()->whereKey($user->id)->value('provider');

        return view('settings', [
            'provider' => $provider === null ? null : (self::PROVIDERS[$provider] ?? $provider),
            'source' => ReaderKey::source($user),
            'spentToday' => self::dollars(AiSpend::todayMicros($user)),
            'dailyLimit' => $shared === null ? null : self::dollars($shared->daily_limit_cents * 10_000),
            'connectAddress' => route('api.v1.mcp'),
            'hasHistory' => RequestHistory::query()->where('user_id', $user->id)->exists(),
            'connectedApps' => $apps->names($user),
            'isAdmin' => $isAdmin,
            'sharedProvider' => $isAdmin && $shared !== null ? (self::PROVIDERS[$shared->provider] ?? $shared->provider) : null,
            'spentThisMonth' => $isAdmin ? self::dollars(AiSpend::monthMicros()) : null,
            'props' => [
                'page' => 'settings',
                'providers' => self::PROVIDERS,
                'shared' => $isAdmin && $shared !== null ? $shared->only(['provider', 'daily_limit_cents']) : null,
            ],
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

    private static function dollars(int $micros): string
    {
        return $micros > 0 && $micros < 10_000 ? 'less than $0.01' : '$'.number_format($micros / 1_000_000, 2);
    }
}
