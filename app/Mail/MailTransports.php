<?php

namespace App\Mail;

use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoApiTransport;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Mail transports Laravel does not ship. SMTP, SES (`ses-v2`) and the log and array
 * transports are Laravel's own; config/mail.php lists them all. docs/MAIL.md covers choosing.
 */
final class MailTransports
{
    public static function register(): void
    {
        // Brevo's HTTP API. An HTTP client bound in the container (a test's MockHttpClient)
        // is used when present; otherwise each mailer gets a bounded client of its own.
        Mail::extend('brevo', static function (array $config): BrevoApiTransport {
            $key = $config['key'] ?? config('services.brevo.key');
            if (! is_string($key) || $key === '') {
                throw new InvalidArgumentException('The brevo mailer needs BREVO_API_KEY.');
            }

            $client = app()->bound(HttpClientInterface::class)
                ? app(HttpClientInterface::class)
                : HttpClient::create(['timeout' => 15, 'max_redirects' => 0]);

            return new BrevoApiTransport($key, $client);
        });
    }
}
