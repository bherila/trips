<?php

namespace App\Domain\Trips;

use App\Domain\Mail\MailToken;
use App\Models\Membership;

/**
 * The private address of one person's plans on one trip, for a calendar app. Whoever has it can read
 * them without signing in, so it leaves out private details (CalendarFeed). It ends with the
 * membership, or when they turn it off.
 */
final class CalendarLink
{
    /** 160 random bits. */
    private const LENGTH = 32;

    public const PATTERN = '[a-z2-7]{32}';

    /** Null when they have not asked for one. */
    public static function url(Membership $membership): ?string
    {
        return $membership->calendar_token === null ? null : route('calendar', ['token' => $membership->calendar_token]);
    }

    /** A new one. The old one stops working. */
    public static function make(Membership $membership): void
    {
        $token = MailToken::random(self::LENGTH);
        $membership->forceFill(['calendar_token' => $token, 'calendar_hash' => self::hash($token)])->save();
    }

    public static function stop(Membership $membership): void
    {
        $membership->forceFill(['calendar_token' => null, 'calendar_hash' => null])->save();
    }

    public static function find(string $token): ?Membership
    {
        $membership = Membership::query()->with(['user', 'trip'])->where('calendar_hash', self::hash($token))->first();

        return $membership?->user?->canLogin() === true ? $membership : null;
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
