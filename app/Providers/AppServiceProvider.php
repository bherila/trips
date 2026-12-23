<?php

namespace App\Providers;

use App\Listeners\UpdateLastLoginDate;
use App\Mail\MailTransports;
use App\Models\MergedTrip;
use App\Models\Trip;
use App\Support\RateLimits;
use App\Support\UserCredentialOwnerPolicy;
use BWH\Auth\OAuth\Credentials\CredentialOwnerPolicy;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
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
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimits::register();
        MailTransports::register();

        // The names stored in shareable_type and commentable_type.
        Relation::morphMap(['trip' => Trip::class, 'merged' => MergedTrip::class]);
        Model::preventLazyLoading($this->app->runningUnitTests());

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
