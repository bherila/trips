<?php

namespace App\Domain\Access;

use App\Models\Membership;
use App\Models\Traveler;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The one place that decides what a user is to a trip. For a plan, comment, email or person on it,
 * ask about its trip.
 *
 * A stranger gets a 404, so nobody learns that a trip exists. A member who may see it but not
 * do something gets a 403.
 */
final readonly class Viewer
{
    private function __construct(
        public User $user,
        public Trip $trip,
        public ?Membership $membership,
    ) {}

    public static function of(User $user, Trip $trip): self
    {
        return new self($user, $trip, $trip->memberships()->where('user_id', $user->id)->first());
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
        if ($this->membership === null) {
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
