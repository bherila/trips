<?php

namespace App\Domain\Access;

use App\Domain\Trips\RideNews;
use App\Domain\Trips\Travelers;
use App\Models\Membership;
use App\Models\Traveler;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Inviting, changing and removing the people who can open a trip. */
final class Sharing
{
    /** Most people who can open one trip. */
    public const MAX_MEMBERS = 50;

    public static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public function addOwner(Trip $trip, User $user): Membership
    {
        return Membership::query()->create([
            'trip_id' => $trip->id,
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
    public function invite(User $actor, Trip $trip, string $email, Role $role): Membership
    {
        Viewer::of($actor, $trip)->mustOwn();
        $email = self::normalize($email);
        if ($role === Role::Owner) {
            throw ValidationException::withMessages(['role' => 'A trip has one owner.']);
        }

        return DB::transaction(function () use ($actor, $trip, $email, $role): Membership {
            Trip::query()->whereKey($trip->id)->lockForUpdate()->first();
            $account = User::query()->whereRaw('lower(email) = ?', [$email])->whereNotNull('oauth_subject')->first();
            $members = $trip->memberships()->get();
            if ($members->contains(fn (Membership $m): bool => $m->email === $email || ($account !== null && $m->user_id === $account->id))) {
                throw ValidationException::withMessages(['email' => 'That person is already on this trip.']);
            }
            if ($members->count() >= self::MAX_MEMBERS) {
                throw ValidationException::withMessages(['email' => 'This trip has reached its limit of '.self::MAX_MEMBERS.' people.']);
            }

            return Membership::query()->create([
                'trip_id' => $trip->id,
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
        Viewer::of($actor, $membership->trip)->mustOwn();
        if ($membership->role === Role::Owner || $role === Role::Owner) {
            throw ValidationException::withMessages(['role' => 'The owner cannot be changed.']);
        }
        $membership->update(['role' => $role]);

        return $membership;
    }

    /** The owner removes anyone else; anyone else may leave. They stop being a traveler too. */
    public function remove(User $actor, Membership $membership): void
    {
        $viewer = Viewer::of($actor, $membership->trip)->mustSee();
        if ($membership->user_id !== $actor->id) {
            $viewer->mustOwn();
        }
        if ($membership->role === Role::Owner) {
            throw ValidationException::withMessages(['member' => 'The owner cannot leave. Delete the trip instead.']);
        }

        RideNews::watch($actor, $membership->trip, function () use ($membership): void {
            Travelers::forgetMember($membership);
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
                $already = Membership::query()->where('trip_id', $membership->trip_id)->where('user_id', $user->id)->first();
                if ($already !== null) {
                    // Invited again at another address: the traveler is this same person.
                    if (! Traveler::query()->where('membership_id', $already->id)->exists()) {
                        Traveler::query()->where('membership_id', $membership->id)->update(['membership_id' => $already->id]);
                    }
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
        $trips = Membership::query()->select('trip_id')->where('user_id', $user->id);

        return array_values(User::query()
            ->whereKeyNot($user->id)
            ->whereIn('id', Membership::query()->select('user_id')->whereNotNull('user_id')->whereIn('trip_id', $trips))
            ->orderBy('name')
            ->limit(50)
            ->get()
            ->map(fn (User $person): array => ['name' => $person->name, 'email' => $person->email])
            ->all());
    }
}
