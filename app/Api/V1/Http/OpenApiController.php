<?php

namespace App\Api\V1\Http;

use App\Api\V1\Scopes;
use Bherila\McpLaravelBridge\Capabilities\OperationRegistry;
use Bherila\McpLaravelBridge\OpenApi\OpenApiDocumentBuilder;
use Bherila\McpLaravelBridge\OpenApi\OpenApiSettings;
use Illuminate\Http\JsonResponse;

/** GET /api/openapi.json: the REST API, described from the operation registry. It holds no data. */
final class OpenApiController
{
    public static function builder(OperationRegistry $registry): OpenApiDocumentBuilder
    {
        return new OpenApiDocumentBuilder($registry, new OpenApiSettings(
            title: 'Trips API',
            version: '1',
            serverUrl: (string) config('bherila-auth.oauth_server.resources.rest.uri'),
            authorizationUrl: config('bherila-auth.oauth_server.authorization_endpoint'),
            tokenUrl: config('bherila-auth.oauth_server.token_endpoint'),
            scopes: Scopes::descriptions(),
            apiTokens: false,
            connectionScopes: [Scopes::MCP_USE],
        ));
    }

    public function __invoke(OperationRegistry $registry): JsonResponse
    {
        return new JsonResponse(self::builder($registry)->full(), 200, ['Cache-Control' => 'public, max-age=300'], JSON_UNESCAPED_SLASHES);
    }
}
