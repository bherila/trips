<?php

/*
| Forwarding a confirmation email to a trip (docs/MAIL.md, "Forwarding confirmations").
*/

return [
    // The domain of the trips' addresses. Unset: the feature is off and nothing mentions it.
    'domain' => env('TRIP_MAIL_DOMAIN'),

    'brevo' => [
        // The webhook's shared secret. Unset, POST /api/inbound-mail/brevo answers 404.
        'token' => env('TRIP_MAIL_BREVO_TOKEN'),
        'max_request_bytes' => (int) env('TRIP_MAIL_MAX_REQUEST_BYTES', 8 * 1024 * 1024),
    ],

    'ai' => [
        // The model for each provider a person can bring a key for.
        'models' => [
            'anthropic' => env('TRIP_MAIL_ANTHROPIC_MODEL', 'claude-haiku-5-5'),
            'gemini' => env('TRIP_MAIL_GEMINI_MODEL', 'gemini-3.6-flash'),
            'meta' => env('TRIP_MAIL_META_MODEL', 'muse-spark-1.3'),
        ],

        // Optional: a key for people who have not added their own, up to a monthly budget in US dollars.
        'provider' => env('TRIP_MAIL_AI_PROVIDER', 'anthropic'),
        'key' => env('TRIP_MAIL_AI_KEY'),
        'monthly_budget_usd' => (float) env('TRIP_MAIL_AI_MONTHLY_BUDGET_USD', 5),
        // Dollars per million tokens for that key's model. Defaults: Claude Haiku 5.5.
        'price_input' => (float) env('TRIP_MAIL_AI_PRICE_INPUT', 0.10),
        'price_output' => (float) env('TRIP_MAIL_AI_PRICE_OUTPUT', 0.50),
    ],
];
