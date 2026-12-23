<?php

namespace App\Http\Middleware;

use App\Support\SignIn;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The sign-in routes exist only once this application has a client at the identity
 * provider. Before that they answer 404 rather than the package's 503, so local development
 * and a deploy not yet registered show no outage.
 */
final class RequireConfiguredSignIn
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(SignIn::available(), 404);

        return $next($request);
    }
}
