<?php

namespace App\Api\V1\Mcp;

use App\Api\V1\Auth\Caller;
use App\Api\V1\Auth\CurrentCaller;
use Bherila\McpLaravelBridge\Capabilities\Operation;
use Bherila\McpLaravelBridge\Http\InternalAgentApiTransport;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use LogicException;

/**
 * Runs a tool through its own REST route, inside the MCP request, so a tool can do exactly what its
 * route does: the same scopes, validation, access and limits.
 */
final class RunOperation
{
    public function __construct(
        private readonly Router $router,
        private readonly ExceptionHandler $exceptions,
        private readonly Application $application,
        private readonly CurrentCaller $current,
    ) {}

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{status: int, json: array<string, mixed>|null}
     */
    public function handle(Request $outer, Caller $caller, Operation $operation, array $arguments): array
    {
        $rest = $operation->rest ?? throw new LogicException("Operation [{$operation->id}] has no route.");
        $path = $rest->path;
        foreach ($rest->pathParameters as $name) {
            $value = $arguments[$name] ?? null;
            if (! is_string($value) || $value === '') {
                return ['status' => 422, 'json' => ['message' => "The {$name} argument is required."]];
            }
            $path = str_replace('{'.$name.'}', rawurlencode($value), $path);
            unset($arguments[$name]);
        }

        $noBody = in_array($rest->method, ['GET', 'DELETE'], true);
        $transport = new InternalAgentApiTransport($this->router, $this->exceptions, $outer, $this->application);
        $response = $this->current->as($caller, fn () => $transport->send(
            $rest->method,
            ltrim($path, '/'),
            query: $noBody ? array_filter($arguments, is_scalar(...)) : [],
            json: $noBody ? null : $arguments,
        ));

        return ['status' => $response->status, 'json' => $response->json];
    }
}
