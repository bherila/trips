<?php

namespace App\Jobs;

use App\Mail\CommentMail;
use App\Models\Comment;
use App\Models\Membership;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;

/** Tells one person about one comment. What was true when it was posted is checked again. */
final class EmailAboutComment implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 600];

    public function __construct(public readonly int $commentId, public readonly int $membershipId) {}

    public function handle(): void
    {
        $comment = Comment::query()->with(['author', 'trip'])->find($this->commentId);
        $to = $comment === null ? null : Membership::query()->with('user')->where('trip_id', $comment->trip_id)->where('comment_emails', true)->find($this->membershipId);
        if ($comment === null || $to?->user === null || $to->user_id === $comment->author_id || ! $to->user->canLogin()) {
            return;
        }
        Mail::to($to->user->email)->send(new CommentMail($comment, $to));
    }
}
