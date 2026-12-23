<?php

namespace App\Domain\Mail;

/** Whose key reads the emails a person forwards or approves. */
enum AiSource: string
{
    case Own = 'own';
    case Shared = 'shared';
    /** The site has a key, and this person has used their share of it today. */
    case LimitReached = 'limit';
    case None = 'none';
}
