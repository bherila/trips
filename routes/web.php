<?php

use App\Http\Controllers\AiKeyController;
use App\Http\Controllers\Auth\OAuthLoginController;
use App\Http\Controllers\CommentController;
use App\Http\Controllers\ForwardedEmailController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\MergedTripController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\TripController;
use App\Http\Middleware\RequireConfiguredSignIn;
use Illuminate\Support\Facades\Route;

// Home page
Route::get('/', fn () => auth()->check() ? redirect()->route('trips.index') : view('welcome'))->name('home');

// Sign-in through the identity provider. The routes answer 404 until the application has a
// client there (OAUTH_* in .env); docs/IDENTITY.md.
Route::middleware(RequireConfiguredSignIn::class)->group(function (): void {
    Route::get('/login', fn () => view('auth.login'))->middleware('guest')->name('login');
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

// Pages are GET and answer HTML; every write answers JSON. App\Domain\Access\Viewer decides
// access in each action, so nothing here depends on route order or a policy.
Route::middleware('auth')->group(function (): void {
    Route::get('/trips', [TripController::class, 'index'])->name('trips.index');
    Route::post('/trips', [TripController::class, 'store'])->name('trips.store');
    Route::get('/trips/{trip}', [TripController::class, 'show'])->name('trips.show');
    Route::put('/trips/{trip}', [TripController::class, 'update'])->name('trips.update');
    Route::delete('/trips/{trip}', [TripController::class, 'destroy'])->name('trips.destroy');
    Route::post('/trips/{trip}/plans', [PlanController::class, 'storeOnTrip'])->name('trips.plans.store');
    Route::get('/trips/{trip}/members', [MemberController::class, 'tripIndex'])->name('trips.members.index');
    Route::post('/trips/{trip}/members', [MemberController::class, 'tripStore'])->middleware('throttle:invitations')->name('trips.members.store');
    Route::post('/trips/{trip}/comments', [CommentController::class, 'storeOnTrip'])->middleware('throttle:comments')->name('trips.comments.store');

    Route::post('/merged', [MergedTripController::class, 'store'])->name('merged.store');
    Route::get('/merged/{merged}', [MergedTripController::class, 'show'])->name('merged.show');
    Route::put('/merged/{merged}', [MergedTripController::class, 'update'])->name('merged.update');
    Route::delete('/merged/{merged}', [MergedTripController::class, 'destroy'])->name('merged.destroy');
    Route::post('/merged/{merged}/trips', [MergedTripController::class, 'addTrip'])->name('merged.trips.store');
    Route::delete('/merged/{merged}/trips/{trip}', [MergedTripController::class, 'removeTrip'])->withoutScopedBindings()->name('merged.trips.destroy');
    Route::post('/merged/{merged}/rides', [MergedTripController::class, 'offerRide'])->name('merged.rides.store');
    Route::post('/merged/{merged}/plans', [PlanController::class, 'storeOnMerged'])->name('merged.plans.store');
    Route::get('/merged/{merged}/members', [MemberController::class, 'mergedIndex'])->name('merged.members.index');
    Route::post('/merged/{merged}/members', [MemberController::class, 'mergedStore'])->middleware('throttle:invitations')->name('merged.members.store');
    Route::post('/merged/{merged}/comments', [CommentController::class, 'storeOnMerged'])->middleware('throttle:comments')->name('merged.comments.store');

    Route::put('/plans/{plan}', [PlanController::class, 'update'])->name('plans.update');
    Route::delete('/plans/{plan}', [PlanController::class, 'destroy'])->name('plans.destroy');
    Route::post('/plans/{plan}/no-ride-needed', [PlanController::class, 'noRideNeeded'])->name('plans.no-ride-needed');
    Route::post('/trips/{trip}/mail-address', [ForwardedEmailController::class, 'newAddress'])->name('trips.mail-address');
    Route::post('/emails/{email}/read', [ForwardedEmailController::class, 'read'])->middleware('throttle:email-reads')->name('emails.read');
    Route::post('/emails/{email}/undo', [ForwardedEmailController::class, 'undo'])->name('emails.undo');
    Route::delete('/emails/{email}', [ForwardedEmailController::class, 'dismiss'])->name('emails.dismiss');
    Route::get('/settings', [AiKeyController::class, 'show'])->name('settings');
    Route::put('/ai-key', [AiKeyController::class, 'update'])->name('ai-key.update');
    Route::delete('/ai-key', [AiKeyController::class, 'destroy'])->name('ai-key.destroy');
    Route::put('/members/{membership}', [MemberController::class, 'update'])->name('members.update');
    Route::post('/members/{membership}/send-again', [MemberController::class, 'sendAgain'])->middleware('throttle:invitations')->name('members.send-again');
    Route::delete('/members/{membership}', [MemberController::class, 'destroy'])->name('members.destroy');
    Route::delete('/comments/{comment}', [CommentController::class, 'destroy'])->name('comments.destroy');
});
