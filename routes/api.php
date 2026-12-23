<?php

use App\Http\Controllers\InboundMailController;
use App\Http\Middleware\VerifyInboundMailToken;
use Illuminate\Support\Facades\Route;

// Mail for the trips' addresses (docs/MAIL.md). 404 until TRIP_MAIL_DOMAIN and TRIP_MAIL_BREVO_TOKEN are set.
Route::post('/inbound-mail/brevo', InboundMailController::class)
    ->middleware(['throttle:inbound-mail', VerifyInboundMailToken::class])
    ->name('inbound-mail');
