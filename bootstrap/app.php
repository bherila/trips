<?php

use App\Api\V1\Http\AuthenticateCaller;
use App\Support\SignIn;
use Bherila\McpLaravelBridge\Http\GateOperation;
use BWH\Auth\Http\Middleware\ExpectOAuthResource;
use BWH\Auth\Http\Middleware\RequireActiveProviderSession;
use BWH\Auth\OAuth\Server\OAuthProtectedResource;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Laravel runs the middleware it knows in its own order, and the rest around it. For AI apps:
        // name the endpoint before its token is refused, know the caller before counting their calls,
        // and check what their token allows before looking anything up.
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: ExpectOAuthResource::class);
        $middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: AuthenticateCaller::class);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: GateOperation::class);

        // Retire a session whose password hash changed since it began.
        $middleware->authenticateSessions();

        // A guest asking for a protected page signs in and comes back to it. Without a
        // provider client there is no sign-in page, so the guest goes home instead.
        $middleware->redirectGuestsTo(fn (Request $request): string => SignIn::available()
            ? route('login', ['redirect' => $request->fullUrl()])
            : url('/'));

        // End a session whose provider identity was disabled, deleted, reset or ungranted.
        // A no-op until BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED (or a recorded cutover);
        // the `logout` route is always let through (bherila-auth.provider_identity).
        //
        // Then a generous backstop on every web write, in its own bucket
        // (App\Support\RateLimits); routes that send mail keep a tighter limiter of their own.
        $middleware->web(append: [RequireActiveProviderSession::class, 'throttle:web-writes']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // An AI app without a token is told where to get one for the endpoint it called (RFC 9728).
        $exceptions->render(fn (AuthenticationException $exception, Request $request) => OAuthProtectedResource::unauthenticated($request));

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
