# GitHub Actions

- `ci.yml`: the pull-request gate (frontend and backend checks, changed areas only).
- `deploy.yml`: on every push to `main`, tests, then deploys to a cPanel account with the
  shared deploy action. **Off until the repository opts in** (`DEPLOY_ENABLED`).
- `cloud-vendor.yml`: builds and publishes the prebuilt `vendor/` bundle for cloud agent
  sessions (see AGENTS.md).
- `cloudflare-ranges.yml`: weekly, compares the Cloudflare ranges the auth package trusts
  (when `BHERILA_AUTH_TRUSTED_PROXIES=true`) with Cloudflare's published list.
- `dependency-audit.yml`: weekly `composer audit` and `pnpm audit`, failing on any production
  advisory and on high or critical development ones.

## Deploying

`deploy.yml` uses `bherila/shared-cpanel-deployment`, pinned to a commit, with
`host-profile: linux`. The action's README lists every input and what each guard refuses.

### The host

- The application runs from a **dedicated account** that owns nothing but this site. Its home
  holds the stable application directory `<DEPLOY_DIR>/` and the deployment control tree
  `.deployments/<DEPLOY_DIR>/` (releases, the shared `storage/`, recovery evidence, the lock).
- **nginx** terminates TLS (a self-signed origin certificate behind the CDN) and passes only
  `public/index.php` to the account's own **PHP-FPM** pool, which runs as the account with the
  system PHP 8.5 (`/usr/bin/php`). Any other `.php` path returns 404, and `public/.htaccess`
  is ignored.
- nginx runs as its own user and reaches the account's files only through **POSIX ACLs**:
  traversal of the home and the application directory, and read access to `public/`.
- The database is on the host's loopback address and the cache on a local socket. The deploy
  refuses an `.env` whose `DB_HOST` is anything other than `127.0.0.1`.
- Production configuration is a server-owned file, `DEPLOY_ENV_SOURCE`, copied into each
  release as `.env`. It is never stored in GitHub.
- The **scheduler and queue worker** are lines in the account's own crontab, installed with
  the host. Each calls a host wrapper that does nothing unless the cron gate marker exists.

### What a deploy does

1. Uploads a candidate release beside the live one (`atomic`, `stable-directory`: the
   application path stays a real directory, and `storage/` is shared by every release).
2. Removes the cron gate marker, puts the old release in maintenance, and runs
   `scripts/deploy/quiesce-workers.sh`, which waits for the old queue worker and scheduled
   commands to exit.
3. Installs `.env`, checks the required keys and `env-assert`, runs `migrate --force`, and
   caches config (Artisan under a 2G memory limit).
4. Selects the candidate, then runs `scripts/deploy/grant-web-server-read.sh` while still in
   maintenance: a release renamed into place carries none of nginx's ACLs, and without them
   nginx cannot stat `public/index.php` and every request fails.
5. Brings the release up, puts the cron gate marker back exactly as it was, and checks `/up`
   on the host's own nginx over loopback (`origin-url: https://127.0.0.1`, with the site's
   name as Host and TLS SNI), not through the CDN. The action skips certificate verification
   for that loopback request only. Its temporary web PHP probe is off
   (`verify-web-php: false`) because the vhost executes only `index.php`.

A failure before selection leaves the old release serving. A failed migration leaves it in
maintenance (`failure-policy: maintenance`), because old code against a half-migrated schema
is worse than a maintenance page. Migrations therefore have to be safe under the release
they replace: add defaulted columns; drop or rename only in a later release.

### The cron gate marker

The account crontab holds two lines, tagged `# JOB:<DEPLOY_DIR>-scheduler` and
`# JOB:<DEPLOY_DIR>-queue-worker`, each calling a host wrapper that runs `schedule:run` or
`queue:work --stop-when-empty --max-time=50` only while `~/.config/trips/cron-enabled`
exists. The deploy never writes the crontab (`install-cron: false`); it controls cron only
through that marker (`cron-gate-file`):

- **Pause:** the marker is removed before quiescing.
- **Restore:** after a healthy `up`, the exact file removed is put back. An absent marker is
  never created: if cron was turned off before the deploy, it stays off.
- **Recovery:** a failure that leaves the release in maintenance keeps the marker removed and
  saves it under `.deployments/<DEPLOY_DIR>/recovery/`.

To stop background work by hand (scheduler, queue worker and inbound mail polling), remove
the marker; to resume, recreate it. Never also add deployment-style cron lines: each job would
then run twice, and two inbound pollers would race for the same mailbox.

### One-time setup

1. Prepare the host: the account, its PHP-FPM pool and nginx vhost, the database and the
   server-owned env file named by `DEPLOY_ENV_SOURCE`, and the crontab wrapper lines. The
   deploy never creates `.env` secrets.
2. Generate a dedicated Ed25519 key for this account alone
   (`ssh-keygen -t ed25519 -C deploy@example.test -f deploy_key`) and add its public half to
   the account's `~/.ssh/authorized_keys`. The host's SSH port must accept connections from
   GitHub-hosted runners.
3. Create a GitHub Environment named `prod`. Under **Deployment branches and tags** choose
   **Selected branches and tags** and add `main`. `deploy.yml` runs only on pushes to `main`,
   but a branch can edit its own copy of the workflow; this setting is what keeps a branch
   from the secrets below (see [SECURITY.md](../../SECURITY.md)).
4. Add the secrets and variables below, then set `DEPLOY_ENABLED` to `true`.

### Secrets (environment `prod`)

| Secret | Value |
|---|---|
| `SSH_HOST` | The host's SSH address, e.g. `host.example.test`. |
| `SSH_USERNAME` | The **dedicated application account**, never a shared or administrative login: every write and check runs as this user and relies on its home layout. |
| `SSH_PRIVATE_KEY` | The private half of the dedicated deploy key above, authorized for that account alone. |
| `SSH_KNOWN_HOSTS` | The host's pinned key lines (`ssh-keyscan -H host.example.test`, run from a trusted network, or copied from the host's own `/etc/ssh/ssh_host_*_key.pub`). Host keys are never trusted on first use. |

### Variables (repository or environment)

| Variable | Required | Value |
|---|---|---|
| `DEPLOY_ENABLED` | yes | `true` to deploy. Anything else skips the deploy job. |
| `DEPLOY_DIR` | yes | The application directory under the account home, e.g. `example-laravel`. nginx's document root is `<DEPLOY_DIR>/public`. |
| `SITE_URL` | yes | The site's public `https://` URL, e.g. `https://app.example.test`. `APP_URL` and the Host and TLS name of the loopback health check use it. |
| `DEPLOY_ENV_SOURCE` | yes | A file under the account home, e.g. `.config/example-app/deployment.env` (mode 600), installed as `.env` on every deploy. Edit this file, not the release's `.env`, which the next deploy replaces. |
| `ATOMIC_INITIAL_LIVE_COMMIT` | no | Only when converting an in-place deployment that has no `.deploy-release` marker: the exact commit currently live. Leave it empty when the application directory already carries the marker. |
| `ATOMIC_RECOVERY_RELEASE_ID` | no | Only to finish an interrupted deploy: the release id the failed run printed. Clear it afterwards. |

### Required `.env` keys

The deploy fails before migrating unless the server's `.env` has non-empty values for
`APP_KEY`, `APP_ENV`, `APP_URL`, the `DB_*` connection, `MAIL_MAILER`, `MAIL_FROM_ADDRESS`
and the sign-in client (`OAUTH_PROVIDER`, `OAUTH_PROVIDER_URL`, `OAUTH_CLIENT_ID`,
`OAUTH_CLIENT_SECRET`), and unless `DB_HOST=127.0.0.1`. It sets `APP_ENV=production`,
`APP_DEBUG=false` and `APP_URL` itself. Edit `required-env-keys` and `env-assert` in
`deploy.yml` when the application's needs differ.
