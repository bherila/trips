<?php

use App\Domain\Access\ShareLink;
use App\Domain\Mail\EmailsAbout;
use App\Http\Controllers\AiKeyController;
use App\Http\Controllers\Auth\OAuthLoginController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\CommentController;
use App\Http\Controllers\ConnectedAppsController;
use App\Http\Controllers\EmailChoiceController;
use App\Http\Controllers\ForwardedEmailController;
use App\Http\Controllers\JoinController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\OfflineController;
use App\Http\Controllers\OpenItemController;
use App\Http\Controllers\PartController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\RequestHistoryController;
use App\Http\Controllers\ShareController;
use App\Http\Controllers\SharedAiKeyController;
use App\Http\Controllers\TravelerController;
use App\Http\Controllers\TripController;
use App\Http\Controllers\TripLinkController;
use App\Http\Middleware\RequireConfiguredSignIn;
use BWH\Auth\OAuth\Server\AgentOAuthServer;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

// Home page
Route::get('/', fn () => auth()->check() ? redirect()->route('trips.index') : view('welcome'))->name('home');

// Sign-in through the identity provider. The routes answer 404 until the application has a
// client there (OAUTH_* in .env); docs/IDENTITY.md.
Route::middleware(RequireConfiguredSignIn::class)->group(function (): void {
    Route::get('/login', [OAuthLoginController::class, 'login'])->middleware('guest')->name('login');
    Route::get('/oauth/redirect', [OAuthLoginController::class, 'redirect'])
        ->middleware('throttle:sign-in')
        ->name('oauth.redirect');
    Route::get('/oauth/callback', [OAuthLoginController::class, 'callback'])
        ->middleware('throttle:sign-in')
        ->name('oauth.callback');
});

// Outside `auth` and the configuration check: a page left open past its session, or a
// deploy whose client was removed, must still be able to sign out. The package signs out
// locally when no provider is configured, and at the provider otherwise.
Route::post('/logout', [OAuthLoginController::class, 'logout'])
    ->middleware('throttle:sign-out')
    ->name('logout');

// Where a trip link opens (App\Domain\Access\TripLinks). Opening it changes nothing, so a message
// app's preview cannot use it up.
Route::get('/join/{code}', [JoinController::class, 'show'])->where('code', JoinController::CODE)
    ->middleware([RequireConfiguredSignIn::class, 'throttle:join'])->name('join');

// A trip for anyone with its link, without signing in (docs/SHARING.md).
Route::get('/shared/{token}', [ShareController::class, 'open'])->where('token', ShareLink::PATTERN)->middleware('throttle:shared')->name('shared');

// "Stop these emails", from an email about a comment or a ride. The signature stands in for signing in, and a
// mail program's one-click button (RFC 8058) sends the POST without a CSRF token.
Route::middleware('signed:relative')->whereNumber('member')->group(function (): void {
    foreach (EmailsAbout::cases() as $about) {
        Route::get("/{$about->value}/{member}/stop", [EmailChoiceController::class, 'ask'])->defaults('about', $about->value)->name("{$about->value}.stop");
        Route::post("/{$about->value}/{member}/stop", [EmailChoiceController::class, 'stop'])->defaults('about', $about->value)
            ->withoutMiddleware(PreventRequestForgery::class);
    }
});

// Without a connection (docs/OFFLINE.md). Neither says anything about anyone.
Route::get('/sw.js', [OfflineController::class, 'worker'])->name('offline.worker');
Route::get('/offline', [OfflineController::class, 'page'])->name('offline.page');

// Pages are GET and answer HTML; every write answers JSON. App\Domain\Access\Viewer decides
// access in each action, so nothing here depends on route order or a policy.
Route::middleware('auth')->group(function (): void {
    Route::get('/offline/state', [OfflineController::class, 'state'])->name('offline.state');
    Route::get('/trips', [TripController::class, 'index'])->name('trips.index');
    Route::post('/trips', [TripController::class, 'store'])->name('trips.store');
    Route::get('/trips/{trip}', [TripController::class, 'show'])->name('trips.show');
    Route::put('/trips/{trip}', [TripController::class, 'update'])->name('trips.update');
    Route::delete('/trips/{trip}', [TripController::class, 'destroy'])->name('trips.destroy');
    Route::post('/trips/{trip}/plans', [PlanController::class, 'store'])->middleware('throttle:ride-news')->name('trips.plans.store');
    Route::get('/trips/{trip}/members', [MemberController::class, 'index'])->name('trips.members.index');
    Route::post('/trips/{trip}/members', [MemberController::class, 'store'])->middleware('throttle:invitations')->name('trips.members.store');
    Route::post('/trips/{trip}/comments', [CommentController::class, 'store'])->middleware('throttle:comments')->name('trips.comments.store');
    foreach (EmailsAbout::cases() as $about) {
        Route::put("/trips/{trip}/{$about->value}", [EmailChoiceController::class, 'update'])->defaults('about', $about->value)->name("trips.{$about->value}");
    }
    Route::get('/trips/{trip}/calendar', [CalendarController::class, 'show'])->name('trips.calendar.show');
    Route::post('/trips/{trip}/calendar', [CalendarController::class, 'store'])->name('trips.calendar.store');
    Route::delete('/trips/{trip}/calendar', [CalendarController::class, 'destroy'])->name('trips.calendar.destroy');
    Route::get('/trips/{trip}/share', [ShareController::class, 'show'])->name('trips.share.show');
    Route::post('/trips/{trip}/share', [ShareController::class, 'store'])->name('trips.share.store');
    Route::delete('/trips/{trip}/share', [ShareController::class, 'destroy'])->name('trips.share.destroy');
    Route::delete('/shared-trips/{trip}', [ShareController::class, 'forget'])->whereUlid('trip')->name('shared-trips.destroy');
    Route::put('/trips/{trip}/rides', [PlanController::class, 'arrangeRide'])->middleware('throttle:ride-news')->name('trips.rides');
    Route::post('/trips/{trip}/travelers', [TravelerController::class, 'store'])->name('trips.travelers.store');
    Route::put('/travelers/{traveler}', [TravelerController::class, 'update'])->name('travelers.update');
    Route::delete('/travelers/{traveler}', [TravelerController::class, 'destroy'])->middleware('throttle:ride-news')->name('travelers.destroy');

    Route::post('/trips/{trip}/parts', [PartController::class, 'store'])->name('trips.parts.store');
    Route::put('/parts/{part}', [PartController::class, 'update'])->name('parts.update');
    Route::delete('/parts/{part}', [PartController::class, 'destroy'])->name('parts.destroy');

    Route::post('/trips/{trip}/open-items', [OpenItemController::class, 'store'])->name('trips.open-items.store');
    Route::put('/open-items/{item}', [OpenItemController::class, 'update'])->name('open-items.update');
    Route::delete('/open-items/{item}', [OpenItemController::class, 'destroy'])->name('open-items.destroy');

    Route::put('/plans/{plan}', [PlanController::class, 'update'])->middleware('throttle:ride-news')->name('plans.update');
    Route::delete('/plans/{plan}', [PlanController::class, 'destroy'])->middleware('throttle:ride-news')->name('plans.destroy');
    Route::post('/trips/{trip}/mail-address', [ForwardedEmailController::class, 'newAddress'])->name('trips.mail-address');
    Route::post('/emails/{email}/read', [ForwardedEmailController::class, 'read'])->middleware('throttle:email-reads')->name('emails.read');
    Route::post('/emails/{email}/undo', [ForwardedEmailController::class, 'undo'])->middleware('throttle:ride-news')->name('emails.undo');
    Route::delete('/emails/{email}', [ForwardedEmailController::class, 'dismiss'])->name('emails.dismiss');
    Route::get('/settings', [AiKeyController::class, 'show'])->name('settings');
    Route::delete('/request-history', [RequestHistoryController::class, 'destroy'])->name('request-history.destroy');
    Route::delete('/connected-apps', [ConnectedAppsController::class, 'destroy'])->name('connected-apps.destroy');
    Route::put('/ai-key', [AiKeyController::class, 'update'])->name('ai-key.update');
    Route::delete('/ai-key', [AiKeyController::class, 'destroy'])->name('ai-key.destroy');
    Route::put('/shared-ai-key', [SharedAiKeyController::class, 'update'])->name('shared-ai-key.update');
    Route::delete('/shared-ai-key', [SharedAiKeyController::class, 'destroy'])->name('shared-ai-key.destroy');
    Route::put('/members/{membership}', [MemberController::class, 'update'])->name('members.update');
    Route::post('/members/{membership}/send-again', [MemberController::class, 'sendAgain'])->middleware('throttle:invitations')->name('members.send-again');
    Route::delete('/members/{membership}', [MemberController::class, 'destroy'])->middleware('throttle:ride-news')->name('members.destroy');
    Route::post('/trips/{trip}/links', [TripLinkController::class, 'store'])->middleware('throttle:invitations')->name('trips.links.store');
    Route::delete('/trip-links/{link}', [TripLinkController::class, 'destroy'])->name('trip-links.destroy');
    Route::post('/join/{code}', [JoinController::class, 'store'])->where('code', JoinController::CODE)->middleware('throttle:join')->name('join.store');
    Route::delete('/comments/{comment}', [CommentController::class, 'destroy'])->name('comments.destroy');
});

// Where AI apps find out how to connect, and register themselves (docs/AI_CONNECTION.md).
AgentOAuthServer::routes(registrationThrottle: 'throttle:oauth-register');

// Passport registers its token routes with a throttle that shares one bucket with every other.
foreach (Route::getRoutes()->getRoutes() as $route) {
    if ($route->getName() === 'passport.token') {
        $route->action['middleware'] = [...array_values(array_diff((array) ($route->action['middleware'] ?? []), ['throttle'])), 'throttle:oauth-token'];
    }
}
