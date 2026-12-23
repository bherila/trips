<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The mail provider signs nothing, so its webhook carries a shared secret as a bearer token.
 * Checked before the body is validated: 404 while no secret is set, 401 for a wrong one, 413 for a
 * body that is too large.
 */
final class VerifyInboundMailToken
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $expected = trim((string) config('trip_mail.brevo.token'));
        abort_if($expected === '' || (string) config('trip_mail.domain') === '', 404);
        abort_unless(hash_equals($expected, (string) $request->bearerToken()), 401);
        abort_if(strlen((string) $request->getContent()) > (int) config('trip_mail.brevo.max_request_bytes'), 413);

        return $next($request);
    }
}
