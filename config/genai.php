<?php

/*
| bherila/genai-laravel. There is no key here on purpose: each person saves their own in Settings
| (App\Models\AiKey), and App\Domain\Mail\EmailReader passes it with the request.
|
| Someone may be waiting for the answer, so the timeouts are shorter than the package's.
*/

return [
    'providers' => [
        'anthropic' => ['model' => env('ANTHROPIC_MODEL', 'claude-haiku-5-5'), 'max_tokens' => 16_000, 'timeout' => 50],
        'gemini' => ['model' => env('GEMINI_MODEL', 'gemini-3.6-flash'), 'timeout' => 50],
        'meta' => ['model' => env('META_MODEL', 'muse-spark-1.3'), 'timeout' => 50],
    ],
];
