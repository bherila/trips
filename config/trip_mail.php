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
];
