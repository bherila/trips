<?php

namespace App\Domain\Access;

use App\Models\Membership;
use App\Models\Traveler;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The one place that decides what someone is to a trip: a user, or whoever has its link. For a plan,
 * comment, email or person on it, ask about its trip.
 *
 * A stranger gets a 404, so nobody learns that a trip exists. A member who may see it but not
 * do something gets a 403.
 */
final readonly class Viewer
{
    private function __construct(
        /** Null for whoever has the trip's link. */
        public ?User $user,
        public Trip $trip,
        public ?Membership $membership,
    ) {}

    public static function of(User $user, Trip $trip): self
    {
        return new self($user, $trip, $trip->memberships()->where('user_id', $user->id)->first());
    }

    /** Whoever has the trip's link (ShareLink), signed in or not: they may only look. */
    public static function byLink(Trip $trip): self
    {
        return new self(null, $trip, null);
    }

    /** Nobody knows who that is, so they never see confirmation numbers, prices or notes. */
    public function isByLink(): bool
    {
        return $this->user === null;
    }

    public function canEdit(): bool
    {
        return $this->isOwner() || $this->membership?->role === Role::Editor;
    }

    public function isOwner(): bool
    {
        return $this->membership?->role === Role::Owner;
    }

    /** Which of the trip's travelers this person is, if they are going. */
    public function traveler(): ?Traveler
    {
        return $this->membership === null ? null : $this->trip->travelers->firstWhere('membership_id', $this->membership->id);
    }

    public function mustSee(): self
    {
        if ($this->membership === null && ! $this->isByLink()) {
            throw (new ModelNotFoundException)->setModel(Trip::class, [$this->trip->id]);
        }

        return $this;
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
}
