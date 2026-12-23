<?php

namespace App\Models;

use App\Domain\Mail\TripAddress;
use App\Models\Concerns\IsShared;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One traveler's trip.
 *
 * @property string $id
 * @property string $title
 * @property string $traveler
 * @property string|null $destination
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property bool $show_confirmations
 * @property bool $show_prices
 * @property int $created_by_id
 * @property string|null $mail_token part of the address confirmations are forwarded to
 * @property-read Collection<int, Membership> $memberships
 * @property-read Collection<int, MergedTrip> $mergedTrips
 */
class Trip extends Model
{
    use HasUlids;
    use IsShared;

    protected $fillable = ['title', 'traveler', 'destination', 'starts_on', 'ends_on', 'show_confirmations', 'show_prices', 'created_by_id'];

    protected $hidden = ['mail_token'];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'show_confirmations' => 'boolean', 'show_prices' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::creating(function (Trip $trip): void {
            $trip->mail_token ??= TripAddress::newToken();
        });
        // Also drops shared plans that were only for this traveler, instead of leaving them for everyone.
        static::deleting(fn (Trip $trip) => $trip->mergedTrips->each(fn (MergedTrip $merged) => $merged->removeTrip($trip)));
    }

    /** @return HasMany<Plan, $this> */
    public function plans(): HasMany
    {
        return $this->hasMany(Plan::class);
    }

    /** @return HasMany<ForwardedEmail, $this> */
    public function emails(): HasMany
    {
        return $this->hasMany(ForwardedEmail::class);
    }

    /** @return BelongsToMany<MergedTrip, $this> */
    public function mergedTrips(): BelongsToMany
    {
        return $this->belongsToMany(MergedTrip::class);
    }
}
