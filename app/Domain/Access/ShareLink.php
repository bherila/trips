<?php

namespace App\Domain\Access;

use App\Domain\Mail\MailToken;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The one address of a trip that shows it to anyone, without signing in (docs/SHARING.md). Whoever has it
 * can look but not change anything, and sees no private details (Viewer::byLink). Everyone who can open
 * the trip can make it, pass it on and turn it off.
 */
final class ShareLink
{
    /** 160 random bits. */
    private const LENGTH = 32;

    public const PATTERN = '[a-z2-7]{32}';

    /** Null when nobody has made one. */
    public static function url(User $actor, Trip $trip): ?string
    {
        Viewer::of($actor, $trip)->mustSee();

        return self::address($trip);
    }

    /** The trip's link, or a first one: two people who ask at once get the same. */
    public static function make(User $actor, Trip $trip): string
    {
        Viewer::of($actor, $trip)->mustSee();

        return DB::transaction(function () use ($trip): string {
            $current = Trip::query()->whereKey($trip->id)->lockForUpdate()->sole();
            if ($current->share_token === null) {
                $token = MailToken::random(self::LENGTH);
                $current->forceFill(['share_token' => $token, 'share_hash' => self::hash($token)])->save();
            }

            return (string) self::address($current);
        });
    }

    /** It stops working at once. The next one is another address. */
    public static function stop(User $actor, Trip $trip): void
    {
        Viewer::of($actor, $trip)->mustSee();
        $trip->forceFill(['share_token' => null, 'share_hash' => null])->save();
    }

    public static function find(string $token): ?Trip
    {
        return Trip::query()->where('share_hash', self::hash($token))->first();
    }

    /** For whoever may already have it. */
    public static function address(Trip $trip): ?string
    {
        return $trip->share_token === null ? null : route('shared', ['token' => $trip->share_token]);
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
