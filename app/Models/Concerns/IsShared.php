<?php

namespace App\Models\Concerns;

use App\Domain\Access\Role;
use App\Models\Comment;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** What a trip and a merged trip have in common: people and comments, which go when it goes. */
trait IsShared
{
    public static function bootIsShared(): void
    {
        static::deleting(function (self $subject): void {
            foreach ($subject->memberships()->lockForUpdate()->get() as $membership) {
                $membership->delete();
                $membership->endInvitation();
            }
            $subject->comments()->delete();
        });
    }

    /** @return MorphMany<Membership, $this> */
    public function memberships(): MorphMany
    {
        return $this->morphMany(Membership::class, 'shareable');
    }

    /** @return MorphMany<Comment, $this> */
    public function comments(): MorphMany
    {
        return $this->morphMany(Comment::class, 'commentable');
    }

    public function owner(): ?Membership
    {
        return $this->memberships->first(fn (Membership $m): bool => $m->role === Role::Owner);
    }

    /** @param Builder<static> $query */
    public function scopeSharedDirectlyWith(Builder $query, User $user): void
    {
        $query->whereHas('memberships', fn (Builder $m) => $m->where('user_id', $user->id));
    }
}
