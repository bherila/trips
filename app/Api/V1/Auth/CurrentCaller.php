<?php

namespace App\Api\V1\Auth;

use Bherila\McpLaravelBridge\Capabilities\PrincipalResolver;
use Closure;
use Illuminate\Http\Request;

/**
 * The caller of the operation being run. An MCP tool runs its REST route inside the request that
 * called it, as the caller set here: a token for MCP does not open REST. It is kept in the
 * container and never read from a request, so no client can claim it.
 */
final class CurrentCaller implements PrincipalResolver
{
    private ?Caller $caller = null;

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function as(Caller $caller, Closure $work): mixed
    {
        $previous = $this->caller;
        $this->caller = $caller;
        try {
            return $work();
        } finally {
            $this->caller = $previous;
        }
    }

    public function get(): ?Caller
    {
        return $this->caller;
    }

    public function principal(Request $request): Caller
    {
        return $this->caller ?? new Caller;
    }
}
