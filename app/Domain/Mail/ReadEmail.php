<?php

namespace App\Domain\Mail;

use App\Jobs\ReadForwardedEmail;
use App\Models\ForwardedEmail;
use Throwable;

/** Reads a filed email and puts its bookings on the trip, while whoever sent it may be watching. */
final class ReadEmail
{
    public function __construct(private readonly EmailReader $reader, private readonly SaveBookings $save) {}

    /** One try. What the people on the trip can fix ends here; anything else is thrown. */
    public function handle(string $id): void
    {
        $email = ForwardedEmail::query()->with(['trip', 'actor'])->find($id);
        if ($email === null || $email->trip === null || $email->status !== EmailStatus::Reading) {
            return;
        }
        try {
            $actor = $email->actor ?? throw new CannotRead('The person who sent it no longer has an account.');
            $this->save->save($email, $actor, $this->reader->read($email, $email->trip, $actor));
        } catch (CannotRead $problem) {
            $email->finish(EmailStatus::Failed, $problem->getMessage());
        }
    }

    /** For someone who clicked and is waiting for the answer. */
    public function orFail(string $id): void
    {
        try {
            $this->handle($id);
        } catch (Throwable $problem) {
            report($problem);
            self::giveUp($id);
        }
    }

    /** For mail that just came in: nobody is there to try again, so the queue does it later. */
    public function orLater(string $id): void
    {
        try {
            $this->handle($id);
        } catch (Throwable $problem) {
            report($problem);
            ReadForwardedEmail::dispatch($id)->delay(120);
        }
    }

    public static function giveUp(string $id): void
    {
        $email = ForwardedEmail::query()->find($id);
        if ($email?->status === EmailStatus::Reading) {
            $email->finish(EmailStatus::Failed, 'The AI service did not answer. Try again in a few minutes.');
        }
    }
}
