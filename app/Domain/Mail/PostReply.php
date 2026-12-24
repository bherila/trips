<?php

namespace App\Domain\Mail;

use App\Domain\Trips\PostComment;
use App\Models\Comment;
use App\Models\Membership;
use App\Models\PostedReply;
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
        foreach (Membership::query()->with(['user', 'trip'])->whereIn('reply_token', $reply->tokens)->get() as $membership) {
            $person = $membership->user;
            if ($person === null || $reply->from !== strtolower(trim($person->email)) || ! $person->canLogin()) {
                continue;
            }
            $key = hash('sha256', $reply->id.'|'.$membership->id);
            if (PostedReply::query()->whereKey($key)->exists() || Comment::query()->where('source_key', $key)->exists()
                || RateLimiter::attempt('comment-replies:'.$person->id, self::PER_HOUR, fn (): bool => true, 3600) === false) {
                continue;
            }
            try {
                $posted += $this->post->handle($person, $membership->trip, $reply->text, $key)->wasRecentlyCreated ? 1 : 0;
                PostedReply::query()->createOrFirst(['source_key' => $key]);
            } catch (ModelNotFoundException) {
                // They were removed from the trip a moment ago.
            }
        }

        return $posted;
    }
}
