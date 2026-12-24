<?php

use App\Api\V1\Http\AuthenticateCaller;
use App\Api\V1\Http\McpController;
use App\Api\V1\Http\OpenApiController;
use App\Api\V1\Operations;
use App\Api\V1\Scopes;
use App\Domain\Trips\CalendarLink;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\InboundMailController;
use App\Http\Middleware\VerifyInboundMailToken;
use Bherila\McpLaravelBridge\Http\McpHttpSecurityMiddleware;
use BWH\Auth\Http\Middleware\ExpectOAuthResource;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Http\Middleware\CheckToken;

// For AI apps (docs/AI_CONNECTION.md): a route for each operation, and MCP over the same ones.
Route::get('/openapi.json', OpenApiController::class)->middleware('throttle:openapi')->name('api.openapi');
Route::prefix('v1')->name('api.v1.')->middleware([AuthenticateCaller::class, 'throttle:api'])->group(static function (): void {
    foreach (Operations::all() as $operation) {
        $route = Route::operation($operation->id, Operations::action($operation));
        if (($limiter = Operations::limiter($operation)) !== null) {
            $route->middleware('throttle:'.$limiter);
        }
    }
});
Route::options('/v1/mcp', static fn () => response()->noContent())->middleware(McpHttpSecurityMiddleware::class)->name('api.v1.mcp.preflight');
// The first of these also refuses a list of calls in one request, so the throttle counts every call.
Route::match(['POST', 'DELETE'], '/v1/mcp', McpController::class)
    ->middleware([McpHttpSecurityMiddleware::class, ExpectOAuthResource::class.':mcp', 'auth:api', CheckToken::using(Scopes::MCP_USE), 'throttle:mcp'])
    ->name('api.v1.mcp');

// Someone's plans for their calendar app, which only has this address (docs/CALENDAR.md). Here and not
// with the pages, because it needs no session.
Route::get('/calendars/{token}.ics', [CalendarController::class, 'feed'])->where('token', CalendarLink::PATTERN)
    ->middleware('throttle:calendars')->name('calendar');

// Mail for the trips' addresses (docs/MAIL.md). 404 until TRIP_MAIL_DOMAIN and TRIP_MAIL_BREVO_TOKEN are set.
Route::post('/inbound-mail/brevo', InboundMailController::class)
    ->middleware(['throttle:inbound-mail', VerifyInboundMailToken::class])
    ->name('inbound-mail');
