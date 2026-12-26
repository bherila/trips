<?php

namespace App\Domain\Mail;

use App\Domain\Access\Viewer;
use App\Models\ForwardedEmail;
use App\Models\RequestHistory;
use App\Models\Trip;
use App\Models\User;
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
        $trips = Trip::query()->whereIn('mail_token', $email->tokens)->get();
        if ($trips->isEmpty()) {
            RequestHistory::record(null, null, 'mail.forward', 'unknown_address');
        }
        foreach ($trips as $trip) {
            $filed += $this->file($email, $trip) ? 1 : 0;
        }

        return $filed;
    }

    private function file(IncomingEmail $email, Trip $trip): bool
    {
        $key = hash('sha256', $email->id.'|'.$trip->id);
        if (ForwardedEmail::query()->where('source_key', $key)->exists()) {
            RequestHistory::record(null, $trip->id, 'mail.forward', 'duplicate');

            return false;
        }

        $sender = $email->from === '' ? null : User::query()->whereRaw('lower(email) = ?', [$email->from])->first();
        $trusted = $sender !== null && $sender->canLogin() && Viewer::of($sender, $trip)->canEdit();
        if (! $trusted && $trip->emails()->where('status', EmailStatus::Held)->count() >= self::MAX_HELD) {
            RequestHistory::record(null, $trip->id, 'mail.forward', 'inbox_full');

            return false;
        }
        $allowed = $trusted && RateLimiter::attempt('trip-mail:'.$trip->id, self::PER_DAY, fn (): bool => true, 86400) !== false;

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
        if (! $row->wasRecentlyCreated) {
            RequestHistory::record(null, $trip->id, 'mail.forward', 'duplicate');

            return false;
        }
        RequestHistory::record($sender->id ?? $trip->created_by_id, $trip->id, 'mail.forward', $row->status->value, [
            'from' => $email->from, 'subject' => $email->subject, 'sent_at' => $email->sentAt,
            'text' => $email->text, 'attachments' => array_column($email->attachments, 'name'), 'note' => $row->note,
        ], $row->id);
        if ($allowed) {
            // Read once the provider has its answer: it is waiting, and gives up on a slow one.
            defer(fn () => app(ReadEmail::class)->orLater($row->id))->always();
        }

        return true;
    }
}
