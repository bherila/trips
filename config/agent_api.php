<?php

/*
| The connection for AI apps (docs/AI_CONNECTION.md): REST at /api/v1, OpenAPI at /api/openapi.json and
| MCP at /api/v1/mcp. The operations are declared in App\Api\V1\Operations.
*/
return [
    'mcp_max_body_bytes' => 262_144,

    // A long trip with its comments, sent twice (as text and as data).
    'mcp_max_response_bytes' => 4_194_304,

    'mcp_session_ttl_seconds' => 1_800,

    // Browser origins allowed to call /api/v1/mcp, comma-separated. Apps that are not web pages send none.
    'mcp_allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('MCP_ALLOWED_ORIGINS', ''))))),
];
