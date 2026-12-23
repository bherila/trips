<?php

namespace App\Domain\Mail;

use App\Domain\Access\Viewer;
use App\Jobs\ReadForwardedEmail;
use App\Models\ForwardedEmail;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Files an email with each trip it was sent to. The trip's private address and a sender who can
 * edit the trip are both needed for it to be read at once; anything else waits for approval.
 */
final class ReceiveEmail
{
    /** Emails read for one trip in a day without anyone asking. */
    public const PER_DAY = 40;

    /** Emails from strangers waiting on one trip. Past this, more are dropped. */
    public const MAX_HELD = 20;

    public function handle(IncomingEmail $email): int
    {
        $filed = 0;
        foreach (Trip::query()->whereIn('mail_token', $email->tokens)->get() as $trip) {
            $filed += $this->file($email, $trip) ? 1 : 0;
        }

        return $filed;
    }

    private function file(IncomingEmail $email, Trip $trip): bool
    {
        $key = hash('sha256', $email->id.'|'.$trip->id);
        if (ForwardedEmail::query()->where('source_key', $key)->exists()) {
            return false;
        }

        $sender = $email->from === '' ? null : User::query()->whereRaw('lower(email) = ?', [$email->from])->first();
        $trusted = $sender !== null && $sender->canLogin() && Viewer::of($sender, $trip)->canEdit();
        if (! $trusted && $trip->emails()->where('status', EmailStatus::Held)->count() >= self::MAX_HELD) {
            return false;
        }
        $allowed = $trusted && RateLimiter::attempt('trip-mail:'.$trip->id, self::PER_DAY, fn (): bool => true, 86400) !== false;

        // Together, so a job that could not be queued leaves no row, and the provider's retry starts again.
        return DB::transaction(function () use ($email, $trip, $key, $sender, $trusted, $allowed): bool {
            $row = ForwardedEmail::query()->createOrFirst(['source_key' => $key], [
                'trip_id' => $trip->id,
                'actor_id' => $trusted ? $sender->id : null,
                'from_address' => $email->from === '' ? 'an unknown sender' : $email->from,
                'subject' => $email->subject,
                'status' => match (true) {
                    $allowed => EmailStatus::Reading,
                    $trusted => EmailStatus::Failed,
                    default => EmailStatus::Held,
                },
                'note' => $trusted && ! $allowed ? 'This trip already had '.self::PER_DAY.' emails today.' : null,
                'content' => ['text' => $email->text, 'sent_at' => $email->sentAt, 'attachments' => $email->attachments],
            ]);
            if ($row->wasRecentlyCreated && $allowed) {
                ReadForwardedEmail::dispatch($row->id);
            }

            return $row->wasRecentlyCreated;
        });
    }
}
