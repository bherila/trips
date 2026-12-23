<?php

namespace App\Http\Controllers;

use App\Domain\Access\InvitationStatus;
use App\Domain\Access\Role;
use App\Domain\Access\Sharing;
use App\Domain\Access\Viewer;
use App\Jobs\AdmitInvitedPerson;
use App\Mail\SharedWithYouMail;
use App\Models\Membership;
use App\Models\MergedTrip;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Mail;

final class MemberController extends Controller
{
    public function __construct(private readonly Sharing $sharing) {}

    public function tripIndex(Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        return $this->index($trip, $user);
    }

    public function mergedIndex(MergedTrip $merged, #[CurrentUser] User $user): JsonResponse
    {
        return $this->index($merged, $user);
    }

    public function tripStore(Request $request, Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        return $this->store($request, $trip, $user);
    }

    public function mergedStore(Request $request, MergedTrip $merged, #[CurrentUser] User $user): JsonResponse
    {
        return $this->store($request, $merged, $user);
    }

    public function update(Request $request, Membership $membership, #[CurrentUser] User $user): JsonResponse
    {
        $viewer = Viewer::of($user, $membership->shareable())->mustOwn();
        $data = $request->validate(['role' => ['required', 'in:editor,viewer']]);
        $membership = $this->sharing->changeRole($user, $membership, Role::from($data['role']));

        return response()->json(self::present($membership->load('user'), $viewer));
    }

    /** Email someone who has not signed in yet once more. */
    public function sendAgain(Membership $membership, #[CurrentUser] User $user): JsonResponse
    {
        $viewer = Viewer::of($user, $membership->shareable())->mustOwn();
        abort_if($membership->user_id !== null, 409, 'That person has already joined.');
        $membership->update(['invitation_status' => InvitationStatus::Sending]);
        AdmitInvitedPerson::dispatch($membership->id, $user->id);

        return response()->json(self::present($membership->load('user'), $viewer));
    }

    public function destroy(Membership $membership, #[CurrentUser] User $user): Response
    {
        $this->sharing->remove($user, $membership);

        return response()->noContent();
    }

    private function index(Trip|MergedTrip $subject, User $user): JsonResponse
    {
        $viewer = Viewer::of($user, $subject)->mustBeOnIt();

        return response()->json([
            'members' => $subject->memberships()->with('user')->orderBy('id')->get()->map(fn (Membership $m): array => self::present($m, $viewer))->values(),
            'suggestions' => $viewer->isOwner() ? $this->sharing->suggestions($user) : [],
        ])->header('Cache-Control', 'no-store');
    }

    private function store(Request $request, Trip|MergedTrip $subject, User $user): JsonResponse
    {
        $viewer = Viewer::of($user, $subject)->mustOwn();
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:254'],
            'role' => ['required', 'in:editor,viewer'],
        ]);
        $membership = $this->sharing->invite($user, $subject, $data['email'], Role::from($data['role']));
        if ($membership->user_id === null) {
            // The identity provider emails the sign-up link; a second email from here would only confuse.
            AdmitInvitedPerson::dispatch($membership->id, $user->id);
        } else {
            Mail::to($membership->email)->queue(new SharedWithYouMail(
                inviter: $user->name,
                title: $subject->title,
                url: $subject instanceof Trip ? route('trips.show', $subject) : route('merged.show', $subject),
                email: $membership->email,
            ));
        }

        return response()->json(self::present($membership->load('user'), $viewer), 201);
    }

    /**
     * Addresses are for the owner; everyone else sees names.
     *
     * @return array{id: int, name: string, email: string|null, role: string, pending: bool, invitation: string|null, me: bool}
     */
    private static function present(Membership $membership, Viewer $viewer): array
    {
        return [
            'id' => $membership->id,
            'name' => $membership->user->name ?? ($viewer->isOwner() ? $membership->email : 'Invited person'),
            'email' => $viewer->isOwner() && $membership->user !== null ? $membership->email : null,
            'role' => $membership->role->value,
            'pending' => $membership->user_id === null,
            'invitation' => $viewer->isOwner() ? $membership->invitation_status?->value : null,
            'me' => $membership->user_id === $viewer->user->id,
        ];
    }
}
