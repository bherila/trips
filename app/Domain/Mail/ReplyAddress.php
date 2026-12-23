<?php

namespace App\Domain\Mail;

use App\Models\Membership;

/**
 * Where one person's replies about one trip's comments go. It is only ever sent to that person, and
 * works only for mail from their own address (PostReply). It ends with their membership.
 */
final class ReplyAddress
{
    private const PREFIX = 'reply-';

    /** 130 random bits. */
    private const LENGTH = 26;

    public static function newToken(): string
    {
        return MailToken::random(self::LENGTH);
    }

    /** Null while this site cannot receive mail. */
    public static function of(Membership $membership): ?string
    {
        $domain = TripAddress::domain();

        return $domain === null || in_array(config('trip_mail.brevo.token'), [null, ''], true) || $membership->reply_token === null
            ? null
            : self::PREFIX.$membership->reply_token.'@'.$domain;
    }

    /**
     * @param  list<string>  $addresses
     * @return list<string>
     */
    public static function tokensIn(array $addresses): array
    {
        return MailToken::in($addresses, self::PREFIX, self::LENGTH);
    }
}
