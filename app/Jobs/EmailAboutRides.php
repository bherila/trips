<?php

namespace App\Jobs;

use App\Domain\Trips\RideNews;
use App\Mail\RidesMail;
use App\Models\Membership;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Tells one person what changed about their rides on a trip. While one waits, later changes start no
 * other: it compares their rides as they last knew them (Membership::$ride_news) with what they are when
 * it is sent.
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

    public function __construct(public readonly int $membershipId) {}

    public function uniqueId(): string
    {
        return (string) $this->membershipId;
    }

    public function handle(): void
    {
        $to = Membership::query()->with(['user', 'trip'])->find($this->membershipId);
        if ($to === null) {
            return;
        }
        [$changes, $known] = RideNews::take($to);
        $key = 'ride-emails:'.$to->id;
        if ($changes === [] || $to->user === null || ! $to->ride_emails || ! $to->user->canLogin() || RateLimiter::tooManyAttempts($key, self::PER_DAY)) {
            return;
        }
        try {
            Mail::to($to->user->email)->send(new RidesMail($to, $changes));
        } catch (Throwable $problem) {
            RideNews::putBack($to, $known);
            throw $problem;
        }
        RateLimiter::hit($key, 86400);
    }
}
