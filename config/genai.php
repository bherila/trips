<?php

/*
| bherila/genai-laravel. There is no key here on purpose: each person saves their own in Settings,
| an administrator may save one for everyone else, and App\Domain\Mail\ReaderKey picks between them.
|
| Someone may be waiting for the answer, so the timeouts are shorter than the package's.
*/

return [
    'providers' => [
        'anthropic' => ['model' => env('ANTHROPIC_MODEL', 'claude-haiku-5-5'), 'max_tokens' => 16_000, 'timeout' => 50],
        'gemini' => ['model' => env('GEMINI_MODEL', 'gemini-3.6-flash'), 'timeout' => 50],
        'meta' => ['model' => env('META_MODEL', 'muse-spark-1.3'), 'timeout' => 50],
    ],

    /*
    | US dollars per million tokens, for the daily limit on the key for everyone. A model without a
    | price here is not used with that key. When unsure, too high is the safe side.
    */
    'pricing' => [
        'anthropic' => ['claude-haiku-5-5' => ['input' => 0.10, 'output' => 0.50, 'long_prompt' => ['above_tokens' => 100_000, 'input' => 0.50, 'output' => 2.50]]],
        'gemini' => ['gemini-3.6-flash' => ['input' => 1.50, 'output' => 7.50]], // from 2027-01-01; half that before
        'meta' => ['muse-spark-1.3' => ['input' => 1.25, 'output' => 4.25]],
    ],
];
