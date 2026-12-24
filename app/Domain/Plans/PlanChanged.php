<?php

namespace App\Domain\Plans;

use App\Models\Plan;
use RuntimeException;

/** Someone else changed the plan after this person last saw it. Nothing was saved. */
final class PlanChanged extends RuntimeException
{
    public function __construct(public readonly Plan $plan)
    {
        parent::__construct('Someone else changed this plan.');
    }
}
