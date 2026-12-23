<?php

namespace App\Domain\Mail;

use Bherila\GenAiLaravel\Usage;
use Illuminate\Support\Facades\DB;

/** What the site's own AI key has spent this month (UTC), against its budget. */
final class AiSpend
{
    public static function underBudget(): bool
    {
        $budget = (float) config('trip_mail.ai.monthly_budget_usd', 0);

        return $budget > 0 && (int) DB::table('ai_spend')->where('month', self::month())->value('cost_micros') < (int) round($budget * 1_000_000);
    }

    public static function record(Usage $usage): void
    {
        $micros = (int) ceil($usage->estimatedCostUsd((float) config('trip_mail.ai.price_input', 0), (float) config('trip_mail.ai.price_output', 0)) * 1_000_000);
        DB::table('ai_spend')->insertOrIgnore(['month' => self::month(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ai_spend')->where('month', self::month())->increment('cost_micros', max(0, $micros), ['requests' => DB::raw('requests + 1'), 'updated_at' => now()]);
    }

    private static function month(): string
    {
        return now('UTC')->format('Y-m');
    }
}
