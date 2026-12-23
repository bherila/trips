<?php

namespace App\Domain\Mail;

/**
 * One message from the mail provider's webhook. Every value was written by whoever sent it, so
 * nothing here is trusted: types are checked, lengths are cut, and unknown fields are ignored.
 *
 * @phpstan-type Attachment array{name: string, token: string}
 */
final readonly class IncomingEmail
{
    public const MAX_TEXT = 60_000;

    private const MAX_ATTACHMENTS = 3;

    private const MAX_ATTACHMENT_BYTES = 8 * 1024 * 1024;

    /**
     * @param  list<string>  $tokens  the trips it was sent to
     * @param  list<Attachment>  $attachments  PDFs, fetched only when the email is read
     */
    private function __construct(
        public string $id,
        public array $tokens,
        public string $from,
        public string $subject,
        public string $sentAt,
        public string $text,
        public array $attachments,
    ) {}

    /**
     * Null when it is not for a trip: the provider's account may serve other applications.
     *
     * @param  array<mixed>  $item
     */
    public static function fromBrevo(array $item): ?self
    {
        $tokens = TripAddress::tokensIn([...self::addresses($item, 'Recipients'), ...self::addresses($item, 'To'), ...self::addresses($item, 'Cc')]);
        if ($tokens === []) {
            return null;
        }
        $uuid = is_array($item['Uuid'] ?? null) ? implode(',', array_filter($item['Uuid'], is_string(...))) : '';
        $id = self::text($item, 'MessageId', 998) ?: ($uuid ?: (string) json_encode($item));
        $subject = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', self::text($item, 'Subject', 255)));

        return new self(
            id: hash('sha256', $id),
            tokens: $tokens,
            from: strtolower(self::addresses($item, 'From')[0] ?? ''),
            subject: $subject === '' ? 'No subject' : $subject,
            sentAt: self::text($item, 'SentAtDate', 100),
            // Not ExtractedMarkdownMessage: it leaves out the quoted part, which here is the confirmation.
            text: self::body(self::text($item, 'RawTextBody', 500_000), self::text($item, 'RawHtmlBody', 2_000_000)),
            attachments: self::attachments($item),
        );
    }

    /** Whichever says more: some confirmations have a text part that only says to open the HTML one. */
    private static function body(string $text, string $html): string
    {
        $html = (string) preg_replace(['#<(style|script|head|title)\b.*?</\1\s*>#is', '#<!--.*?-->#s', '#<(br|/p|/div|/tr|/li|/h[1-6])\b[^>]*>#i', '#</t[dh]\s*>#i'], [' ', ' ', "\n", ' | '], $html);
        $html = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $best = '';
        foreach ([$text, $html] as $candidate) {
            $candidate = mb_scrub(str_replace(["\r", "\0"], ["\n", ''], $candidate));
            $candidate = trim((string) preg_replace(['/[^\S\n]+/u', '/ *\n\s*/u'], [' ', "\n"], $candidate));
            if (mb_strlen($candidate) > mb_strlen($best)) {
                $best = $candidate;
            }
        }

        return mb_substr($best, 0, self::MAX_TEXT);
    }

    /**
     * @param  array<mixed>  $item
     * @return list<Attachment>
     */
    private static function attachments(array $item): array
    {
        $found = [];
        foreach (is_array($item['Attachments'] ?? null) ? $item['Attachments'] : [] as $file) {
            if (! is_array($file) || count($found) >= self::MAX_ATTACHMENTS) {
                continue;
            }
            $name = self::text($file, 'Name', 200);
            $token = self::text($file, 'DownloadToken', 4000);
            $pdf = str_starts_with(strtolower(self::text($file, 'ContentType', 200)), 'application/pdf') || str_ends_with(strtolower($name), '.pdf');
            $bytes = $file['ContentLength'] ?? 0;
            if ($pdf && $token !== '' && is_numeric($bytes) && (int) $bytes <= self::MAX_ATTACHMENT_BYTES) {
                $found[] = ['name' => $name === '' ? 'attachment.pdf' : $name, 'token' => $token];
            }
        }

        return $found;
    }

    /**
     * @param  array<mixed>  $item
     * @return list<string>
     */
    private static function addresses(array $item, string $field): array
    {
        $value = $item[$field] ?? [];
        $value = is_array($value) && array_is_list($value) ? array_slice($value, 0, 100) : [$value];
        $found = [];
        foreach ($value as $entry) {
            $address = is_array($entry) ? ($entry['Address'] ?? null) : $entry;
            if (is_string($address) && trim($address) !== '') {
                $found[] = mb_substr(mb_scrub(trim($address)), 0, 320);
            }
        }

        return $found;
    }

    /** @param array<mixed> $item */
    private static function text(array $item, string $field, int $max): string
    {
        $value = $item[$field] ?? null;

        return is_string($value) ? mb_substr(mb_scrub($value), 0, $max) : '';
    }
}
