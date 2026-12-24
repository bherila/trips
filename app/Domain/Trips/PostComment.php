<?php

namespace App\Domain\Trips;

use App\Domain\Access\Viewer;
use App\Jobs\EmailAboutComment;
use App\Models\Comment;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;

/** The one way to comment on a trip. Everyone else on it gets an email, unless they turned that off. */
final class PostComment
{
    /** Emails a day about one trip's comments, and about one person's. Past this, comments are still posted. */
    public const EMAILS_PER_TRIP = 600;

    public const EMAILS_PER_PERSON = 300;

    /**
     * @param  string  $body  valid under CommentRequest
     * @param  string|null  $sourceKey  the email it came from, or the browser's id for it; a repeat returns the first comment
     */
    public function handle(User $actor, Trip $trip, string $body, ?string $sourceKey = null): Comment
    {
        Viewer::of($actor, $trip)->mustSee();
        $data = ['author_id' => $actor->id, 'body' => $body];
        $comment = $sourceKey === null
            ? $trip->comments()->create($data)
            : $trip->comments()->createOrFirst(['source_key' => $sourceKey], $data);
        if ($comment->wasRecentlyCreated) {
            // The comment is posted whether or not anyone can be told about it.
            rescue(fn () => $this->tellTheOthers($comment, $actor, $trip));
        }

        return $comment->setRelation('author', $actor);
    }

    private function tellTheOthers(Comment $comment, User $actor, Trip $trip): void
    {
        $others = $trip->memberships()->whereNotNull('user_id')->where('user_id', '!=', $actor->id)->where('comment_emails', true)->pluck('id');
        $limits = ['comment-emails:trip:'.$trip->id => self::EMAILS_PER_TRIP, 'comment-emails:person:'.$actor->id => self::EMAILS_PER_PERSON];
        foreach ($limits as $key => $most) {
            if ($others->isEmpty() || RateLimiter::attempts($key) + $others->count() > $most) {
                return;
            }
        }
        foreach (array_keys($limits) as $key) {
            RateLimiter::increment($key, 86400, $others->count());
        }
        Queue::bulk($others->map(fn (int $id): EmailAboutComment => new EmailAboutComment($comment->id, $id))->all());
    }
}
