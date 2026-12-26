<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Access\Sharing;
use App\Domain\Access\TripLinks;
use App\Models\User;
use BWH\Auth\Http\Controllers\RelyingPartyLoginController;
use BWH\Auth\OAuth\Impersonation\ImpersonationContext;
use BWH\Auth\OAuth\OAuthClient;
use BWH\Auth\OAuth\OAuthIdentity;
use BWH\Auth\Support\IntendedUrl;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign-in, callback and sign-out through the shared identity provider. The package's
 * controller does the work, in this order: exchange the code, refuse an unproven address,
 * find the account by (provider, subject) only, refuse an account User::canLogin() rejects,
 * log in on a regenerated session, record the provider-session baseline, then afterSignIn().
 *
 * An address never adopts an existing account: a sign-in whose address another account
 * already holds is refused with a 409, and an operator links the two with
 * `php artisan oauth:bind-subject <id> <subject>` if they are the same person.
 *
 * afterSignIn() applies invitations that were waiting for the person's address (docs/IDENTITY.md).
 * Override landingUrl() for the page a sign-in lands on.
 */
final class OAuthLoginController extends RelyingPartyLoginController
{
    public function login(Request $request, OAuthClient $oauth): View
    {
        // Keep the trip address in this session. The provider only needs the fixed
        // sign-in route, which starts a fresh authorization after it signs out.
        IntendedUrl::remember($request);

        return view('auth.login', [
            'switchAccountUrl' => $oauth->endSessionUrl(route('oauth.redirect')),
        ]);
    }

    /**
     * Browsers can apply form-action 'self' to the redirect after a POST. Finish the
     * form here, then navigate separately to the provider URL the package generated.
     * By this point the package has already ended the local session.
     */
    protected function logoutResponse(Request $request, RedirectResponse $redirect): Response
    {
        $target = $redirect->getTargetUrl();
        // The installed app must know sign-out succeeded before it erases offline trips.
        if ($request->header('X-Trips-Sign-Out') === '1' && $request->expectsJson()) {
            return response()->json(['signedOut' => true, 'next' => $target])
                ->header('Cache-Control', 'private, no-store');
        }

        if (! in_array('text/html', $request->getAcceptableContentTypes(), true)
            || $request->expectsJson()
            || $request->headers->has('X-Inertia')
            || IntendedUrl::sameSite($request, $target) !== null
            || ImpersonationContext::actor($request) !== null) {
            return parent::logoutResponse($request, $redirect);
        }

        return response()->view('auth.signing-out', ['target' => $target], 200, [
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /**
     * Only for an address the provider says it has proven: the package refuses one reported
     * unverified, but an absent claim is not proof either. A link does not depend on the address.
     */
    protected function afterSignIn(Request $request, Authenticatable $account, OAuthIdentity $identity): void
    {
        if ($account instanceof User && $identity->emailVerified === true) {
            app(Sharing::class)->applyPending($account, $identity->email);
        }
        if ($account instanceof User) {
            // Trips of links they used at the provider, which is proof enough.
            app(TripLinks::class)->claimFor($account);
        }
    }
}
