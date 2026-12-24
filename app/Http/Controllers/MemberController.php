<?php

namespace App\Http\Controllers;

use App\Domain\Access\InvitationStatus;
use App\Domain\Access\Role;
use App\Domain\Access\Sharing;
use App\Domain\Access\TripLinks;
use App\Domain\Access\Viewer;
use App\Domain\Trips\Travelers;
use App\Http\Requests\ChangeRoleRequest;
use App\Http\Requests\InviteRequest;
use App\Jobs\AdmitInvitedPerson;
use App\Mail\SharedWithYouMail;
use App\Models\Membership;
use App\Models\Traveler;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/** Who can open a trip. Who is going is TravelerController's; `index` lists both as one. */
final class MemberController extends Controller
{
    public function __construct(private readonly Sharing $sharing, private readonly Travelers $travelers, private readonly TripLinks $links) {}

    public function index(Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        $viewer = Viewer::of($user, $trip)->mustSee();
        if ($viewer->isOwner()) {
            $this->links->refresh($trip);
        }
        $members = $trip->memberships()->with('user')->orderBy('id')->get()->keyBy('id');
        $people = $trip->travelers->map(fn (Traveler $t): array => self::person($viewer, $t, $members->pull($t->membership_id ?? 0)));

        return response()->json([
            'people' => $people->concat($members->values()->map(fn (Membership $m): array => self::person($viewer, null, $m)))->values(),
            'suggestions' => $viewer->isOwner() ? $this->sharing->suggestions($user) : [],
            'links' => $viewer->isOwner() ? $this->links->waiting($trip)->load('traveler')->map(TripLinkController::present(...)) : [],
        ])->header('Cache-Control', 'no-store');
    }

    /** Invites someone, and says which traveler they are: one already named, a new one, or none. */
    public function store(InviteRequest $request, Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        Viewer::of($user, $trip)->mustOwn();
        $data = $request->validated();
        $membership = DB::transaction(function () use ($user, $trip, $data): Membership {
            $membership = $this->sharing->invite($user, $trip, $data['email'], Role::from($data['role']));
            if (isset($data['traveler_id'])) {
                $this->travelers->link($user, $membership, $data['traveler_id']);
            } elseif (isset($data['traveler_name'])) {
                $this->travelers->add($user, $trip, ['name' => $data['traveler_name'], 'membership_id' => $membership->id]);
            }

            return $membership;
        });
        if ($membership->user_id === null) {
            // The identity provider emails the sign-up link; a second email from here would only confuse.
            AdmitInvitedPerson::dispatch($membership->id, $user->id);
        } else {
            Mail::to($membership->email)->queue(new SharedWithYouMail(
                inviter: $user->name,
                title: $trip->title,
                url: route('trips.show', $trip),
                email: $membership->email,
            ));
        }

        return response()->json(['ok' => true], 201);
    }

    public function update(ChangeRoleRequest $request, Membership $membership, #[CurrentUser] User $user): JsonResponse
    {
        $data = $request->validated();
        $this->sharing->changeRole($user, $membership, Role::from($data['role']));

        return response()->json(['ok' => true]);
    }

    /** Email someone who has not signed in yet once more. */
    public function sendAgain(Membership $membership, #[CurrentUser] User $user): JsonResponse
    {
        Viewer::of($user, $membership->trip)->mustOwn();
        abort_if($membership->user_id !== null, 409, 'That person has already joined.');
        $membership->update(['invitation_status' => InvitationStatus::Sending]);
        AdmitInvitedPerson::dispatch($membership->id, $user->id);

        return response()->json(['ok' => true]);
    }

    public function destroy(Membership $membership, #[CurrentUser] User $user): Response
    {
        $this->sharing->remove($user, $membership);

        return response()->noContent();
    }

    /**
     * Someone on the trip: a traveler, a person who can open it, or both. Addresses are for the
     * owner; everyone else sees names.
     *
     * @return array{traveler_id: string|null, member_id: int|null, name: string, starts_on: string|null, ends_on: string|null, email: string|null, role: string|null, pending: bool, invitation: string|null, me: bool}
     */
    private static function person(Viewer $viewer, ?Traveler $traveler, ?Membership $member): array
    {
        $owner = $viewer->isOwner();

        return [
            'traveler_id' => $traveler?->id,
            'member_id' => $member?->id,
            'name' => $traveler->name ?? $member->user->name ?? ($owner ? $member?->email : null) ?? 'Invited person',
            'starts_on' => $traveler?->starts_on?->format('Y-m-d'),
            'ends_on' => $traveler?->ends_on?->format('Y-m-d'),
            'email' => $owner ? $member?->email : null,
            'role' => $member?->role->value,
            'pending' => $member !== null && $member->user_id === null,
            'invitation' => $owner ? $member?->invitation_status?->value : null,
            'me' => $member?->user_id === $viewer->user->id,
        ];
    }
}
