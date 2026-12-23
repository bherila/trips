<?php

namespace App\Jobs;

use App\Domain\Access\InvitationStatus;
use App\Models\Membership;
use App\Models\User;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationConflict;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationNotFound;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationRateLimited;
use BWH\Auth\OAuth\Invitations\ApplicationInvitations;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationUnavailable;
use BWH\Auth\OAuth\Invitations\IssuedInvitation;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Asks the identity provider to admit an invited address that has no account here. The provider
 * emails the sign-up link; this application keeps only the invitation's id, never the link.
 *
 * The provider holds one pending invitation for each address, and the address may be waiting on
 * several trips, so every waiting row shares it. Work on one address runs one job at a time
 * (`exclusively`), which RevokeAdmission also takes.
 */
final class AdmitInvitedPerson implements ShouldQueue
{
    use Queueable;

    private const BACKOFF = [60, 300, 900];

    public int $tries = 4;

    public function __construct(public readonly int $membershipId, public readonly int $inviterId) {}

    public function handle(ApplicationInvitations $provider): void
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
            self::exclusively($membership->email, function () use ($provider, $membership, $actor): void {
                $issued = $this->issue($provider, $actor, $membership->email);
                $waiting = Membership::waitingFor($membership->email)->update([
                    'provider_invitation_id' => $issued->id,
                    'invitation_status' => $issued->emailSent ? InvitationStatus::Sent : InvitationStatus::Failed,
                ]);
                // Everyone waiting was removed while the provider answered: nobody would end it later.
                if ($waiting === 0) {
                    $provider->revoke($actor, $issued->id);
                }
            });
        } catch (LockTimeoutException) {
            $this->tryAgain($membership, 'busy', null);
        } catch (ApplicationInvitationUnavailable|ApplicationInvitationRateLimited|ApplicationInvitationConflict $busy) {
            $this->tryAgain($membership, $busy->error->value, $busy->retryAfter);
        } catch (ApplicationInvitationException $refused) {
            $this->failedFor($membership, $refused->error->value);
        } catch (InvalidArgumentException) {
            $this->failedFor($membership, 'invalid_argument');
        }
    }

    /**
     * @param  \Closure(): void  $work
     *
     * @throws LockTimeoutException
     * @throws ApplicationInvitationException
     * @throws InvalidArgumentException when the inviter's id is not one the provider could have issued
     */
    public static function exclusively(string $email, \Closure $work): void
    {
        // The key is a hash so the cache never holds an address. The lock outlives three provider calls.
        Cache::lock('provider-invitation:'.hash('sha256', $email), 120)->block(15, $work);
    }

    /** Sends the address's waiting invitation again if there is one, else creates it. */
    private function issue(ApplicationInvitations $provider, string $actor, string $email): IssuedInvitation
    {
        $id = Membership::waitingFor($email)->max('provider_invitation_id');
        if ($id !== null) {
            try {
                return $provider->resend($actor, (int) $id);
            } catch (ApplicationInvitationNotFound|ApplicationInvitationConflict $gone) {
                // Accepted, revoked or unknown: a new one replaces it. Busy is not gone.
                if ($gone->error === ApplicationInvitationError::ConcurrentInvitation) {
                    throw $gone;
                }
            }
        }

        return $provider->create($actor, $email);
    }

    private function tryAgain(Membership $membership, string $error, ?int $after): void
    {
        if ($this->attempts() >= $this->tries) {
            $this->failedFor($membership, $error);

            return;
        }
        $this->release($after ?? self::BACKOFF[min($this->attempts(), count(self::BACKOFF)) - 1]);
    }

    private function failedFor(Membership $membership, string $error): void
    {
        Membership::query()->whereKey($membership->id)->whereNull('user_id')->update(['invitation_status' => InvitationStatus::Failed]);
        Log::warning('invitations: not sent', ['membership_id' => $membership->id, 'error' => $error]);
    }
}
