<?php

namespace App\Domain\Access;

use App\Models\User;
use BWH\Auth\OAuth\Credentials\OAuthCredentialOwners;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

/** The AI apps a person has let act for them (docs/AI_CONNECTION.md). */
final class ConnectedApps
{
    public function __construct(private readonly OAuthCredentialOwners $credentials) {}

    /** @return list<string> the names the apps gave themselves, for those that can still act */
    public function names(User $user): array
    {
        $live = fn (Builder $query): Builder => $query->where('revoked', false)->where('expires_at', '>', now());
        $names = [];
        foreach (Passport::token()->newQuery()->with('client')->where('user_id', $user->id)->where('revoked', false)
            ->where(fn (Builder $query): Builder => $query->where('expires_at', '>', now())->orWhereHas('refreshToken', $live))
            ->get() as $token) {
            $names[] = Str::limit((string) $token->client?->name, 60);
        }
        $names = array_unique($names);
        sort($names);

        return $names;
    }

    public function disconnect(User $user): void
    {
        $this->credentials->revokeAll($user);
    }
}
