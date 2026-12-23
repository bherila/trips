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

## Forwarding confirmations

Each trip has an address, `trip-<token>@<TRIP_MAIL_DOMAIN>`, shown to people who can edit it. A
confirmation forwarded there is read by a model and its bookings become plans.

1. The mail provider posts the parsed message to `POST /api/inbound-mail/brevo` with the header
   `Authorization: Bearer <TRIP_MAIL_BREVO_TOKEN>`. Mail for no trip is ignored and not stored. The
   provider retries only on 429, so that is the answer when a message could not be stored.
2. `ReceiveEmail` files one row per message and trip. If the `From` address belongs to someone who
   can edit the trip, it is read right after the webhook is answered; the queue only tries again
   when that fails. Anything else is held until an editor approves it, and is read in that request.
3. `EmailReader` sends the text and up to three PDFs to the model through `bherila/genai-laravel`,
   with the key of the person who forwarded or approved the email. Each person saves their own in
   Settings. Without one, the key for everyone is used, if there is one: an administrator of the
   identity provider saves it in Settings, with a limit on what each person may spend with it in a
   day (UTC). Costs come from the prices in `config/genai.php`; a model without a price is not used
   with that key. With no key, or past the limit, the email waits and says so.
4. `SaveBookings` checks each booking with the plan form's rules, then adds it or updates the plan
   it matches. A new plan is for the travelers the booking names, or else as if its sender had added
   it by hand. Cancellations are reported, never applied. An editor can undo the whole email.

The email's content is encrypted, and deleted once it has been read or dismissed. Rows, and the
content of any email still waiting, go 30 days after their last change (`model:prune`).

To set it up: authenticate the domain with the provider, point its MX records at the provider's
inbound hosts, create an inbound webhook for that domain with the bearer token, and set
`TRIP_MAIL_DOMAIN`, `TRIP_MAIL_BREVO_TOKEN` and `BREVO_API_KEY` (which downloads the PDFs).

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
