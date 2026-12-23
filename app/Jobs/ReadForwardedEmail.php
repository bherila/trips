<?php

namespace App\Jobs;

use App\Domain\Mail\CannotRead;
use App\Domain\Mail\EmailReader;
use App\Domain\Mail\EmailStatus;
use App\Domain\Mail\SaveBookings;
use App\Models\ForwardedEmail;
use Bherila\GenAiLaravel\Exceptions\GenAiRateLimitException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Reads a forwarded email and puts its bookings on the trip. */
final class ReadForwardedEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Shorter than the queue's retry_after, so one email is never read twice at once. */
    public int $timeout = 270;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public readonly string $emailId) {}

    public function handle(EmailReader $reader, SaveBookings $save): void
    {
        $email = ForwardedEmail::query()->with(['trip', 'actor'])->find($this->emailId);
        if ($email === null || $email->status !== EmailStatus::Reading) {
            return;
        }
        if ($email->actor === null || $email->trip === null) {
            $email->finish(EmailStatus::Failed, 'The person who sent it no longer has an account.');

            return;
        }

        try {
            $save->save($email, $email->actor, $reader->read($email, $email->trip));
        } catch (CannotRead $problem) {
            $email->finish(EmailStatus::Failed, $problem->getMessage());
        } catch (GenAiRateLimitException $limit) {
            if ($this->attempts() >= $this->tries) {
                throw $limit;
            }
            $this->release(max(60, min(600, $limit->retryAfter ?? 60)));
        }
    }

    public function failed(?Throwable $exception): void
    {
        $email = ForwardedEmail::query()->find($this->emailId);
        if ($email?->status === EmailStatus::Reading) {
            $email->finish(EmailStatus::Failed, 'Something went wrong while reading it.');
        }
    }
}
