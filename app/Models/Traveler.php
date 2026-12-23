<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Someone who is going on a trip. With a membership they can open it here too; without one they are
 * only a name, such as a child. Add and remove them through App\Domain\Trips\Travelers.
 *
 * @property string $id
 * @property string $trip_id
 * @property int|null $membership_id
 * @property string $name
 * @property Carbon|null $starts_on when not there for the whole trip
 * @property Carbon|null $ends_on
 * @property-read Trip $trip
 */
class Traveler extends Model
{
    use HasUlids;

    protected $fillable = ['trip_id', 'membership_id', 'name', 'starts_on', 'ends_on'];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date'];
    }

    /** @return BelongsTo<Trip, $this> */
    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }
}
