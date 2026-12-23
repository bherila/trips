<?php

namespace App\Jobs;

use App\Domain\Mail\ReadEmail;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Another try at an email that could not be read when it came in. */
final class ReadForwardedEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Shorter than the queue's retry_after, so one email is never read twice at once. */
    public int $timeout = 270;

    /** @var list<int> */
    public array $backoff = [300, 900];

    public function __construct(public readonly string $emailId) {}

    public function handle(ReadEmail $read): void
    {
        $read->handle($this->emailId);
    }

    public function failed(?Throwable $exception): void
    {
        ReadEmail::giveUp($this->emailId);
    }
}
