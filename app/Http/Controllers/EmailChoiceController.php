<?php

namespace App\Http\Controllers;

use App\Domain\Access\Viewer;
use App\Domain\Mail\EmailsAbout;
use App\Http\Requests\EmailChoiceRequest;
use App\Models\Membership;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** Whether someone gets emails about a trip's comments, or about their rides: on the trip's page, or from a link in the email. */
final class EmailChoiceController extends Controller
{
    public function update(EmailChoiceRequest $request, Trip $trip, EmailsAbout $about, #[CurrentUser] User $user): JsonResponse
    {
        Viewer::of($user, $trip)->mustSee()->membership?->update([$about->column() => $request->boolean('on')]);

        return response()->json(['ok' => true]);
    }

    /** Only asks: programs that check links open them too. */
    public function ask(string $member, EmailsAbout $about): Response
    {
        return self::page(Membership::query()->with('trip')->find((int) $member), $about, false);
    }

    /** The button on that page, or a mail program's own unsubscribe button. */
    public function stop(string $member, EmailsAbout $about): Response
    {
        $membership = Membership::query()->with('trip')->find((int) $member);
        $membership?->update([$about->column() => false]);

        return self::page($membership, $about, true);
    }

    private static function page(?Membership $membership, EmailsAbout $about, bool $stopped): Response
    {
        return response()->view('email-choice', ['about' => $about->words(), 'title' => $membership?->trip->title, 'stopped' => $stopped])
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
