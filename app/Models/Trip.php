<?php

namespace App\Models;

use App\Domain\Access\Role;
use App\Domain\Mail\TripAddress;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A trip for one or more travelers.
 *
 * @property string $id
 * @property string $title
 * @property string|null $destination
 * @property Carbon|null $starts_on null, like ends_on, when its plans and parts say: read App\Domain\Trips\TripDays
 * @property Carbon|null $ends_on
 * @property bool $show_confirmations
 * @property bool $show_prices
 * @property int $created_by_id
 * @property string|null $mail_token part of the address confirmations are forwarded to
 * @property string|null $share_token part of the address that shows it to anyone (App\Domain\Access\ShareLink)
 * @property string|null $share_hash how that address is looked up
 * @property-read Collection<int, Membership> $memberships
 * @property-read Collection<int, Traveler> $travelers
 * @property-read Collection<int, TripPart> $parts
 * @property-read Collection<int, OpenItem> $openItems
 */
class Trip extends Model
{
    use HasUlids;

    protected $fillable = ['title', 'destination', 'starts_on', 'ends_on', 'show_confirmations', 'show_prices', 'created_by_id'];

    protected $hidden = ['mail_token', 'share_token', 'share_hash'];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'show_confirmations' => 'boolean', 'show_prices' => 'boolean', 'share_token' => 'encrypted'];
    }

    protected static function booted(): void
    {
        static::creating(function (Trip $trip): void {
            $trip->mail_token ??= TripAddress::newToken();
        });
        static::deleting(function (Trip $trip): void {
            foreach ($trip->memberships()->lockForUpdate()->get() as $membership) {
                $membership->delete();
                $membership->endInvitation();
            }
            foreach (TripLink::query()->where('trip_id', $trip->id)->with('creator')->lockForUpdate()->get() as $link) {
                $link->delete();
                $link->endAtProvider();
            }
        });
    }

    /** @return HasMany<Plan, $this> */
    public function plans(): HasMany
    {
        return $this->hasMany(Plan::class);
    }

    /** @return HasMany<Traveler, $this> in the order they were added */
    public function travelers(): HasMany
    {
        return $this->hasMany(Traveler::class)->orderBy('id');
    }

    /** @return HasMany<TripPart, $this> */
    public function parts(): HasMany
    {
        return $this->hasMany(TripPart::class);
    }

    /** @return HasMany<OpenItem, $this> */
    public function openItems(): HasMany
    {
        return $this->hasMany(OpenItem::class);
    }

    /** @return HasMany<Membership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /** @return HasMany<Comment, $this> */
    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    /** @return HasMany<ForwardedEmail, $this> */
    public function emails(): HasMany
    {
        return $this->hasMany(ForwardedEmail::class);
    }

    public function owner(): ?Membership
    {
        return $this->memberships->first(fn (Membership $m): bool => $m->role === Role::Owner);
    }

    /**
     * With what TripDays needs, for a list of trips.
     *
     * @param  Builder<Trip>  $query
     */
    public function scopeWithPlanDays(Builder $query): void
    {
        $query->withMin('plans', 'starts_local')->withMax('plans', 'starts_local')->withMax('plans', 'ends_local')->withMin('parts', 'starts_on')->withMax('parts', 'ends_on');
    }

    /** @param Builder<Trip> $query */
    public function scopeSharedWith(Builder $query, User $user): void
    {
        $query->whereHas('memberships', fn (Builder $m) => $m->where('user_id', $user->id));
    }
}
