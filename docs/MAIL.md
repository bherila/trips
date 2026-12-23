# Mail

The application sends mail for invitations, notifications and anything else it promises
people. Sending is pluggable: `MAIL_MAILER` picks one of the mailers in `config/mail.php`, and
nothing in application code names a provider.

## Choosing a sender

| `MAIL_MAILER` | Use it for | Settings |
|---|---|---|
| `log` | Development. Messages go to the log, nothing is sent. | none |
| `array` | Tests (`.env.testing`). | none |
| `smtp` | The hosting account's own mail server, or any SMTP relay. | `MAIL_HOST`, `MAIL_PORT`, `MAIL_SCHEME`, `MAIL_USERNAME`, `MAIL_PASSWORD` |
| `brevo` | Brevo's HTTP API (`symfony/brevo-mailer`, registered in `App\Mail\MailTransports`). | `BREVO_API_KEY` |
| `ses` | Amazon SES through its v2 API, using the AWS SDK the application already has for S3. | `SES_ACCESS_KEY_ID`, `SES_SECRET_ACCESS_KEY`, `SES_REGION`, each falling back to the `AWS_*` key |

Every sender also needs `MAIL_FROM_ADDRESS` (and `MAIL_FROM_NAME`) on a domain it is allowed
to send for. `deploy.yml` refuses to deploy without `MAIL_MAILER` and `MAIL_FROM_ADDRESS`.

- **An HTTP API sender (Brevo, SES) over SMTP** where the host allows outbound HTTPS but
  throttles or blocks outbound SMTP, which shared hosting often does.
- **Authenticate the sending domain** before the first real message: SPF and DKIM records for
  the provider, and a DMARC policy. Unauthenticated mail from a new domain lands in spam, and
  invitations that never arrive look like a broken application.
- **Give the sender its own credential.** For SES, an IAM user limited to `ses:SendEmail` and
  `ses:SendRawEmail` (`SES_*`), rather than the S3 user. For Brevo, an API key used by this
  application alone, so it can be revoked without touching anything else.
- **Queue mail that people wait for.** `Mail::to(...)->queue(...)`, or `ShouldQueue` on the
  mailable, keeps a slow provider out of the request. The deployed queue worker (a cron line
  installed by `deploy.yml`) sends it within the minute.
- **Throttle every route that sends mail** with a dedicated named limiter (AGENTS.md, Security
  invariants). Invitations especially: each one emails an address someone else typed.
- **Failover** is a mailer too: point `MAIL_MAILER=failover` at a list such as
  `['brevo', 'smtp']` in `config/mail.php` when one provider's outage should not stop mail.

Invitations to people with no account are sent by the identity provider, not by this
application (docs/IDENTITY.md); the application's own mail is everything after that.

## Receiving replies (pattern, not shipped)

Some applications let people answer a notification by replying to it: a comment on a list,
a message to the person who invited them. The template ships no inbound code; when an
application needs it, build it on this pattern:

1. **A reply address per conversation.** Send with `Reply-To: reply+<token>@inbound.example.test`,
   where the token is random (at least 128 bits), stored hashed, and maps to exactly one
   conversation and one intended sender. It expires, and can be revoked. Never put a record id
   or an address in the token.
2. **The provider posts inbound mail to a webhook.** Verify the provider's signature (or a
   secret in the URL compared in constant time) before reading anything, bound the body size,
   and answer quickly; process the message from the queue. The route gets its own limiter,
   and the census allowlist only if its sender retries on 429.
3. **Check the sender.** The `From` address must be the token's intended sender, compared
   after normalising (trim, lower-case), and the provider's SPF/DKIM verdict must pass. A
   forwarded reply from anyone else is dropped, not attributed.
4. **Strip the quoted text.** Keep only the new part of the reply: cut at the first quote
   header ("On ... wrote:"), at lines starting with `>`, and at a signature delimiter
   (`-- `), and prefer the `text/plain` part. Store what is kept as plain text, never as HTML.
5. **Treat it as untrusted input.** The same validation, bounds and authorization as the
   equivalent web form; the token proves which conversation, not that the person may still
   write to it.
