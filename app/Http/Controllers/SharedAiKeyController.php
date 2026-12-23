<?php

namespace App\Http\Controllers;

use App\Domain\Access\SiteAdmin;
use App\Http\Requests\SharedAiKeyRequest;
use App\Models\SharedAiKey;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** The AI key for everyone, which only an administrator changes (SharedAiKeyRequest checks on save). */
final class SharedAiKeyController extends Controller
{
    public function update(SharedAiKeyRequest $request): JsonResponse
    {
        $input = array_filter($request->validated(), fn (mixed $value): bool => $value !== null);
        SharedAiKey::query()->updateOrCreate(['id' => SharedAiKey::ID], $input);

        return response()->json(['ok' => true]);
    }

    public function destroy(SiteAdmin $admin, #[CurrentUser] User $user): Response
    {
        abort_unless($admin->allows($user), 403);
        SharedAiKey::query()->whereKey(SharedAiKey::ID)->delete();

        return response()->noContent();
    }
}
