<?php

namespace App\Domain\Access;

use App\Models\Membership;
use App\Models\MergedTrip;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Inviting, changing and removing the people on a trip or merged trip. */
final class Sharing
{
    /** Most people on one trip or merged trip. */
    public const MAX_MEMBERS = 50;

    public static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public function addOwner(Trip|MergedTrip $subject, User $user): Membership
    {
        return Membership::query()->create([
            'shareable_type' => $subject->getMorphClass(),
            'shareable_id' => $subject->id,
            'user_id' => $user->id,
            'email' => self::normalize($user->email),
            'role' => Role::Owner,
            'joined_at' => now(),
        ]);
    }

    /**
     * An address that belongs to an account here joins at once. Any other waits until someone
     * signs in with it (applyPending).
     */
    public function invite(User $actor, Trip|MergedTrip $subject, string $email, Role $role): Membership
    {
        Viewer::of($actor, $subject)->mustOwn();
        $email = self::normalize($email);
        if ($role === Role::Owner) {
            throw ValidationException::withMessages(['role' => 'A trip has one owner.']);
        }

        return DB::transaction(function () use ($actor, $subject, $email, $role): Membership {
            $subject->newQuery()->whereKey($subject->id)->lockForUpdate()->first();
            $account = User::query()->whereRaw('lower(email) = ?', [$email])->whereNotNull('oauth_subject')->first();
            $members = $subject->memberships()->get();
            if ($members->contains(fn (Membership $m): bool => $m->email === $email || ($account !== null && $m->user_id === $account->id))) {
                throw ValidationException::withMessages(['email' => 'That person is already on this trip.']);
            }
            if ($members->count() >= self::MAX_MEMBERS) {
                throw ValidationException::withMessages(['email' => 'This trip has reached its limit of '.self::MAX_MEMBERS.' people.']);
            }

            return Membership::query()->create([
                'shareable_type' => $subject->getMorphClass(),
                'shareable_id' => $subject->id,
                'user_id' => $account?->id,
                'email' => $email,
                'role' => $role,
                'invited_by_id' => $actor->id,
                'joined_at' => $account === null ? null : now(),
                'invitation_status' => $account === null ? InvitationStatus::Sending : null,
            ]);
        });
    }

    public function changeRole(User $actor, Membership $membership, Role $role): Membership
    {
        Viewer::of($actor, $membership->shareable())->mustOwn();
        if ($membership->role === Role::Owner || $role === Role::Owner) {
            throw ValidationException::withMessages(['role' => 'The owner cannot be changed.']);
        }
        $membership->update(['role' => $role]);

        return $membership;
    }

    /** The owner removes anyone else; anyone else may leave. Their trips leave a merged trip with them. */
    public function remove(User $actor, Membership $membership): void
    {
        $subject = $membership->shareable();
        $viewer = Viewer::of($actor, $subject)->mustSee();
        if ($membership->user_id !== $actor->id) {
            $viewer->mustOwn();
        }
        if ($membership->role === Role::Owner) {
            throw ValidationException::withMessages(['member' => 'The owner cannot leave. Delete the trip instead.']);
        }

        DB::transaction(function () use ($membership, $subject): void {
            if ($subject instanceof MergedTrip && $membership->user_id !== null) {
                foreach ($subject->trips()->with('memberships')->get() as $trip) {
                    if ($trip->owner()?->user_id === $membership->user_id) {
                        $subject->removeTrip($trip);
                    }
                }
            }
            // Read again under a lock: the provider's answer may have landed since it was loaded.
            $current = Membership::query()->lockForUpdate()->find($membership->id);
            $current?->delete();
            $current?->endInvitation();
        });
    }

    /** Bind invitations waiting for an address the identity provider has just proven. */
    public function applyPending(User $user, string $provenEmail): int
    {
        return DB::transaction(function () use ($user, $provenEmail): int {
            $applied = 0;
            $waiting = Membership::query()->where('email', self::normalize($provenEmail))->whereNull('user_id')->lockForUpdate()->get();
            foreach ($waiting as $membership) {
                $already = Membership::query()
                    ->where('shareable_type', $membership->shareable_type)
                    ->where('shareable_id', $membership->shareable_id)
                    ->where('user_id', $user->id)
                    ->exists();
                if ($already) {
                    $membership->delete();

                    continue;
                }
                $membership->update(['user_id' => $user->id, 'joined_at' => now(), 'invitation_status' => null]);
                $applied++;
            }

            return $applied;
        });
    }

    /**
     * People this user already shares something with, to suggest when inviting.
     *
     * @return list<array{name: string, email: string}>
     */
    public function suggestions(User $user): array
    {
        $mine = Membership::query()->where('user_id', $user->id)->limit(500)->get(['shareable_type', 'shareable_id']);
        if ($mine->isEmpty()) {
            return [];
        }

        return array_values(User::query()
            ->whereKeyNot($user->id)
            ->whereIn('id', Membership::query()->select('user_id')->whereNotNull('user_id')->whereIn('shareable_id', $mine->pluck('shareable_id')))
            ->orderBy('name')
            ->limit(50)
            ->get()
            ->map(fn (User $person): array => ['name' => $person->name, 'email' => $person->email])
            ->all());
    }
}
