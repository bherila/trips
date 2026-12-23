<?php

namespace App\Domain\Mail;

use App\Models\SharedAiKey;
use App\Models\User;
use Bherila\GenAiLaravel\Contracts\GenAiClient;
use Bherila\GenAiLaravel\PricingBook;
use Bherila\GenAiLaravel\Usage;
use Illuminate\Support\Facades\DB;

/** What each person has spent with the site's AI key, by day (UTC). Their own key is not counted. */
final class AiSpend
{
    /** Checked before each email, so the emails being read at that moment can pass the limit. */
    public static function hasAllowance(User $user, SharedAiKey $key): bool
    {
        return self::todayMicros($user) < $key->daily_limit_cents * 10_000;
    }

    public static function todayMicros(User $user): int
    {
        return (int) DB::table('ai_spend')->where('user_id', $user->id)->where('day', now('UTC')->format('Y-m-d'))->value('cost_micros');
    }

    public static function monthMicros(): int
    {
        return (int) DB::table('ai_spend')->where('day', '>=', now('UTC')->startOfMonth()->format('Y-m-d'))->sum('cost_micros');
    }

    /** A limit means nothing without a price, so a model without one is not used with the site's key. */
    public static function knowsPrice(string $provider): bool
    {
        return PricingBook::fromConfig()->priceFor($provider, (string) config("genai.providers.{$provider}.model")) !== null;
    }

    public static function record(User $user, GenAiClient $client, Usage $usage): void
    {
        $dollars = PricingBook::fromConfig()->estimateCost($usage, $client->provider(), $client->model()) ?? 0;
        $row = ['user_id' => $user->id, 'day' => now('UTC')->format('Y-m-d')];
        DB::table('ai_spend')->insertOrIgnore($row);
        DB::table('ai_spend')->where($row)->increment('cost_micros', (int) ceil($dollars * 1_000_000));
    }
}
