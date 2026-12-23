<?php

namespace Tests\Feature\Mail;

use Illuminate\Mail\Transport\SesV2Transport;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoApiTransport;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Tests\TestCase;

final class MailTransportsTest extends TestCase
{
    public function test_the_brevo_mailer_sends_through_the_brevo_api(): void
    {
        $requests = [];
        $this->app->instance(HttpClientInterface::class, new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = compact('method', 'url', 'options');

            return new MockResponse('{"messageId":"<id@example.test>"}', ['http_code' => 201]);
        }));
        config(['services.brevo.key' => 'test-brevo-key', 'mail.from.address' => 'hello@example.test']);

        $this->assertInstanceOf(BrevoApiTransport::class, Mail::mailer('brevo')->getSymfonyTransport());
        Mail::mailer('brevo')->raw('Hello', fn ($message) => $message->to('person@example.test')->subject('Hi'));

        $this->assertCount(1, $requests);
        $this->assertSame('POST', $requests[0]['method']);
        $this->assertSame('https://api.brevo.com/v3/smtp/email', $requests[0]['url']);
        $this->assertContains('api-key: test-brevo-key', $requests[0]['options']['headers']);
        $this->assertStringContainsString('person@example.test', (string) $requests[0]['options']['body']);
    }

    public function test_the_brevo_mailer_refuses_to_start_without_a_key(): void
    {
        config(['services.brevo.key' => null]);

        $this->expectException(InvalidArgumentException::class);
        Mail::mailer('brevo')->getSymfonyTransport();
    }

    public function test_the_ses_mailer_uses_the_ses_v2_api(): void
    {
        config(['services.ses.key' => 'test', 'services.ses.secret' => 'test']);

        $this->assertInstanceOf(SesV2Transport::class, Mail::mailer('ses')->getSymfonyTransport());
    }
}
