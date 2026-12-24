<?php

namespace App\Jobs;

use App\Domain\Access\InvitationStatus;
use App\Models\Membership;
use App\Models\User;
use BWH\Auth\OAuth\Invitations\AddressInvitations;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Asks the identity provider to admit an invited address that has no account here. The provider
 * emails the sign-up link; this application keeps only the invitation's id, never the link.
 *
 * The provider holds one pending invitation for each address, and the address may be waiting on
 * several trips, so every waiting row shares it. Work on one address runs one job at a time
 * (AddressInvitations), RevokeAdmission's too.
 */
final class AdmitInvitedPerson implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public function __construct(public readonly int $membershipId, public readonly int $inviterId) {}

    public function handle(AddressInvitations $invitations): void
    {
        $membership = Membership::query()->whereKey($this->membershipId)->whereNull('user_id')->first();
        if ($membership === null) {
            return;
        }
        $actor = User::query()->whereKey($this->inviterId)->first()?->oauth_subject;
        if ($actor === null) {
            $this->failedFor($membership, 'inviter_not_bound');

            return;
        }

        try {
            $invitations->exclusively($membership->email, function () use ($invitations, $membership, $actor): void {
                $waiting = Membership::waitingFor($membership->email);
                $issued = $invitations->send($actor, $membership->email, $waiting->clone()->max('provider_invitation_id'));
                $updated = $waiting->update([
                    'provider_invitation_id' => $issued->id,
                    'invitation_status' => $issued->emailSent ? InvitationStatus::Sent : InvitationStatus::Failed,
                ]);
                // Everyone waiting was removed while the provider answered: nobody would end it later.
                if ($updated === 0) {
                    $invitations->revoke($actor, $issued->id);
                }
            });
        } catch (LockTimeoutException|ApplicationInvitationException $failure) {
            $delay = AddressInvitations::retryDelay($failure, $this->attempts());
            if ($delay !== null && $this->attempts() < $this->tries) {
                $this->release($delay);

                return;
            }
            $this->failedFor($membership, $failure instanceof ApplicationInvitationException ? $failure->error->value : 'busy');
        } catch (InvalidArgumentException) {
            $this->failedFor($membership, 'invalid_argument');
        }
    }

    private function failedFor(Membership $membership, string $error): void
    {
        Membership::query()->whereKey($membership->id)->whereNull('user_id')->update(['invitation_status' => InvitationStatus::Failed]);
        Log::warning('invitations: not sent', ['membership_id' => $membership->id, 'error' => $error]);
    }
}
