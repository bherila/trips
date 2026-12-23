<?php

namespace App\Models;

use App\Domain\Merged\Companions;
use App\Models\Concerns\IsShared;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Several travelers' trips lined up, plus the plans they share.
 *
 * @property string $id
 * @property string $title
 * @property int $created_by_id
 * @property-read Collection<int, Membership> $memberships
 * @property-read Collection<int, Trip> $trips
 */
class MergedTrip extends Model
{
    use HasUlids;
    use IsShared;

    /** Most travelers one merged trip can line up (the grid has a column for each). */
    public const MAX_TRIPS = 8;

    protected $fillable = ['title', 'created_by_id'];

    protected static function booted(): void
    {
        static::deleting(function (self $merged): void {
            $trips = array_values($merged->trips()->pluck('trips.id')->all());
            $merged->trips()->detach();
            Companions::dropLost($trips);
        });
    }

    /** @return HasMany<Plan, $this> */
    public function plans(): HasMany
    {
        return $this->hasMany(Plan::class);
    }

    /** @return BelongsToMany<Trip, $this> */
    public function trips(): BelongsToMany
    {
        return $this->belongsToMany(Trip::class)->withTimestamps()->orderByPivot('id');
    }

    /** Takes a trip out, and out of this merged trip's shared plans. Its own plans stay with it. */
    public function removeTrip(Trip $trip): void
    {
        DB::transaction(function () use ($trip): void {
            $this->trips()->detach($trip->id);
            foreach ($this->plans()->whereHas('travelers', fn (Builder $t) => $t->whereKey($trip->id))->get() as $plan) {
                // No travelers means everyone, so a plan only for this person goes with them.
                $plan->travelers()->count() === 1 ? $plan->delete() : $plan->travelers()->detach($trip->id);
            }
            Companions::dropLost([$trip->id]);
        });
    }
}
