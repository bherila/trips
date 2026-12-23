<?php

declare(strict_types=1);

namespace App\Api\V1\Auth;

use App\Models\User;
use BWH\Auth\OAuth\AuthenticationRequirement;
use BWH\Auth\OAuth\Server\ResourceAuthCodeRepository;
use BWH\Auth\OAuth\Session\AuthenticationContext;
use Illuminate\Http\Request;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;

/** Passport reaches this point on explicit consent and when previously granted scopes skip it. */
final class AgentAuthCodeRepository extends ResourceAuthCodeRepository
{
    /** @param list<string> $scopeIdentifiers */
    protected function persistResourceAuthCode(
        AuthCodeEntityInterface $authCodeEntity,
        ?string $resource,
        bool $hasResourceColumn,
        array $scopeIdentifiers,
    ): void {
        $request = request();
        $user = $request->user('web');
        if (! $user instanceof User || (string) $authCodeEntity->getUserIdentifier() !== (string) $user->getAuthIdentifier()
            || ! $this->mayAuthorize($request, $user)) {
            throw OAuthServerException::accessDenied('Sign in again with your password, passkey or linked provider before connecting an application.');
        }

        parent::persistResourceAuthCode($authCodeEntity, $resource, $hasResourceColumn, $scopeIdentifiers);
    }

    private function mayAuthorize(Request $request, User $user): bool
    {
        // auth-laravel binds the sign-in time and assurance to this account and identity namespace.
        $minimum = new AuthenticationRequirement(acrValues: [AuthenticationRequirement::ACR_SINGLE]);
        if (! $request->hasSession() || ! AuthenticationContext::satisfies($request, $user, $minimum)) {
            return false;
        }

        // Accept only combinations the provider issues. A recovery code alone is website-only.
        $context = $request->session()->get(AuthenticationContext::SESSION_KEY);
        $methods = $context['amr'];
        if (! array_is_list($methods) || array_filter($methods, 'is_string') !== $methods) {
            return false;
        }
        sort($methods);

        return match ($context['acr']) {
            AuthenticationRequirement::ACR_SINGLE => in_array($methods, [['pwd'], ['hwk'], ['swk'], ['fed']], true),
            AuthenticationRequirement::ACR_PHISHING_RESISTANT => $methods === ['hwk'] || $methods === ['swk'],
            AuthenticationRequirement::ACR_MFA => $methods === ['otp', 'pwd'] || $methods === ['mfa', 'otp', 'pwd'],
            default => false,
        };
    }
}
