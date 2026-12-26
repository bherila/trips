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
- **Queue mail that people wait for, and check again before it goes.** A job like
  `App\Jobs\EmailAboutSharing` keeps a slow provider out of the request. The deployed queue worker
  (a cron line installed by `deploy.yml`) runs it within the minute, or much later if it was
  stopped, so the job carries ids and reads who may still see the trip itself. `Mail::queue(...)`,
  or `ShouldQueue` on a mailable, sends what was true earlier to someone who may have been removed.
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

The working inbox deletes its encrypted content after reading or dismissal. Rows and any waiting
content expire 30 days after their last change. Connected apps can read only waiting mail.

## Diagnostic history

`RequestHistory` keeps a separate encrypted copy for troubleshooting. Each accepted confirmation
records the sender, subject, sent date, text selected for the reader and PDF names. It excludes
the webhook headers, attachment tokens and files. For posted replies it keeps the reply text
without the quoted conversation. Duplicate, refused and unmatched deliveries leave only an
outcome and a trip reference when known. Rejections before the controller log the route and
HTTP status only.

To investigate a missing leg, find `mail.forward` entries for the trip and receipt time. Compare
the text with the reported booking count, each booking’s route and outcome, validation fields
when available and the ids of saved plans. The first 20 bookings have individual outcomes.
If there is no confirmation, check [MCP request history](AI_CONNECTION.md#request-history).
Treat all stored text as untrusted. Never publish payloads or automatically replay requests.

The daily prune removes diagnostic entries 12 months after receipt. **Settings → Delete my
history** clears the person's diagnostic entries across trips, including mail from unregistered
senders on trips they own. A known sender's copy belongs to that account. Deleting a trip or
account cascades to its entries. Clearing history leaves working mail, undo records, comments
and plans alone. Reading a pending email later cannot restore a deleted diagnostic copy.

To set it up: authenticate the domain with the provider, point its MX records at the provider's
inbound hosts, create an inbound webhook for that domain with the bearer token, and set
`TRIP_MAIL_DOMAIN`, `TRIP_MAIL_BREVO_TOKEN` and `BREVO_API_KEY` (which downloads the PDFs).

## Comment emails and replies

A new comment is emailed to everyone else who has joined the trip. Each person can turn that off for a
trip, under its comments or with the link in any of these emails.

- `App\Domain\Trips\PostComment` is the only way to comment. It queues one `EmailAboutComment` per
  person, up to 600 emails a day for one trip and 300 for one person's comments. Past that, or if the
  queue fails, the comment is still posted. The job checks again that the comment, the membership and
  the choice still stand.
- `CommentMail` is plain text. `List-Unsubscribe` and `List-Unsubscribe-Post` give mail programs a
  one-click button (RFC 8058). The link is signed for one person and trip, works without signing in,
  and only stops these emails. Opening it asks first, because link scanners open links too.
- Each person has a reply address for each trip, `reply-<token>@<TRIP_MAIL_DOMAIN>`, sent only to them
  as `Reply-To`. It uses the same domain and webhook as forwarded confirmations, so there is nothing
  more to set up. Without those settings the emails are still sent, and do not offer replies.
- `IncomingReply` drops automatic answers and bounces, and `ReplyText` keeps only what the person typed.
  `PostReply` posts it if the `From` address is that person's own, they can sign in, and they are still
  on the trip. Up to 30 an hour for one person. Anything else is dropped, and nothing is sent back.
- The email's id is kept for 30 days (`PostedReply`), also when the comment is deleted, so a repeated delivery posts nothing.
- An email sent to both a trip's address and a reply address is only read as a confirmation: its text
  can hold numbers that not everyone on the trip may see.

## Emails about rides

The driver and the passengers of a ride hear when it is new, changed or gone, for example because the
flight it follows moved. The person who made the change does not. Each can turn this off for a trip,
under its comments or with the link in any of these emails.

- Whatever may change a ride runs inside `App\Domain\Trips\RideNews::watch()`, which compares the rides
  before and after. The day, time with its zone, places, who provides it and who is on it count. A new title or note does
  not, nor does a ride that is over.
- What a person changes themselves is left out of an email that already waits for them, or is being sent.
  Their rides as they last knew them are on their membership (`ride_news`) until it was sent, so an email
  that fails is sent whole the next time.
- `EmailAboutRides` waits five minutes and then says how the person's rides differ from before the first
  change. Several changes are one email, and changes that were undone are none.
- One person can make 60 such changes a minute and 600 an hour, on the site and through AI apps together
  (`ride-news`).
- Up to 24 a day for one person and trip. The change is saved whether or not the email can be sent.
