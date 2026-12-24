<?php

namespace App\Jobs;

use App\Mail\SharedWithYouMail;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;

/** Tells someone with an account that a trip was shared with them, if it still is. */
final class EmailAboutSharing implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 600];

    public function __construct(public readonly int $membershipId, public readonly int $inviterId) {}

    public function handle(): void
    {
        $to = Membership::query()->with(['user', 'trip'])->find($this->membershipId);
        $inviter = User::query()->find($this->inviterId);
        if ($to?->user?->canLogin() !== true || $inviter === null) {
            return;
        }

        Mail::to($to->email)->send(new SharedWithYouMail(
            inviter: $inviter->name,
            title: $to->trip->title,
            url: route('trips.show', $to->trip),
            email: $to->email,
        ));
    }
}
