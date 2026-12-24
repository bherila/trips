<?php

namespace App\Models;

use App\Domain\Access\Role;
use BWH\Auth\Invitations\HasInviteLink;
use BWH\Auth\Invitations\StoredInviteLink;
use BWH\Auth\OAuth\Invitations\RevokeInviteLink;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A link an owner made to bring one person onto a trip, whoever opens it (App\Domain\Access\TripLinks).
 *
 * @property int $id
 * @property string $trip_id
 * @property Role $role
 * @property string|null $traveler_id who it is for, when the owner said
 * @property int $created_by_id
 * @property int|null $joined_user_id
 * @property int $provider_link_id
 * @property string|null $code
 * @property string|null $provider_url
 * @property string $status
 * @property Carbon $expires_at
 * @property Carbon|null $joined_at
 * @property-read Trip $trip
 * @property-read User $creator
 * @property-read Traveler|null $traveler
 */
class TripLink extends Model implements StoredInviteLink
{
    use HasInviteLink;

    protected function casts(): array
    {
        return ['role' => Role::class, 'joined_at' => 'datetime'];
    }

    /** @return BelongsTo<Trip, $this> */
    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    /** @return BelongsTo<Traveler, $this> */
    public function traveler(): BelongsTo
    {
        return $this->belongsTo(Traveler::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    /**
     * Links that still work, or were used by someone who is not on the trip yet because they have
     * not signed in here since. After a month nobody is waiting any more.
     *
     * @param  Builder<TripLink>  $query
     * @return Builder<TripLink>
     */
    public function scopeUnclaimed(Builder $query): Builder
    {
        return $query->whereNull('joined_at')->whereIn('status', ['active', 'used', 'expired'])->where('expires_at', '>', now()->subDays(30));
    }

    /** Call when this row is deleted: the provider's link would still let someone sign up. */
    public function endAtProvider(): void
    {
        $owner = $this->creator->oauth_subject;
        if ($this->status === 'active' && $owner !== null) {
            dispatch(new RevokeInviteLink($this->provider_link_id, $owner));
        }
    }
}
