<?php

use App\Csp\AppPreset;
use Spatie\Csp\Presets\Basic;
use Spatie\Csp\Presets\CloudflareWebAnalytics;

/*
 * Only the keys this application overrides; the rest come from the package's
 * config/csp.php (vendor/spatie/laravel-csp/config/csp.php), which Laravel merges in.
 */
return [
    'enabled' => env('CSP_ENABLED', true),

    /*
     * Enforced presets. Each is a class implementing Spatie\Csp\Preset. Add one of the
     * package's presets (Spatie\Csp\Presets\*) or a class of your own for each third
     * party the pages load from; try a new one under `report_only_presets` first.
     */
    'presets' => [
        Basic::class,
        CloudflareWebAnalytics::class,
        AppPreset::class,
    ],

    'report_only_presets' => [
        //
    ],
];
