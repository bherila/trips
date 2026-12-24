<?php

namespace App\Jobs;

use App\Domain\Access\Viewer;
use App\Domain\Trips\RideNews;
use App\Mail\RidesMail;
use App\Models\Membership;
use App\Models\Traveler;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Tells one person what changed about their rides on a trip. While one waits, later changes start no
 * other: it compares their rides from before the first change with what they are when it is sent.
 *
 * @phpstan-import-type RideArray from RideNews
 */
final class EmailAboutRides implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** Time for someone to finish what they are changing. */
    public const WAIT_MINUTES = 5;

    /** Emails a day to one person about one trip. */
    public const PER_DAY = 24;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 600];

    /** Seconds after which another may start although this one was lost. */
    public int $uniqueFor = 3600;

    /** @param array<string, RideArray> $before their rides before the first change */
    public function __construct(public readonly int $membershipId, public readonly array $before) {}

    public function uniqueId(): string
    {
        return (string) $this->membershipId;
    }

    public function handle(): void
    {
        $to = Membership::query()->with(['user', 'trip'])->where('ride_emails', true)->find($this->membershipId);
        $traveler = $to === null ? null : Traveler::query()->where('membership_id', $to->id)->first();
        if ($to?->user === null || $traveler === null || ! $to->user->canLogin()) {
            return;
        }
        $changes = RideNews::changes($this->before, RideNews::rides(Viewer::of($to->user, $to->trip), $traveler->id));
        $key = 'ride-emails:'.$to->id;
        if ($changes === [] || RateLimiter::tooManyAttempts($key, self::PER_DAY)) {
            return;
        }
        Mail::to($to->user->email)->send(new RidesMail($to, $changes));
        RateLimiter::hit($key, 86400);
    }
}
