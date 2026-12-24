<?php

namespace App\Domain\Access;

use App\Domain\Trips\Travelers;
use App\Jobs\RevokeTripLink;
use App\Models\Membership;
use App\Models\Traveler;
use App\Models\Trip;
use App\Models\TripLink;
use App\Models\User;
use BWH\Auth\OAuth\Admissions\ApplicationAdmissionsClient;
use BWH\Auth\OAuth\Admissions\ApplicationAdmissionsUnavailable;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationNotPermitted;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationRateLimited;
use BWH\Auth\OAuth\Invitations\ApplicationInviteLinks;
use BWH\Auth\OAuth\Invitations\StoredInviteLinks;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Links an owner shares themselves, by text message say. Whoever uses one first joins the trip with
 * the role the owner chose. Email is still the ordinary way to invite someone (Sharing).
 *
 * The identity provider owns the link, so one link both lets a newcomer sign up and stops working
 * once used. There are two ways onto the trip:
 *
 * - **No account here yet:** they sign up through the link at the provider, which records who used
 *   it. The trip is theirs when they first sign in here (claimFor).
 * - **An account already:** they join from the link's page here (join), which ends the link at the
 *   provider first, so nobody else can use it.
 */
final class TripLinks
{
    /** Most links waiting on one trip. */
    public const MAX_ACTIVE = 20;

    public function __construct(
        private readonly ApplicationInviteLinks $provider,
        private readonly StoredInviteLinks $stored,
        private readonly ApplicationAdmissionsClient $admissions,
        private readonly Travelers $travelers,
    ) {}

    /**
     * `$traveler` says who the link is for: a traveler already named (`id`) or a new one (`name`).
     *
     * @param  array{id?: string|null, name?: string|null}  $traveler
     */
    public function make(User $actor, Trip $trip, Role $role, array $traveler = []): TripLink
    {
        Viewer::of($actor, $trip)->mustOwn();
        abort_if($role === Role::Owner, 422, 'A trip has one owner.');
        abort_if($this->waiting($trip)->count() >= self::MAX_ACTIVE, 422, 'This trip already has '.self::MAX_ACTIVE.' links that nobody has used. Cancel one first.');

        $id = $traveler['id'] ?? null;
        if ($id !== null && ! $trip->travelers()->whereKey($id)->whereNull('membership_id')->exists()) {
            throw ValidationException::withMessages(['traveler_id' => 'That traveler has already joined, or is no longer on this trip.']);
        }

        $made = $this->ask(fn () => $this->provider->createLink(self::subject($actor), ['trip' => $trip->id]));

        try {
            return DB::transaction(fn (): TripLink => TripLink::keepInviteLink($made, [
                'trip_id' => $trip->id, 'role' => $role, 'created_by_id' => $actor->id,
                'traveler_id' => $id ?? (isset($traveler['name']) ? $this->travelers->add($actor, $trip, ['name' => $traveler['name']])->id : null),
            ]));
        } catch (Throwable $failure) {
            // Nobody was given this link, and nothing here would end it later.
            RevokeTripLink::dispatch($made->link->id, $actor->id);

            throw $failure;
        }
    }

    /** @return Collection<int, TripLink> links that still work, or were used by someone who has not opened the trip */
    public function waiting(Trip $trip): Collection
    {
        return TripLink::query()->where('trip_id', $trip->id)->unclaimed()->orderBy('id')->get()
            ->filter(fn (TripLink $link): bool => $link->inviteLinkStatus() !== 'expired')->values();
    }

    /** Learn which links were used, at most once a minute for each trip. */
    public function refresh(Trip $trip): void
    {
        $links = $this->waiting($trip)->where('status', 'active');
        if ($links->isEmpty() || ! Cache::add('trip-links-refreshed:'.$trip->id, true, 60)) {
            return;
        }
        foreach ($links->load('creator')->groupBy('created_by_id') as $theirs) {
            try {
                $this->stored->refresh(self::subject($theirs->firstOrFail()->creator), $theirs);
            } catch (ApplicationInvitationException|InvalidArgumentException|HttpException) {
                // The list is still right about everyone who has joined.
            }
        }
    }

    public function cancel(User $actor, TripLink $link): void
    {
        Viewer::of($actor, $link->trip)->mustOwn();
        $this->exclusively($link, function (TripLink $link): void {
            abort_if($link->joined_at !== null || $this->end($link) === 'used', 409, 'Someone already joined with this link.');
        });
    }

    /** The link a visitor opened, over or not. */
    public function find(#[SensitiveParameter] string $code): ?TripLink
    {
        return TripLink::query()->inviteCode($code)->with(['trip', 'creator'])->first();
    }

    /** Whether it can still bring someone onto the trip. */
    public static function works(TripLink $link): bool
    {
        return $link->inviteLinkStatus() === 'active' && $link->provider_url !== null
            // Someone who lost the trip cannot let others in.
            && Viewer::of($link->creator, $link->trip)->isOwner();
    }

    /** Someone with an account joins from the link's page. */
    public function join(User $user, TripLink $link): void
    {
        $this->exclusively($link, function (TripLink $link) use ($user): void {
            if ($link->trip->memberships()->where('user_id', $user->id)->exists()) {
                return; // On the trip already: the link still works for someone else.
            }
            abort_unless(self::works($link), 410, 'This link was already used or has ended.');
            self::mustHaveRoom($link->trip);
            abort_if($this->end($link) === 'used', 410, 'Someone else just used this link.');
            $this->admit($user, $link);
        });
    }

    /**
     * Give someone who just signed in the trips of the links they used at the provider. Never stops
     * a sign-in: what fails now is tried again the next time they sign in or open the link.
     */
    public function claimFor(User $user): int
    {
        if ($user->oauth_subject === null || ! TripLink::query()->unclaimed()->exists()) {
            return 0;
        }
        $claimed = 0;
        try {
            foreach ($this->admissions->redemptionsFor($user->oauth_subject) as $redemption) {
                $link = TripLink::query()->unclaimed()->where('provider_link_id', $redemption->codeId)->first();
                if ($link === null) {
                    continue;
                }
                $this->exclusively($link, function (TripLink $link) use ($user, &$claimed): void {
                    if ($link->joined_at === null && Viewer::of($link->creator, $link->trip)->isOwner()) {
                        $link->recordInviteLinkStatus('used');
                        self::mustHaveRoom($link->trip);
                        $this->admit($user, $link);
                        $claimed++;
                    }
                });
            }
        } catch (ApplicationAdmissionsUnavailable $unavailable) {
            Log::warning('trip links: could not read who used them', ['reason' => $unavailable->reason]);
        } catch (HttpException $refused) {
            Log::warning('trip links: not claimed', ['user_id' => $user->id, 'reason' => $refused->getMessage()]);
        } catch (Throwable $failure) {
            report($failure);
        }

        return $claimed;
    }

    private function admit(User $user, TripLink $link): void
    {
        DB::transaction(function () use ($user, $link): void {
            Trip::query()->whereKey($link->trip_id)->lockForUpdate()->first();
            $email = Sharing::normalize($user->email);
            // Invited by email as well: one person, one membership.
            $existing = $link->trip->memberships()->where(fn ($query) => $query->where('user_id', $user->id)
                ->orWhere(fn ($pending) => $pending->whereNull('user_id')->where('email', $email)))->first();
            if ($existing === null) {
                $existing = Membership::query()->create([
                    'trip_id' => $link->trip_id, 'user_id' => $user->id, 'email' => $email,
                    'role' => $link->role, 'invited_by_id' => $link->created_by_id, 'joined_at' => now(),
                ]);
            } elseif ($existing->user_id === null) {
                $existing->update(['user_id' => $user->id, 'joined_at' => now(), 'invitation_status' => null]);
            }
            if (! Traveler::query()->where('membership_id', $existing->id)->exists()) {
                Traveler::query()->whereKey($link->traveler_id)->whereNull('membership_id')->update(['membership_id' => $existing->id]);
            }
            $link->forceFill(['joined_user_id' => $user->id, 'joined_at' => now(), 'status' => 'used'])->save();
        });
    }

    private static function mustHaveRoom(Trip $trip): void
    {
        abort_if($trip->memberships()->count() >= Sharing::MAX_MEMBERS, 409, 'This trip has reached its limit of '.Sharing::MAX_MEMBERS.' people.');
    }

    /** End the link at the provider: `revoked`, or `used` when someone was first. */
    private function end(TripLink $link): string
    {
        return $this->ask(fn (): string => $this->stored->cancel($link, self::subject($link->creator)));
    }

    /**
     * One person at a time, each seeing what the one before did.
     *
     * @param  Closure(TripLink): void  $work
     */
    private function exclusively(TripLink $link, Closure $work): void
    {
        try {
            Cache::lock('trip-link:'.$link->id, 60)->block(10, function () use ($link, $work): void {
                $current = TripLink::query()->with(['trip', 'creator'])->find($link->id);
                abort_if($current === null, 410, 'This link was already used or has ended.');
                $work($current);
            });
        } catch (LockTimeoutException) {
            throw new HttpException(409, 'Someone is using this link right now. Try again.');
        }
    }

    private static function subject(User $user): string
    {
        return $user->oauth_subject ?? throw new HttpException(403, 'Your account cannot make links.');
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $request
     * @return T
     */
    private function ask(Closure $request): mixed
    {
        try {
            return $request();
        } catch (ApplicationInvitationException $failure) {
            if (! $failure instanceof ApplicationInvitationNotPermitted && ! $failure instanceof ApplicationInvitationRateLimited) {
                Log::warning('trip links: the provider refused', ['error' => $failure->error->value]);
            }

            throw match (true) {
                $failure instanceof ApplicationInvitationNotPermitted => new HttpException(403, 'You cannot invite new people right now. Someone who already uses '.config('app.name').' can still be added by email.', $failure),
                $failure instanceof ApplicationInvitationRateLimited => new HttpException(429, 'Too many links for now. Try again later.', $failure),
                default => new HttpException(503, 'Links are not available right now. Try again later.', $failure),
            };
        }
    }
}
