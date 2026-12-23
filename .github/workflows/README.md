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

`deploy.yml` uses `bherila/shared-cpanel-deployment`, pinned to a commit. Its README lists
every input and what each guard refuses. In short, each deploy:

1. uploads a candidate release beside the live one (`atomic`, `stable-directory`: the
   application path stays a real directory, and `storage/` is shared by every release);
2. pauses this application's cron lines, puts the old release in maintenance, and runs
   `scripts/deploy/quiesce-workers.sh`, which waits for the old queue worker and scheduled
   commands to exit;
3. installs `.env` changes, checks the required keys, runs `migrate --force`, and caches config;
4. selects the candidate, brings it up, reinstalls the scheduler and queue worker cron lines,
   and checks `/up` and the PHP version the web server runs.

A failure before selection leaves the old release serving. A failed migration leaves it in
maintenance (`failure-policy: maintenance`), because old code against a half-migrated schema
is worse than a maintenance page. Migrations therefore have to be safe under the release
they replace: add defaulted columns; drop or rename only in a later release.

### One-time setup

1. Create the application directory on the account, its `.env` (from `.env.example`, with
   production values), and the database. The deploy never creates `.env` secrets.
2. Create a GitHub Environment named `prod`. Under **Deployment branches and tags** choose
   **Selected branches and tags** and add `main`. `deploy.yml` runs only on pushes to `main`,
   but a branch can edit its own copy of the workflow; this setting is what keeps a branch
   from the secrets below (see [SECURITY.md](../../SECURITY.md)).
3. Add the secrets and variables below, then set `DEPLOY_ENABLED` to `true`.

### Secrets (environment `prod`)

| Secret | Value |
|---|---|
| `SSH_HOST` | The account's host name, e.g. `host.example.test`. |
| `SSH_USERNAME` | The cPanel account user. |
| `SSH_PRIVATE_KEY` | The private half of a dedicated Ed25519 deploy key (`ssh-keygen -t ed25519 -C deploy@example.test -f deploy_key`; the public half goes in the account's `~/.ssh/authorized_keys`). |
| `SSH_KNOWN_HOSTS` | The host's pinned key lines (`ssh-keyscan -H host.example.test`, run from a trusted network). Host keys are never trusted on first use. |

### Variables (repository or environment)

| Variable | Required | Value |
|---|---|---|
| `DEPLOY_ENABLED` | yes | `true` to deploy. Anything else skips the deploy job. |
| `DEPLOY_DIR` | yes | The application directory under the account home, e.g. `example-laravel`. Never a webroot such as `public_html`. |
| `SITE_URL` | yes | The site's public `https://` URL, e.g. `https://app.example.test`. Health checks and `APP_URL` use it. |
| `WEBROOT_SYMLINK` | no | The account-home name of the site's document root, e.g. `app.example.test`, kept as a symlink to `<DEPLOY_DIR>/public`. A real directory there fails the deploy and is never removed. |
| `ATOMIC_INITIAL_LIVE_COMMIT` | no | Only when converting an existing in-place deployment: the exact commit currently live. |
| `ATOMIC_RECOVERY_RELEASE_ID` | no | Only to finish an interrupted deploy: the release id the failed run printed. Clear it afterwards. |

### Required `.env` keys

The deploy fails before migrating unless the server's `.env` has non-empty values for
`APP_KEY`, `APP_ENV`, `APP_URL`, the `DB_*` connection, `MAIL_MAILER`, `MAIL_FROM_ADDRESS`
and the sign-in client (`OAUTH_PROVIDER`, `OAUTH_PROVIDER_URL`, `OAUTH_CLIENT_ID`,
`OAUTH_CLIENT_SECRET`). It sets `APP_ENV=production`, `APP_DEBUG=false` and `APP_URL`
itself. Edit `required-env-keys` in `deploy.yml` when the application's needs differ, for
example a SQLite database.

### Cron

The action owns two lines in the account crontab, each tagged `# JOB:<DEPLOY_DIR>-…`, and
replaces only lines carrying this application's tags:

- the scheduler (`schedule:run` every minute, logging to `storage/logs/scheduler.log`);
- a queue worker (`queue:work --stop-when-empty --max-time=50` every minute, logging to
  `storage/logs/queue.log`), so queued mail and jobs run without a resident process.

Both use the action's PHP binary and memory limit. Other applications' lines on the same
account are left alone.
