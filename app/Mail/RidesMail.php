<?php

namespace App\Mail;

use App\Domain\Mail\EmailsAbout;
use App\Domain\Trips\RideNews;
use App\Models\Membership;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * What changed about one person's rides on a trip. App\Jobs\EmailAboutRides sends it.
 *
 * @phpstan-import-type Change from RideNews
 */
final class RidesMail extends Mailable
{
    /** @param non-empty-list<Change> $changes */
    public function __construct(private readonly Membership $recipient, private readonly array $changes) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your rides on '.$this->title().' changed');
    }

    public function headers(): Headers
    {
        return new Headers(text: EmailsAbout::Rides->headers($this->recipient));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.rides', with: [
            'title' => $this->title(),
            'changes' => $this->changes,
            'url' => route('trips.show', $this->recipient->trip_id),
            'stopUrl' => EmailsAbout::Rides->stopUrl($this->recipient),
        ]);
    }

    private function title(): string
    {
        return OneLine::of($this->recipient->trip->title);
    }
}
