<?php

namespace App\Csp;

use BWH\Auth\OAuth\Server\OAuthConsentPresenter;
use Illuminate\View\View;
use Laravel\Passport\Client;
use League\OAuth2\Server\RedirectUriValidators\RedirectUriValidator;

/** Captures what the consent page's policy must allow, only when Passport renders its validated consent request. */
final class OAuthConsentRedirect
{
    public const string ORIGIN_ATTRIBUTE = 'trips.oauth_consent_callback_origin';

    public const string STYLE_ATTRIBUTE = 'trips.oauth_consent_style';

    public function compose(View $view): void
    {
        $request = request();
        $client = $view->getData()['client'] ?? null;
        if (! $request->isMethod('GET') || ! $request->routeIs('passport.authorizations.authorize') || ! $client instanceof Client) {
            return;
        }
        if (preg_match('~<style>(.*?)</style>~s', (string) file_get_contents($view->getPath()), $style) === 1) {
            $request->attributes->set(self::STYLE_ATTRIBUTE, "'sha256-".base64_encode(hash('sha256', $style[1], true))."'");
        }

        $redirect = app(OAuthConsentPresenter::class)->redirectUri($request, $client);
        $registered = $client->getAttribute('redirect_uris');
        if ($redirect === null || ! is_array($registered)) {
            return;
        }
        // Use Passport's validator too: native loopback callbacks may vary their port.
        $validator = new RedirectUriValidator(array_values(array_filter($registered, is_string(...))));
        if (! $validator->validateRedirectUri($redirect)) {
            return;
        }
        $parts = parse_url($redirect);
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return;
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        // A CSP source is emitted verbatim: refuse wildcards, controls and directive delimiters.
        if (! in_array($scheme, ['https', 'http'], true) || preg_match('/\A(?:[a-z0-9.-]+|\[[0-9a-f:]+\])\z/', $host) !== 1) {
            return;
        }
        $request->attributes->set(self::ORIGIN_ATTRIBUTE, $scheme.'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : ''));
    }
}
