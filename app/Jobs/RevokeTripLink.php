<?php

namespace App\Jobs;

use App\Models\User;
use BWH\Auth\OAuth\Invitations\AddressInvitations;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationNotFound;
use BWH\Auth\OAuth\Invitations\ApplicationInviteLinks;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/** Ends a link at the identity provider after its trip was deleted here. */
final class RevokeTripLink implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public function __construct(public readonly int $linkId, public readonly int $creatorId) {}

    public function handle(ApplicationInviteLinks $provider): void
    {
        $owner = User::query()->whereKey($this->creatorId)->first()?->oauth_subject;
        if ($owner === null) {
            return;
        }

        try {
            $provider->revokeLink($owner, $this->linkId);
        } catch (ApplicationInvitationNotFound) {
            // Nobody can use a link the provider does not have.
        } catch (ApplicationInvitationException $failure) {
            $delay = AddressInvitations::retryDelay($failure, $this->attempts());
            if ($delay !== null && $this->attempts() < $this->tries) {
                $this->release($delay);

                return;
            }
            Log::warning('trip links: not revoked', ['link_id' => $this->linkId, 'error' => $failure->error->value]);
        }
    }
}
