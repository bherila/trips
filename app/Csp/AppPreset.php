<?php

namespace App\Csp;

use Spatie\Csp\Directive;
use Spatie\Csp\Keyword;
use Spatie\Csp\Policy;
use Spatie\Csp\Preset;

/**
 * Directives this application adds on top of laravel-csp's Basic preset.
 *
 * Basic already restricts every fetch directive to 'self' and puts a per-request nonce
 * on script-src and style-src. An inline <script> or <style> therefore runs only when it
 * carries `@cspNonce`; Vite's tags get the same nonce from AppServiceProvider.
 */
class AppPreset implements Preset
{
    public function configure(Policy $policy): void
    {
        $policy
            ->add(Directive::FRAME_ANCESTORS, Keyword::NONE);
    }
}
