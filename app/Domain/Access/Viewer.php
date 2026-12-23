<?php

namespace App\Domain\Access;

use App\Models\ForwardedEmail;
use App\Models\Membership;
use App\Models\MergedTrip;
use App\Models\Plan;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * The one place that decides what a user is to a trip or a merged trip.
 *
 * A stranger gets a 404, so nobody learns that a trip exists. A member who may see it but not
 * do something gets a 403. A trip added to a merged trip is readable by that merged trip's
 * members; that never makes them more than viewers of it.
 */
final readonly class Viewer
{
    private function __construct(
        public User $user,
        public Trip|MergedTrip $subject,
        public ?Role $role,
        /** On it by name, not only through a merged trip. Comments and people are for these. */
        public bool $direct,
    ) {}

    public static function of(User $user, Trip|MergedTrip $subject): self
    {
        $membership = Membership::query()
            ->where('shareable_type', $subject->getMorphClass())
            ->where('shareable_id', $subject->id)
            ->where('user_id', $user->id)
            ->first();
        $role = $membership?->role;
        $direct = $role !== null;

        if ($role === null && $subject instanceof Trip && self::sharesMergedTrip($user, $subject)) {
            $role = Role::Viewer;
        }

        return new self($user, $subject, $role, $direct);
    }

    /**
     * The viewers of every trip in a merged trip this user may see, without a query for each.
     * Being on the merged trip makes them at least a viewer of each one.
     *
     * @return array<string, self> keyed by trip id
     */
    public static function ofTripsIn(User $user, MergedTrip $merged): array
    {
        self::of($user, $merged)->mustSee();
        $merged->loadMissing('trips.memberships');

        $viewers = [];
        foreach ($merged->trips as $trip) {
            $mine = $trip->memberships->first(fn (Membership $m): bool => $m->user_id === $user->id);
            $viewers[$trip->id] = new self($user, $trip, $mine->role ?? Role::Viewer, $mine !== null);
        }

        return $viewers;
    }

    /** Whoever may change the trip or merged trip a plan belongs to may change the plan. */
    public static function ofPlan(User $user, Plan $plan): self
    {
        $subject = $plan->trip ?? $plan->mergedTrip;

        return $subject === null ? throw new ModelNotFoundException : self::of($user, $subject);
    }

    public static function ofEmail(User $user, ForwardedEmail $email): self
    {
        return self::of($user, $email->trip ?? throw new ModelNotFoundException);
    }

    public function canEdit(): bool
    {
        return $this->role === Role::Owner || $this->role === Role::Editor;
    }

    public function isOwner(): bool
    {
        return $this->role === Role::Owner;
    }

    public function mustSee(): self
    {
        if ($this->role === null) {
            throw (new ModelNotFoundException)->setModel($this->subject::class, [$this->subject->id]);
        }

        return $this;
    }

    /** Reading or writing comments: only people the trip was shared with by name. */
    public function mustBeOnIt(): self
    {
        $this->mustSee();

        return $this->direct ? $this : throw new AuthorizationException('Comments are for people this trip is shared with.');
    }

    public function mustEdit(): self
    {
        $this->mustSee();

        return $this->canEdit() ? $this : throw new AuthorizationException('You can view this trip but not change it.');
    }

    public function mustOwn(): self
    {
        $this->mustSee();

        return $this->isOwner() ? $this : throw new AuthorizationException('Only the owner can do that.');
    }

    private static function sharesMergedTrip(User $user, Trip $trip): bool
    {
        return DB::table('merged_trip_trip')
            ->join('memberships', 'memberships.shareable_id', '=', 'merged_trip_trip.merged_trip_id')
            ->where('memberships.shareable_type', 'merged')
            ->where('memberships.user_id', $user->id)
            ->where('merged_trip_trip.trip_id', $trip->id)
            ->exists();
    }
}
