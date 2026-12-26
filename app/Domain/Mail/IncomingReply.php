<?php

namespace App\Domain\Mail;

/** A reply to an email about a comment, from the mail provider's webhook. Nothing here is trusted. */
final readonly class IncomingReply
{
    /** @param list<string> $tokens whose reply addresses it was sent to */
    private function __construct(
        public string $id,
        public array $tokens,
        public string $from,
        public string $text,
        public string $subject,
        public string $sentAt,
    ) {}

    /**
     * Null when there is nothing to post. An email also sent to a trip's own address is a confirmation
     * (IncomingEmail): its text may hold numbers that not everyone on the trip may see.
     *
     * @param  array<mixed>  $item
     */
    public static function fromBrevo(array $item): ?self
    {
        $recipients = BrevoItem::recipients($item);
        $tokens = ReplyAddress::tokensIn($recipients);
        if ($tokens === [] || TripAddress::tokensIn($recipients) !== [] || self::isAutomatic($item)) {
            return null;
        }
        $text = ReplyText::fromBrevo($item);

        return $text === null ? null : new self(
            BrevoItem::id($item), $tokens, BrevoItem::from($item), $text,
            BrevoItem::text($item, 'Subject', 255), BrevoItem::text($item, 'SentAtDate', 100),
        );
    }

    /**
     * An out-of-office answer, a bounce or a delivery report, not something a person typed.
     * `Precedence: bulk` alone does not count: some mail servers add it to everything.
     *
     * @param  array<mixed>  $item
     */
    private static function isAutomatic(array $item): bool
    {
        $any = fn (string $name, callable $test): bool => array_any(BrevoItem::header($item, $name), $test);

        return $any('auto-submitted', fn (string $v): bool => preg_match('/^no\b/', $v) !== 1)
            || $any('x-autoreply', fn (): bool => true)
            || $any('x-autorespond', fn (): bool => true)
            || $any('x-auto-reply', fn (): bool => true)
            || $any('precedence', fn (string $v): bool => in_array($v, ['auto_reply', 'junk'], true))
            || $any('return-path', fn (string $v): bool => $v === '' || $v === '<>')
            || $any('content-type', fn (string $v): bool => str_starts_with($v, 'multipart/report'))
            || preg_match('/^(mailer-daemon|postmaster)@/', BrevoItem::from($item)) === 1;
    }
}
