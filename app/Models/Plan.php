<?php

namespace App\Models;

use App\Domain\Plans\PlanKind;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * Something on a trip, for some of its travelers or, with none named, for everyone. Show it only through App\Domain\Plans\PlanPresenter,
 * which removes the confirmation number and price a viewer may not see.
 *
 * `starts_local` and `ends_local` are wall-clock times at `start_zone` and `end_zone`;
 * `starts_at` and `ends_at` are the same moments in UTC, for sorting.
 *
 * @property string $id
 * @property string $trip_id
 * @property PlanKind $kind
 * @property string $title
 * @property Carbon $starts_local
 * @property bool $start_has_time
 * @property string $start_zone
 * @property Carbon $starts_at
 * @property Carbon|null $ends_local
 * @property bool $end_has_time
 * @property string|null $end_zone
 * @property Carbon|null $ends_at
 * @property string|null $start_place
 * @property string|null $end_place
 * @property string|null $provider
 * @property string|null $confirmation
 * @property int|null $price_cents
 * @property string|null $currency
 * @property string|null $notes
 * @property list<string>|null $renters ids of the travelers who rent this car, several while that is not decided
 * @property string|null $part_id the part of the trip someone chose for it, or null while its days and people say
 * @property string|null $follows_plan_id
 * @property string|null $follows_edge
 * @property int|null $follows_minutes
 * @property bool $no_ride_before nobody has to get them to the start of this flight or train
 * @property bool $no_ride_after nor from its end
 * @property-read Trip $trip
 * @property-read Collection<int, Traveler> $travelers
 */
class Plan extends Model
{
    use HasUlids;

    protected $fillable = [
        'trip_id', 'kind', 'title', 'starts_local', 'start_has_time', 'start_zone', 'starts_at', 'ends_local', 'end_has_time', 'end_zone',
        'ends_at', 'start_place', 'end_place', 'provider', 'confirmation', 'price_cents', 'currency', 'notes', 'renters', 'part_id', 'follows_plan_id', 'follows_edge', 'follows_minutes',
        'no_ride_before', 'no_ride_after', 'created_by_id',
    ];

    protected $hidden = ['confirmation', 'price_cents', 'currency'];

    protected $attributes = ['no_ride_before' => false, 'no_ride_after' => false];

    protected function casts(): array
    {
        return [
            'kind' => PlanKind::class,
            'starts_local' => 'datetime',
            'starts_at' => 'datetime',
            'ends_local' => 'datetime',
            'ends_at' => 'datetime',
            'start_has_time' => 'boolean',
            'end_has_time' => 'boolean',
            'renters' => 'array',
            'follows_minutes' => 'integer',
            'no_ride_before' => 'boolean',
            'no_ride_after' => 'boolean',
            'confirmation' => 'encrypted',
        ];
    }

    /** @return BelongsTo<Trip, $this> */
    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    /** @return BelongsToMany<Traveler, $this> */
    public function travelers(): BelongsToMany
    {
        return $this->belongsToMany(Traveler::class, 'plan_travelers');
    }
}
