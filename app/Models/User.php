<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * @property Carbon|null $disabled_at
 * @property string|null $oauth_provider
 * @property string|null $oauth_subject
 */
class User extends Authenticatable implements OAuthenticatable
{
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'last_login_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'disabled_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * Whether this account may sign in at all. The identity provider's sign-in callback asks
     * (through the package's default AuthUserPolicy) before it logs anyone in, and refuses a
     * disabled account with a 403. Disabling is the application's own decision, separate
     * from the provider disabling the person everywhere.
     */
    public function canLogin(): bool
    {
        return $this->disabled_at === null;
    }
}
