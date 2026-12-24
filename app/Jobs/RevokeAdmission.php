<?php

namespace App\Jobs;

use App\Models\Membership;
use App\Models\User;
use BWH\Auth\OAuth\Invitations\AddressInvitations;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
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

    public function handle(AddressInvitations $invitations): void
    {
        $actor = User::query()->whereKey($this->inviterId)->first()?->oauth_subject;
        if ($actor === null) {
            return;
        }

        try {
            // One already accepted or gone needs nothing: signing in then opens nothing here.
            $invitations->exclusively($this->email, function () use ($invitations, $actor): void {
                if (! Membership::waitingFor($this->email)->exists()) {
                    $invitations->revoke($actor, $this->invitationId);
                }
            });
        } catch (LockTimeoutException|ApplicationInvitationException $failure) {
            $delay = AddressInvitations::retryDelay($failure, $this->attempts());
            if ($delay !== null && $this->attempts() < $this->tries) {
                $this->release($delay);

                return;
            }
            Log::warning('invitations: not revoked', ['invitation_id' => $this->invitationId,
                'error' => $failure instanceof ApplicationInvitationException ? $failure->error->value : 'busy']);
        }
    }
}
