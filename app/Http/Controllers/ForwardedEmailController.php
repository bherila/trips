<?php

namespace App\Http\Controllers;

use App\Domain\Access\Viewer;
use App\Domain\Mail\EmailStatus;
use App\Domain\Mail\ReadEmail;
use App\Domain\Mail\SaveBookings;
use App\Domain\Mail\TripAddress;
use App\Models\ForwardedEmail;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class ForwardedEmailController extends Controller
{
    /** Read an email from someone else, or try one again. Its plans are saved as this person's. */
    public function read(ForwardedEmail $email, ReadEmail $read, #[CurrentUser] User $user): JsonResponse
    {
        Viewer::of($user, $email->trip)->mustEdit();
        $mine = DB::transaction(function () use ($email, $user): bool {
            $email = ForwardedEmail::query()->lockForUpdate()->findOrFail($email->id);
            $free = $email->canBeRead();
            if ($free) {
                $email->fill(['status' => EmailStatus::Reading, 'actor_id' => $user->id, 'note' => null])->touch();
            }

            return $free;
        });
        if ($mine) {
            $read->orFail($email->id);
        }

        return response()->json(['ok' => true]);
    }

    public function undo(ForwardedEmail $email, SaveBookings $save, #[CurrentUser] User $user): JsonResponse
    {
        Viewer::of($user, $email->trip)->mustEdit();
        $save->undo($email, $user);

        return response()->json(['ok' => true]);
    }

    /** A new address for the trip, for when the old one got around. The old one stops working. */
    public function newAddress(Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        Viewer::of($user, $trip)->mustEdit();
        $trip->forceFill(['mail_token' => TripAddress::newToken()])->save();

        return response()->json(['ok' => true]);
    }

    /** Stop showing it. The row stays a while, so the same delivery repeated is not read again. */
    public function dismiss(ForwardedEmail $email, #[CurrentUser] User $user): Response
    {
        Viewer::of($user, $email->trip)->mustEdit();
        DB::transaction(fn () => ForwardedEmail::query()->lockForUpdate()->findOrFail($email->id)->finish(EmailStatus::Dismissed, null));

        return response()->noContent();
    }
}
