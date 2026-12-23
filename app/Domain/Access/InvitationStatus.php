<?php

namespace App\Domain\Access;

/** How the identity provider's email to someone without an account went. */
enum InvitationStatus: string
{
    case Sending = 'sending';
    case Sent = 'sent';
    case Failed = 'failed';
}
