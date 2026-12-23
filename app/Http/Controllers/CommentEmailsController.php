<?php

namespace App\Http\Controllers;

use App\Domain\Access\Viewer;
use App\Http\Requests\CommentEmailsRequest;
use App\Models\Membership;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** Whether someone gets emails about a trip's comments: on the trip's page, or from a link in the email. */
final class CommentEmailsController extends Controller
{
    public function update(CommentEmailsRequest $request, Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        Viewer::of($user, $trip)->mustSee()->membership?->update(['comment_emails' => $request->boolean('on')]);

        return response()->json(['ok' => true]);
    }

    /** Only asks: programs that check links open them too. */
    public function ask(string $member): Response
    {
        return self::page(Membership::query()->with('trip')->find((int) $member), false);
    }

    /** The button on that page, or a mail program's own unsubscribe button. */
    public function stop(string $member): Response
    {
        $membership = Membership::query()->with('trip')->find((int) $member);
        $membership?->update(['comment_emails' => false]);

        return self::page($membership, true);
    }

    private static function page(?Membership $membership, bool $stopped): Response
    {
        return response()->view('comment-emails', ['title' => $membership?->trip->title, 'stopped' => $stopped])
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
