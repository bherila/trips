<?php

namespace App\Mail;

use App\Domain\Mail\ReplyAddress;
use App\Models\Comment;
use App\Models\Membership;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Support\Facades\URL;

/** A new comment, to one person on the trip. App\Jobs\EmailAboutComment sends it. */
final class CommentMail extends Mailable
{
    /** The first line when a reply can be posted. ReplyText cuts a reply here, whatever the language. */
    public const REPLY_ABOVE = 'Write your reply above this line.';

    public function __construct(private readonly Comment $comment, private readonly Membership $recipient) {}

    public function envelope(): Envelope
    {
        $reply = ReplyAddress::of($this->recipient);

        return new Envelope(
            from: new Address((string) config('mail.from.address'), $this->author().' via '.config('app.name')),
            replyTo: $reply === null ? [] : [new Address($reply)],
            subject: 'New comment on '.$this->title(),
        );
    }

    public function headers(): Headers
    {
        $thread = 'comments-'.strtolower($this->comment->trip_id).'@'.(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost');

        return new Headers(references: [$thread], text: [
            'In-Reply-To' => '<'.$thread.'>',
            // So that out-of-office replies are not sent back.
            'Auto-Submitted' => 'auto-generated',
            'X-Auto-Response-Suppress' => 'All',
            'List-Unsubscribe' => '<'.$this->stopUrl().'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
    }

    public function content(): Content
    {
        return new Content(text: 'mail.comment', with: [
            'replyAbove' => ReplyAddress::of($this->recipient) === null ? null : self::REPLY_ABOVE,
            'author' => $this->author(),
            'title' => $this->title(),
            'body' => $this->comment->body,
            'url' => route('trips.show', $this->comment->trip_id).'#comments',
            'stopUrl' => $this->stopUrl(),
        ]);
    }

    private function author(): string
    {
        return OneLine::of($this->comment->author->name ?? 'Someone');
    }

    private function title(): string
    {
        return OneLine::of($this->comment->trip->title);
    }

    /** Signed for this person and trip. It works without signing in, and can only turn these emails off. */
    private function stopUrl(): string
    {
        return url(URL::signedRoute('comment-emails.stop', ['member' => $this->recipient->id], absolute: false));
    }
}
