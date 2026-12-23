<?php

namespace App\Mail;

/** Text someone typed, for a mail header: no line break or control character, so it cannot start another. */
final class OneLine
{
    public static function of(string $text): string
    {
        return trim((string) preg_replace('/[\s\p{Cc}\x{2028}\x{2029}]+/u', ' ', mb_scrub($text)));
    }
}
