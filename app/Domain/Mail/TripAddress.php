<?php

namespace App\Domain\Mail;

use App\Models\Trip;

/** The private address a trip's confirmations are forwarded to. Only people who can edit it see it. */
final class TripAddress
{
    private const PREFIX = 'trip-';

    private const LENGTH = 12;

    public static function newToken(): string
    {
        return MailToken::random(self::LENGTH);
    }

    public static function domain(): ?string
    {
        $domain = config('trip_mail.domain');

        return is_string($domain) && trim($domain) !== '' ? strtolower(trim($domain)) : null;
    }

    public static function of(Trip $trip): ?string
    {
        return self::domain() === null || $trip->mail_token === null ? null : self::PREFIX.$trip->mail_token.'@'.self::domain();
    }

    /**
     * The tokens among these addresses. Mail for anything else on the provider's account has none.
     *
     * @param  list<string>  $addresses
     * @return list<string>
     */
    public static function tokensIn(array $addresses): array
    {
        return MailToken::in($addresses, self::PREFIX, self::LENGTH);
    }
}
