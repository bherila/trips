<?php

namespace App\Support;

use App\Api\V1\Auth\CurrentCaller;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Named rate limiters, registered from AppServiceProvider::boot(). Each keys its own bucket:
 * an unprefixed `throttle:N,M` shares one per-user (or per-IP) counter with every other
 * unprefixed throttle, so routes use one of these or a prefixed throttle
 * (tests/Feature/Security/RouteThrottleCensusTest.php).
 */
final class RateLimits
{
    /** Writes one account (or, for a guest, one address) may make across the web app per minute. */
    public const WEB_WRITES_PER_MINUTE = 300;

    /** Sign-in starts and callbacks one address may make per minute. */
    public const SIGN_IN_PER_MINUTE = 20;

    /** Sign-outs one account (or, signed out already, one address) may make per minute. */
    public const SIGN_OUT_PER_MINUTE = 20;

    /** Invitations send mail: per inviter. */
    public const INVITATIONS_PER_HOUR = 20;

    public const INVITATIONS_PER_DAY = 50;

    /** Openings of trip links from one address, which a house full of guests may share. */
    public const JOIN_PER_MINUTE = 60;

    /** Openings of shared trips from one address, which a whole family may share. */
    public const SHARED_PER_MINUTE = 120;

    public const COMMENTS_PER_MINUTE = 20;

    /** Changes to plans, travelers and rides can email everyone on a ride: per person who makes them, on the site and through their AI apps together. */
    public const RIDE_NEWS_PER_MINUTE = 60;

    public const RIDE_NEWS_PER_HOUR = 600;

    /** Calendar apps reading plans, from one address. A calendar service reads many people's from the same one. */
    public const CALENDARS_PER_MINUTE = 300;

    /** Reading an email calls an AI service: per person. */
    public const EMAIL_READS_PER_HOUR = 30;

    /** Calls from one person's AI apps, and the writes among them. */
    public const API_PER_MINUTE = 120;

    public const API_WRITES_PER_MINUTE = 60;

    /** Saves of several plans at once, which count as writes too: at most 200 plans a minute. */
    public const API_PLAN_LISTS_PER_MINUTE = 10;

    public const OPENAPI_PER_MINUTE = 60;

    /** AI apps registering themselves, and tokens issued or renewed, from one address. */
    public const OAUTH_REGISTER_PER_HOUR = 20;

    public const OAUTH_TOKEN_PER_MINUTE = 60;

    /** Deliveries from one address of the mail provider, before its token is checked. */
    public const INBOUND_MAIL_PER_MINUTE = 120;

    public static function register(): void
    {
        // The backstop on every web route (bootstrap/app.php): a write with no limiter of its
        // own still cannot be repeated without bound. Its bucket is separate from every
        // route's own limiter, and generous, so no ordinary session reaches it. Reads are
        // not counted. Routes that send mail, notify others or are expensive still need a
        // tighter limiter of their own.
        RateLimiter::for('web-writes', function (Request $request): Limit {
            if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
                return Limit::none();
            }

            return Limit::perMinute(self::WEB_WRITES_PER_MINUTE)->by(self::actor($request));
        });

        // /oauth/redirect and /oauth/callback: each round trip costs a provider token
        // exchange and an identity request.
        RateLimiter::for('sign-in', fn (Request $request): Limit => Limit::perMinute(self::SIGN_IN_PER_MINUTE)
            ->by('ip:'.$request->ip()));

        RateLimiter::for('sign-out', fn (Request $request): Limit => Limit::perMinute(self::SIGN_OUT_PER_MINUTE)
            ->by(self::actor($request)));

        RateLimiter::for('invitations', fn (Request $request): array => [
            Limit::perHour(self::INVITATIONS_PER_HOUR)->by('hour:'.self::actor($request)),
            Limit::perDay(self::INVITATIONS_PER_DAY)->by('day:'.self::actor($request)),
        ]);

        RateLimiter::for('join', fn (Request $request): Limit => Limit::perMinute(self::JOIN_PER_MINUTE)->by('ip:'.$request->ip()));

        RateLimiter::for('shared', fn (Request $request): Limit => Limit::perMinute(self::SHARED_PER_MINUTE)->by('ip:'.$request->ip()));

        RateLimiter::for('email-reads', fn (Request $request): Limit => Limit::perHour(self::EMAIL_READS_PER_HOUR)
            ->by(self::actor($request)));

        // An MCP tool runs a REST route inside its own request, which was counted already.
        RateLimiter::for('api', fn (Request $request): Limit => app(CurrentCaller::class)->get()?->viaMcp === true
            ? Limit::none()
            : Limit::perMinute(self::API_PER_MINUTE)->by(self::actor($request)));
        RateLimiter::for('mcp', fn (Request $request): Limit => Limit::perMinute(self::API_PER_MINUTE)->by(self::actor($request)));
        RateLimiter::for('api-writes', fn (Request $request): array => [
            Limit::perMinute(self::API_WRITES_PER_MINUTE)->by(self::actor($request)),
            ...($request->routeIs('api.v1.plans.save') ? [Limit::perMinute(self::API_PLAN_LISTS_PER_MINUTE)->by('plans:'.self::actor($request))] : []),
        ]);
        RateLimiter::for('openapi', fn (Request $request): Limit => Limit::perMinute(self::OPENAPI_PER_MINUTE)->by('ip:'.$request->ip()));
        RateLimiter::for('oauth-token', fn (Request $request): Limit => Limit::perMinute(self::OAUTH_TOKEN_PER_MINUTE)->by('ip:'.$request->ip()));
        RateLimiter::for('oauth-register', fn (Request $request): Limit => Limit::perHour(self::OAUTH_REGISTER_PER_HOUR)->by('ip:'.$request->ip()));

        RateLimiter::for('inbound-mail', fn (Request $request): Limit => Limit::perMinute(self::INBOUND_MAIL_PER_MINUTE)
            ->by('ip:'.$request->ip()));

        RateLimiter::for('calendars', fn (Request $request): Limit => Limit::perMinute(self::CALENDARS_PER_MINUTE)->by('ip:'.$request->ip()));

        RateLimiter::for('ride-news', fn (Request $request): array => [
            Limit::perMinute(self::RIDE_NEWS_PER_MINUTE)->by('minute:'.self::actor($request)),
            Limit::perHour(self::RIDE_NEWS_PER_HOUR)->by('hour:'.self::actor($request)),
        ]);

        RateLimiter::for('comments', fn (Request $request): Limit => Limit::perMinute(self::COMMENTS_PER_MINUTE)
            ->by(self::actor($request)));
    }

    private static function actor(Request $request): string
    {
        $user = $request->user();

        return $user !== null ? 'user:'.$user->getAuthIdentifier() : 'ip:'.$request->ip();
    }
}
