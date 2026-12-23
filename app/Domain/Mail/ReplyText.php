<?php

namespace App\Domain\Mail;

use App\Mail\CommentMail;

/**
 * What a person typed in a reply, as plain text: without the email they answered, a signature or
 * "Sent from my phone". Mail programs mark those in different ways, so this knows the common ones and
 * the line our own email starts with. The result is untrusted text.
 */
final class ReplyText
{
    /** As long as a comment can be (CommentRequest). */
    public const MAX = 4000;

    /** A reply is never this long, and it bounds the patterns below. */
    private const MAX_READ = 200_000;

    /** @param array<mixed> $item */
    public static function fromBrevo(array $item): ?string
    {
        $text = BrevoItem::text($item, 'RawTextBody', self::MAX_READ);

        return self::strip(trim($text) === '' ? self::fromHtml(BrevoItem::text($item, 'RawHtmlBody', self::MAX_READ)) : $text);
    }

    public static function strip(string $body): ?string
    {
        $body = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], mb_scrub(mb_substr($body, 0, self::MAX_READ)));
        $lines = explode("\n", (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $body));

        $kept = [];
        foreach ($lines as $i => $line) {
            $trimmed = trim($line);
            if (str_starts_with($trimmed, '>')) {
                continue;
            }
            if (in_array($trimmed, ['--', '—'], true)
                || str_contains($trimmed, CommentMail::REPLY_ABOVE)
                || preg_match('/^-{2,}\s*(Original Message|Forwarded message)\s*-{2,}$/i', $trimmed) === 1
                || preg_match('/^_{10,}$/', $trimmed) === 1
                || preg_match('/^(Sent from my \w[\w\s]*|Sent from (Outlook|Mail|Yahoo Mail)\b.*|Get Outlook for (iOS|Android).*)$/i', $trimmed) === 1
                || self::startsQuote($lines, $i)
                || self::startsHeaders($lines, $i)) {
                break;
            }
            $kept[] = rtrim($line);
        }
        $text = trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $kept)));

        return $text === '' ? null : mb_substr($text, 0, self::MAX);
    }

    private static function fromHtml(string $html): string
    {
        // The earlier email goes first, where the mail program marked it.
        $html = (string) preg_replace([
            '#<head\b.*?</head>#is',
            '#<(script|style)\b.*?</\1>#is',
            '#<div[^>]*class="[^"]*gmail_quote[^"]*".*$#is',
            '#<blockquote\b.*$#is',
            '#<div[^>]*id="(divRplyFwdMsg|appendonsend)".*$#is',
            '#<hr\b[^>]*>.*$#is',
            '#<br\s*/?>|</(p|div|li|tr|h[1-6])\s*>#i',
        ], ['', '', '', '', '', '', "\n"], $html);

        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * "On <date>, <name> wrote:", which may be wrapped over three lines when the first has the date.
     * In other languages, a line ending in a colon that names the sender's address.
     *
     * @param  list<string>  $lines
     */
    private static function startsQuote(array $lines, int $i): bool
    {
        $joined = '';
        for ($j = $i; $j < min($i + 3, count($lines)); $j++) {
            $line = trim($lines[$j]);
            if ($line === '' || ($j > $i && preg_match('/\b\d{4}\b|\d{1,2}[:.]\d{2}/', $lines[$i]) !== 1)) {
                break;
            }
            $joined = ltrim($joined.' '.$line);
            if (preg_match('/^On\s.+\swrote:$/iu', $joined) === 1 || preg_match('/<\s*[^<>\s]+@[^<>\s]+\s*>.{0,40}:$/u', $joined) === 1) {
                return true;
            }
        }
        $next = trim($lines[$i + 1] ?? 'x');

        return preg_match('/^.{1,120}\swrote:$/iu', trim($lines[$i])) === 1 && ($next === '' || str_starts_with($next, '>'));
    }

    /**
     * Outlook's block of From, Sent, To and Subject lines.
     *
     * @param  list<string>  $lines
     */
    private static function startsHeaders(array $lines, int $i): bool
    {
        $window = implode("\n", array_map(trim(...), array_slice($lines, $i, 5)));

        return preg_match('/^\*?From:\*?\s+\S/i', $window) === 1
            && preg_match('/^\*?(Sent|Date):/im', $window) === 1
            && preg_match('/^\*?(To|Subject):/im', $window) === 1;
    }
}
