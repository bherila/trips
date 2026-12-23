<?php

namespace App\Api\V1\Http;

use App\Api\V1\Auth\Caller;
use App\Api\V1\Auth\CurrentCaller;
use App\Api\V1\Scopes;
use App\Models\User;
use BWH\Auth\OAuth\Server\OAuthResourceIndicator;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who is calling /api/v1: an MCP tool running its own route ({@see CurrentCaller}), or a bearer
 * token issued for the REST API. The website's session does not count here.
 */
final class AuthenticateCaller
{
    public function __construct(private readonly CurrentCaller $current) {}

    public function handle(Request $request, Closure $next): Response
    {
        $caller = $this->current->get();
        if ($caller === null) {
            OAuthResourceIndicator::expectFor($request, 'rest');
            $user = $request->bearerToken() === null ? null : Auth::guard('api')->user();
            // bootstrap/app.php answers this with a challenge that names the resource.
            $caller = $user instanceof User ? Caller::withTokenOf($user, Scopes::rest(), viaMcp: false) : throw new AuthenticationException;
        }
        $user = $caller->user ?? throw new AuthenticationException;
        Auth::shouldUse('api');
        Auth::guard('api')->setUser($user);
        $request->setUserResolver(static fn (): User => $user);

        $response = $this->current->as($caller, static fn (): Response => $next($request));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
