<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Support\RateLimits;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The `web-writes` backstop on the web group: writes are counted per account (per address
 * for a guest) in a bucket of their own, and reads are never counted.
 */
final class WebWritesBackstopTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('web')->group(function (): void {
            Route::post('__backstop/write', fn (): string => 'written');
            Route::get('__backstop/read', fn (): string => 'read');
        });
    }

    /** Spend a bucket the way ThrottleRequests keys a named limiter. */
    private function exhaust(string $key): void
    {
        foreach (range(1, RateLimits::WEB_WRITES_PER_MINUTE) as $ignored) {
            RateLimiter::hit(md5('web-writes'.$key), 60);
        }
    }

    public function test_an_account_past_the_write_budget_is_refused_writes_but_can_still_read(): void
    {
        $user = User::factory()->create();
        $this->exhaust('user:'.$user->getKey());

        $this->actingAs($user)->withoutMiddleware(ValidateCsrfToken::class)
            ->post('/__backstop/write')->assertStatus(429);
        $this->actingAs($user)->get('/__backstop/read')->assertOk();
    }

    public function test_each_account_has_its_own_write_budget(): void
    {
        $spent = User::factory()->create();
        $other = User::factory()->create();
        $this->exhaust('user:'.$spent->getKey());

        $this->actingAs($other)->withoutMiddleware(ValidateCsrfToken::class)
            ->post('/__backstop/write')->assertOk();
    }

    public function test_a_guest_is_counted_by_address(): void
    {
        $this->exhaust('ip:127.0.0.1');

        $this->withoutMiddleware(ValidateCsrfToken::class)
            ->post('/__backstop/write')->assertStatus(429);
    }
}
