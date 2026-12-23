<?php

namespace App\Domain\Mail;

/**
 * Reads one message of the mail provider's webhook. Every value was written by whoever sent it, so
 * types are checked and lengths are cut.
 */
final class BrevoItem
{
    /**
     * Every address it was sent or delivered to.
     *
     * @param  array<mixed>  $item
     * @return list<string>
     */
    public static function recipients(array $item): array
    {
        return [...self::addresses($item, 'Recipients'), ...self::addresses($item, 'To'), ...self::addresses($item, 'Cc')];
    }

    /** @param array<mixed> $item */
    public static function from(array $item): string
    {
        return strtolower(self::addresses($item, 'From')[0] ?? '');
    }

    /**
     * The same for every delivery of one message.
     *
     * @param  array<mixed>  $item
     */
    public static function id(array $item): string
    {
        $uuid = is_array($item['Uuid'] ?? null) ? implode(',', array_filter($item['Uuid'], is_string(...))) : '';

        return hash('sha256', self::text($item, 'MessageId', 998) ?: ($uuid ?: (string) json_encode($item)));
    }

    /**
     * @param  array<mixed>  $item
     * @return list<string>
     */
    public static function addresses(array $item, string $field): array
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
    public static function text(array $item, string $field, int $max): string
    {
        $value = $item[$field] ?? null;

        return is_string($value) ? mb_substr(mb_scrub($value), 0, $max) : '';
    }

    /**
     * The values of one of the message's own headers, in lower case.
     *
     * @param  array<mixed>  $item
     * @return list<string>
     */
    public static function header(array $item, string $name): array
    {
        $found = [];
        foreach (is_array($item['Headers'] ?? null) ? $item['Headers'] : [] as $key => $values) {
            if (is_string($key) && strtolower($key) === $name) {
                foreach (is_array($values) ? array_slice($values, 0, 20) : [$values] as $value) {
                    $found[] = is_string($value) ? strtolower(trim(mb_substr(mb_scrub($value), 0, 998))) : '';
                }
            }
        }

        return $found;
    }
}
