<?php

namespace App\Http\Controllers;

use App\Domain\Access\Role;
use App\Domain\Access\TripLinks;
use App\Http\Requests\TripLinkRequest;
use App\Models\Trip;
use App\Models\TripLink;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** Links an owner shares themselves. MemberController's `index` lists them. */
final class TripLinkController extends Controller
{
    public function __construct(private readonly TripLinks $links) {}

    public function store(TripLinkRequest $request, Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        $data = $request->validated();
        $link = $this->links->make($user, $trip, Role::from($data['role']), ['id' => $data['traveler_id'] ?? null, 'name' => $data['traveler_name'] ?? null]);

        return response()->json(['link' => self::present($link)], 201)->header('Cache-Control', 'no-store');
    }

    public function destroy(TripLink $link, #[CurrentUser] User $user): Response
    {
        $this->links->cancel($user, $link);

        return response()->noContent();
    }

    /**
     * For the owner only: whoever has the address can join.
     *
     * @return array{id: int, url: string|null, name: string|null, role: string, used: bool, expires_at: string}
     */
    public static function present(TripLink $link): array
    {
        return [
            'id' => $link->id,
            'url' => $link->code === null ? null : route('join', ['code' => $link->code]),
            'name' => $link->traveler?->name,
            'role' => $link->role->value,
            'used' => $link->inviteLinkStatus() === 'used',
            'expires_at' => $link->expires_at->toIso8601String(),
        ];
    }
}
