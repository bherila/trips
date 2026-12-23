<?php

namespace App\Domain\Mail;

enum EmailStatus: string
{
    /** From someone who cannot edit the trip: waits for a person who can. */
    case Held = 'held';
    case Reading = 'reading';
    case Done = 'done';
    /** Read, and nothing on the trip changed. */
    case Nothing = 'nothing';
    case Failed = 'failed';
    case Undone = 'undone';
    case Dismissed = 'dismissed';

    /** @return list<self> */
    public static function shown(): array
    {
        return [self::Held, self::Reading, self::Done, self::Nothing, self::Failed];
    }
}
