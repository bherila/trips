<?php

namespace App\Domain\Mail;

use App\Domain\Trips\PostComment;
use App\Models\Comment;
use App\Models\Membership;
use App\Models\PostedReply;
use App\Models\RequestHistory;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Posts an emailed reply as a comment by the person its address belongs to. It must come from their
 * own address, and they must still be able to sign in and open the trip. Anything else is dropped,
 * and nobody is told: an answer would go to whoever wrote the `From`.
 */
final class PostReply
{
    /** Replies one person can post by email, on all trips. */
    public const PER_HOUR = 30;

    public function __construct(private readonly PostComment $post) {}

    public function handle(IncomingReply $reply): int
    {
        $posted = 0;
        $members = Membership::query()->with(['user', 'trip'])->whereIn('reply_token', $reply->tokens)->get();
        if ($members->isEmpty()) {
            RequestHistory::record(null, null, 'mail.reply', 'unknown_address');
        }
        foreach ($members as $membership) {
            $person = $membership->user;
            if ($person === null || $reply->from !== strtolower(trim($person->email)) || ! $person->canLogin()) {
                RequestHistory::record(null, $membership->trip_id, 'mail.reply', 'refused');

                continue;
            }
            $key = hash('sha256', $reply->id.'|'.$membership->id);
            if (PostedReply::query()->whereKey($key)->exists() || Comment::query()->where('source_key', $key)->exists()) {
                RequestHistory::record(null, $membership->trip_id, 'mail.reply', 'duplicate');

                continue;
            }
            if (RateLimiter::attempt('comment-replies:'.$person->id, self::PER_HOUR, fn (): bool => true, 3600) === false) {
                RequestHistory::record(null, $membership->trip_id, 'mail.reply', 'rate_limited');

                continue;
            }
            try {
                $comment = $this->post->handle($person, $membership->trip, $reply->text, $key);
                PostedReply::query()->createOrFirst(['source_key' => $key]);
                if ($comment->wasRecentlyCreated) {
                    $posted++;
                    RequestHistory::record($person->id, $membership->trip_id, 'mail.reply', 'posted', [
                        'from' => $reply->from, 'subject' => $reply->subject, 'sent_at' => $reply->sentAt,
                        'text' => $reply->text, 'comment_id' => $comment->id,
                    ]);
                } else {
                    RequestHistory::record(null, $membership->trip_id, 'mail.reply', 'duplicate');
                }
            } catch (ModelNotFoundException) {
                RequestHistory::record(null, $membership->trip_id, 'mail.reply', 'removed');
            }
        }

        return $posted;
    }
}
