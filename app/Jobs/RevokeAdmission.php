<?php

namespace App\Jobs;

use App\Models\Membership;
use App\Models\User;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationConflict;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationNotFound;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationRateLimited;
use BWH\Auth\OAuth\Invitations\ApplicationInvitations;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationUnavailable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/** Ends an invitation at the identity provider once nothing here still waits for that address. */
final class RevokeAdmission implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public function __construct(
        public readonly string $email,
        public readonly int $invitationId,
        public readonly int $inviterId,
    ) {}

    public function handle(ApplicationInvitations $provider): void
    {
        $actor = User::query()->whereKey($this->inviterId)->first()?->oauth_subject;
        if ($actor === null) {
            return;
        }

        try {
            AdmitInvitedPerson::exclusively($this->email, function () use ($provider, $actor): void {
                if (! Membership::waitingFor($this->email)->exists()) {
                    $provider->revoke($actor, $this->invitationId);
                }
            });
        } catch (ApplicationInvitationNotFound|ApplicationInvitationConflict) {
            // Already over: revoked or accepted. Signing in then opens nothing here.
        } catch (LockTimeoutException|ApplicationInvitationUnavailable|ApplicationInvitationRateLimited) {
            $this->attempts() < $this->tries ? $this->release(300) : Log::warning('invitations: not revoked', ['invitation_id' => $this->invitationId]);
        } catch (ApplicationInvitationException $refused) {
            Log::warning('invitations: revoke refused', ['invitation_id' => $this->invitationId, 'error' => $refused->error->value]);
        }
    }
}
