<?php

use BWH\Auth\OAuth\Server\AgentOAuthServer;

return [
    'guard' => 'web',

    // The agent preset: kill switch, CORS for listed origins, S256 PKCE, resource binding
    // and scope ceilings.
    'middleware' => AgentOAuthServer::passportMiddleware(),

    'private_key' => env('PASSPORT_PRIVATE_KEY'),

    'public_key' => env('PASSPORT_PUBLIC_KEY'),

    'connection' => env('PASSPORT_CONNECTION'),
];
