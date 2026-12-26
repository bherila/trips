# Security assumptions

What this template trusts and does not verify itself. Each entry names the code that makes the
assumption, so a change to that code is a prompt to revisit the entry. The invariants CI
enforces are listed under "Security invariants" in [AGENTS.md](AGENTS.md). An app built from
this template adds its own entries here, such as what its identity provider verifies, and
removes any that no longer hold.

## Deployment

- **Only `main` can deploy, provided the repository settings say so.** `deploy.yml` runs on
  `push` to `main` alone, and `WorkflowCredentialCensusTest` keeps every credentialed job
  that way. But workflow files are part of the branch: anyone who can push a branch can edit
  them there, and the census cannot see that. The real control is a repository setting: the
  `prod` Environment's **Deployment branches** must be restricted to `main`, and pushes to
  `main` must be restricted to its maintainers.
- **The deploy host is the one whose key was pinned.** The shared deploy action connects only
  to a host whose key is in `SSH_KNOWN_HOSTS`, so it is only as trustworthy as the machine
  that captured that entry with `ssh-keyscan`.
- **The deploy action is the code pinned in `deploy.yml`.** It runs with the deploy key, which
  reaches every application on the account, so it is pinned to a full commit SHA rather than
  a tag, and `DeployWorkflowTest` keeps every action in that workflow pinned the same way.
  Moving the pin is a review of the action's diff, not a version bump.
- **Cloud vendor bundles come from `main`.** `scripts/cloud/vendor-bundle.sh` installs a bundle
  only if it matches an immutable Actions artifact from a successful `cloud-vendor.yml` run
  on `main`. Stopping a branch workflow from *writing* the release (as opposed to its asset
  being refused) depends on the repository's "Workflow permissions" setting and rulesets,
  as `cloud-vendor.yml` explains.

## Signed URLs

- **`APP_KEY` stays secret.** The `local` disk sets `serve => true`, so the framework registers
  `GET` and `PUT storage/{path}`, which accept any URL signed with `APP_KEY`. Whoever holds an
  unexpired signed URL can read or write that path; nothing checks the session.
- **The web server bounds upload size.** The signed `PUT storage/{path}` route reads the whole
  request body and writes it to the signed path. The app imposes no size limit and no
  throttle (it is the one entry in `RouteThrottleCensusTest`'s allowlist), so the server's
  request-body limit is the only cap.

## Requests

- **The client IP is the TCP peer unless a proxy is trusted.** By default nothing is trusted,
  so `$request->ip()`, and every guest rate-limit bucket keyed on it, is the address of
  whatever connects to PHP. Behind Cloudflare, `BHERILA_AUTH_TRUSTED_PROXIES=true` makes the
  auth package trust `X-Forwarded-For` (and `-Proto`) only from Cloudflare's published ranges,
  which `cloudflare-ranges.yml` compares with Cloudflare's list weekly. Behind any other proxy,
  name it in `TRUSTED_PROXIES`: trusting too broadly lets any client choose its own IP.
- **Production serves HTTPS and sets `SESSION_SECURE_COOKIE=true`.** `config/session.php`
  reads the cookie's `secure` flag from that variable and `.env.example` leaves it unset, so
  without it the session cookie is also sent over plain HTTP. Cookies are `http_only` and
  `same_site=lax` by default.

## Saved trips

- **Whoever can use a signed-in browser can read the trips saved in it**, also after the session has ended.
  Signing out deletes them. Someone removed from a trip keeps their copy until that browser next
  connects. See [docs/OFFLINE.md](docs/OFFLINE.md).

## Forwarded email

- **A trip's address is a secret, and `From` is only a hint.** Anyone can write any `From`, and the
  provider's webhook documents no SPF, DKIM or DMARC verdict, so the app does not claim to have
  checked one. Someone who knows both a trip's address and an editor's email address can have an
  email read as that editor's. What that gets them is bounded: plans on that one trip, 40 emails a
  day, nothing deleted, all of it shown and undoable. An editor can replace the address.
- **An email's text can try to steer the model.** The model has one tool, which reports bookings, and
  sees one email and the trip's title, travelers, destination and dates. Its answer is validated like
  form input and saved with the rights of the person who sent or approved the email.
- **The webhook's bearer token stays secret.** Whoever holds it can post mail as anyone, to trips
  whose address they know.
- **A reply address is a secret too.** It is random (130 bits), belongs to one person on one trip, and is
  sent only to them. Someone who learns it, for example from a forwarded email, and also writes that
  person's address as `From`, can post comments as them on that trip: up to 30 an hour, visible to
  everyone on it, and deletable. It ends when the person leaves the trip.
- **A "stop these emails" link works for whoever holds it.** It is signed with `APP_KEY`, needs no sign-in
  and does not expire. It can only turn off one person's emails about comments, or about their rides, for one trip.
- **A calendar address is a secret.** Whoever has it can read one person's plans on one trip without signing
  in: titles, times, places and providers, but no confirmation numbers, prices or notes. Calendar services
  keep it, and it is in the web server's access log. The person can replace it or turn it off, and it ends
  when they leave the trip. See [docs/CALENDAR.md](docs/CALENDAR.md).
- **A share link is a secret, and shows a trip to whoever has it.** Without signing in they see who is going,
  every plan with its times and places, and what is not decided, but no confirmation numbers, prices, notes,
  comments or email addresses. Everyone on the trip, also someone who can only view it, can make the link, pass it
  on and turn it off. It does not expire, and it still works for someone who left the trip. It is in the web server's
  access log. See [docs/SHARING.md](docs/SHARING.md).
- **The identity provider says who is an administrator.** `SiteAdmin` asks it on each use, and takes no
  answer as a no; the provider answers only for clients it lists for that. An administrator can change
  the AI key for everyone and its daily limit, and gets no access to anyone's trips.
- **The daily limit is an estimate.** It is checked before each email and counted afterwards from the
  tokens the AI service reports, so emails read at the same moment can pass it. The hard limit is the
  one set on the key at the AI service.
- **A connected AI app acts as the person who approved it**, within the scopes they approved and never
  beyond their own rights. It sees what they see, and its maker receives it. Settings disconnects it.
- **An email or comment can try to steer a connected AI app.** This site labels that text as data, but
  the app decides what to do with it, and it may hold tools for other services. What it could do here is
  bounded: change trips the person can edit and post comments as them, within the write limits. It
  cannot share or delete a trip. It gets the text only of emails nobody has read, and is told to ask
  the person before using one from somebody who cannot edit the trip.
- **An app names itself.** The consent page shows the address the browser returns to, which is what
  identifies the app; the name does not.
- **The AI provider sees forwarded emails.** Keys people add are encrypted with `APP_KEY` and never
  sent back to a browser.

## Diagnostic history

Diagnostic payloads can contain private travel details, including confirmation numbers. They are
encrypted with the application key and excluded from serialization. No web, API, shared link or MCP
read endpoint serves them. Anyone with database and application key access can read them. Treat
them as untrusted private data. [Mail](docs/MAIL.md#diagnostic-history) describes deletion and retention.

## Identity

Sign-in goes through the identity provider (`bherila/auth-laravel`'s relying-party
controller; [docs/IDENTITY.md](docs/IDENTITY.md)). What that trusts the provider for:

- **The `sub` claim is immutable and unique per provider instance.** Accounts are found by
  (`OAUTH_PROVIDER`, `sub`) and nothing else, so a provider that reused a subject would hand
  one person's account to another. `OAUTH_PROVIDER` is chosen once per provider instance and
  never changed.
- **`email_verified: true` means the provider proved the address.** With
  `BHERILA_AUTH_OAUTH_REQUIRE_VERIFIED_EMAIL=true` (the default here) only such an address
  signs in, and anything the application keys on an address, such as accepting an
  invitation, relies on it. An address never adopts an existing account: a collision is a
  409 until an operator links the two with `oauth:bind-subject`.
- **The provider ends access the application cannot see.** A person the provider disables
  or ungrants keeps an existing session here until `BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED`
  is on, after which `RequireActiveProviderSession` ends it on the next request.
- **Accounts confer no authority by existing.** The provider admits whoever it vouches for,
  so a new account gets no role; the first account is not an administrator.
