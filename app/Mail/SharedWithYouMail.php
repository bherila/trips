<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

final class SharedWithYouMail extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly string $inviter,
        public readonly string $title,
        public readonly string $url,
        public readonly string $email,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: OneLine::of("{$this->inviter} shared \"{$this->title}\" with you"));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.shared-with-you');
    }
}
