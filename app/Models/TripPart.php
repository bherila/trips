<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * A stretch of a trip, such as a city or a drive, for some of its travelers or, with none named, for
 * everyone. Add and remove them through App\Domain\Trips\Parts.
 *
 * @property string $id
 * @property string $trip_id
 * @property string $name
 * @property Carbon|null $starts_on null, like ends_on, while nobody has said when
 * @property Carbon|null $ends_on
 * @property-read Trip $trip
 * @property-read Collection<int, Traveler> $travelers
 */
class TripPart extends Model
{
    use HasUlids;

    protected $fillable = ['trip_id', 'name', 'starts_on', 'ends_on'];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date'];
    }

    /** @return BelongsTo<Trip, $this> */
    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    /** @return BelongsToMany<Traveler, $this> */
    public function travelers(): BelongsToMany
    {
        return $this->belongsToMany(Traveler::class, 'trip_part_travelers')->orderBy('travelers.id');
    }

    public function isFor(Traveler $traveler): bool
    {
        return $this->travelers->isEmpty() || $this->travelers->contains('id', $traveler->id);
    }
}
