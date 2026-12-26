<?php

namespace App\Providers;

use App\Api\V1\Auth\AgentAuthCodeRepository;
use App\Api\V1\Auth\CurrentCaller;
use App\Api\V1\Operations;
use App\Csp\OAuthConsentRedirect;
use App\Listeners\UpdateLastLoginDate;
use App\Mail\MailTransports;
use App\Support\RateLimits;
use App\Support\UserCredentialOwnerPolicy;
use Bherila\McpLaravelBridge\Capabilities\Availability;
use Bherila\McpLaravelBridge\Capabilities\ConfigDeploymentFlags;
use Bherila\McpLaravelBridge\Capabilities\OperationRegistry;
use Bherila\McpLaravelBridge\Capabilities\PrincipalResolver;
use Bherila\McpLaravelBridge\Http\McpHttpPolicy;
use Bherila\McpLaravelBridge\Http\OperationRoutes;
use BWH\Auth\OAuth\Credentials\CredentialOwnerPolicy;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Bridge\AuthCodeRepository;
use Spatie\Csp\AddCspHeaders;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Credential issuance and use ask the application's own account rule, not only is_disabled.
        $this->app->bind(CredentialOwnerPolicy::class, UserCredentialOwnerPolicy::class);

        // The connection for AI apps (docs/AI_CONNECTION.md).
        $this->app->bind(AuthCodeRepository::class, AgentAuthCodeRepository::class);
        $this->app->singleton(OperationRegistry::class, static fn (): OperationRegistry => Operations::registry());
        $this->app->bind(Availability::class, static fn (Application $app): Availability => new Availability($app->make(OperationRegistry::class), new ConfigDeploymentFlags([])));
        $this->app->scoped(CurrentCaller::class);
        $this->app->bind(PrincipalResolver::class, CurrentCaller::class);
        $this->app->singleton(McpHttpPolicy::class, static fn (): McpHttpPolicy => new McpHttpPolicy(
            allowedOrigins: static fn (): array => array_values(array_filter((array) config('agent_api.mcp_allowed_origins'), is_string(...))),
            allowedHosts: static fn (): array => array_filter([McpHttpPolicy::hostFromUrl((string) config('app.url'))]),
            maxRequestBodyBytes: (int) config('agent_api.mcp_max_body_bytes'),
            maxResponseBodyBytes: (int) config('agent_api.mcp_max_response_bytes'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimits::register();
        MailTransports::register();
        OperationRoutes::macro();
        View::composer('bherila-auth::oauth.authorize', OAuthConsentRedirect::class);

        Model::preventLazyLoading($this->app->runningUnitTests());

        // Early rejections have no trusted owner. Keep only route and status, without
        // allowing arbitrary unauthenticated traffic to fill the history table.
        Event::listen(RequestHandled::class, static function (RequestHandled $event): void {
            $request = $event->request;
            if ($event->response->getStatusCode() >= 400 && $request->routeIs('api.v1.mcp', 'inbound-mail')
                && ! $request->attributes->has('trips.mcp.handled')) {
                Log::notice('Inbound request rejected.', [
                    'route' => $request->route()?->getName(), 'status' => $event->response->getStatusCode(),
                ]);
            }
        });

        // Register login event listener
        Event::listen(Login::class, UpdateLastLoginDate::class);

        // Register the Spatie CSP middleware globally if the HTTP kernel is available.
        if ($this->app->bound(Kernel::class)) {
            $this->app->make(Kernel::class)
                ->pushMiddleware(AddCspHeaders::class);
        }

        // Vite's <script> and <link> tags carry the same per-request nonce as the
        // policy, so they keep working if a preset ever drops 'self' for scripts.
        if (config('csp.enabled') && config('csp.nonce_enabled', true)) {
            Vite::useCspNonce(app('csp-nonce'));
        }
    }
}
