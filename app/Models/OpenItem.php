<?php

namespace App\Models;

use App\Domain\Plans\PlanKind;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Something on a trip that nobody has decided yet, such as where to stay, for some of its travelers or,
 * with none named, for everyone. Change it only through App\Domain\Trips\OpenItems.
 *
 * @property string $id
 * @property string $trip_id
 * @property string $title
 * @property PlanKind|null $kind the plan it will be, if that is known
 * @property string|null $notes
 * @property string|null $part_id the part of the trip it is about
 * @property-read Trip $trip
 * @property-read Collection<int, Traveler> $travelers
 */
class OpenItem extends Model
{
    use HasUlids;

    protected $fillable = ['trip_id', 'title', 'kind', 'notes', 'part_id'];

    protected function casts(): array
    {
        return ['kind' => PlanKind::class];
    }

    /** @return BelongsTo<Trip, $this> */
    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    /** @return BelongsToMany<Traveler, $this> */
    public function travelers(): BelongsToMany
    {
        return $this->belongsToMany(Traveler::class, 'open_item_travelers')->orderBy('travelers.id');
    }
}
