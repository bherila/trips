<?php

namespace App\Domain\Access;

use App\Models\User;
use BWH\Auth\OAuth\Reconciliation\ReconciliationFailure;
use BWH\Auth\OAuth\Reconciliation\ReconciliationTransport;

/**
 * Whether someone may change the site's own settings: they administer the identity provider. It is
 * asked each time and never stored, and any doubt is a no. It gives no access to anyone's trips.
 */
final readonly class SiteAdmin
{
    public function __construct(private ReconciliationTransport $provider) {}

    public function allows(User $user): bool
    {
        $subject = $user->oauth_subject;
        if (! $user->canLogin() || ! is_string($subject) || $subject === '' || $user->oauth_provider !== config('bherila-auth.oauth_client.provider')) {
            return false;
        }
        try {
            $answer = $this->provider->send('POST', '/api/reconciliation/identity-status', [], ['subject' => $subject], 16_384, 5);
        } catch (ReconciliationFailure) {
            return false;
        }

        return ($answer['contract_version'] ?? null) === 1
            && ($answer['subject'] ?? null) === $subject
            && ($answer['active'] ?? null) === true
            && ($answer['provider_administrator'] ?? null) === true;
    }
}
