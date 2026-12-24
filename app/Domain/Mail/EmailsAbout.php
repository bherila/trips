<?php

namespace App\Domain\Mail;

use App\Models\Membership;
use Illuminate\Support\Facades\URL;

/** The emails a person can turn off for a trip, on its page or with a link in each. The value is in both addresses. */
enum EmailsAbout: string
{
    case Comments = 'comment-emails';
    case Rides = 'ride-emails';

    /** Where a membership keeps the choice. */
    public function column(): string
    {
        return match ($this) {
            self::Comments => 'comment_emails',
            self::Rides => 'ride_emails',
        };
    }

    public function words(): string
    {
        return match ($this) {
            self::Comments => 'comments',
            self::Rides => 'your rides',
        };
    }

    /** Signed for this person and trip. It works without signing in, and can only turn these emails off. */
    public function stopUrl(Membership $membership): string
    {
        return url(URL::signedRoute($this->value.'.stop', ['member' => $membership->id], absolute: false));
    }

    /** @return array<string, string> */
    public function headers(Membership $membership): array
    {
        return [
            // So that out-of-office replies are not sent back.
            'Auto-Submitted' => 'auto-generated',
            'X-Auto-Response-Suppress' => 'All',
            'List-Unsubscribe' => '<'.$this->stopUrl($membership).'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ];
    }
}
