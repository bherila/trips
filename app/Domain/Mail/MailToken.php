<?php

namespace App\Domain\Mail;

/** The secret part of a private address on the trips' mail domain: `<prefix><token>@<domain>`. */
final class MailToken
{
    private const ALPHABET = 'abcdefghijklmnopqrstuvwxyz234567';

    /** Five random bits a character. */
    public static function random(int $length): string
    {
        $token = '';
        for ($i = 0; $i < $length; $i++) {
            $token .= self::ALPHABET[random_int(0, 31)];
        }

        return $token;
    }

    /**
     * The tokens among these addresses. Any other address on the provider's account has none.
     *
     * @param  list<string>  $addresses
     * @return list<string>
     */
    public static function in(array $addresses, string $prefix, int $length): array
    {
        $domain = TripAddress::domain();
        if ($domain === null) {
            return [];
        }
        $pattern = '/^'.$prefix.'(['.self::ALPHABET.']{'.$length.'})@'.preg_quote($domain, '/').'$/';
        $tokens = [];
        foreach ($addresses as $address) {
            if (preg_match($pattern, strtolower(trim($address, " \t<>")), $match) === 1) {
                $tokens[$match[1]] = $match[1];
            }
        }

        return array_values($tokens);
    }
}
