<?php

namespace App\Api\V1\Http;

use App\Api\V1\Mcp\McpHistory;
use App\Api\V1\Mcp\McpServerFactory;
use Bherila\McpLaravelBridge\Http\SdkMiddlewareProfile;
use Bherila\McpLaravelBridge\Http\StreamableHttpResponder;
use Bherila\McpLaravelBridge\Mcp\CredentialSessionNamespace;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class McpController
{
    public function __invoke(Request $request, McpServerFactory $servers, StreamableHttpResponder $responder): Response
    {
        $request->attributes->set('trips.mcp.handled', true);
        $userId = $request->user('api')->id;
        $history = new McpHistory;
        try {
            $response = $responder->run(
                request: $request,
                server: $servers->make($request, $history),
                middleware: SdkMiddlewareProfile::forHardenedLaravelEdge(),
                maxBodyBytes: (int) config('agent_api.mcp_max_body_bytes'),
                // Each protocol session belongs to the token that opened it.
                principal: CredentialSessionNamespace::principal($request),
            );
        } finally {
            $history->finish($userId, isset($response) ? $response->getStatusCode() : 500);
        }

        return $response;
    }
}
