<?php

namespace App\Domain\Plans;

use App\Models\Plan;
use App\Models\Traveler;

/**
 * What a plan says, as one short value: the same until someone changes a field of the form. Someone
 * who changed a plan sends the version they saw, so a change made meanwhile is never overwritten
 * unseen (docs/OFFLINE.md). It covers the confirmation number and price, so only people who may
 * change the plan get it.
 */
final class PlanVersion
{
    public static function of(Plan $plan): string
    {
        $says = array_map(fn (string $field): mixed => $plan->getAttribute($field), [
            'title', 'start_has_time', 'start_zone', 'end_has_time', 'end_zone', 'start_place', 'end_place',
            'provider', 'confirmation', 'price_cents', 'currency', 'notes',
        ]);
        $travelers = $plan->travelers->map(fn (Traveler $traveler): string => $traveler->id)->sort()->values()->all();

        // Left out when there are none, so that plans from before these fields keep their version.
        $renters = $plan->renters ?? [];

        return substr(hash('sha256', json_encode([
            $plan->kind->value, $plan->starts_local->format('Y-m-d H:i'), $plan->ends_local?->format('Y-m-d H:i'), ...$says, $travelers, ...($renters === [] ? [] : [$renters]), ...($plan->part_id === null ? [] : [['part' => $plan->part_id]]),
        ], JSON_THROW_ON_ERROR)), 0, 32);
    }
}
