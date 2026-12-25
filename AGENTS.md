# AGENTS.md

Validation contract: @TESTING.AGENTS.md

For AI coding agents working in this Laravel + React/TypeScript/Vite starter template.

There is one kind of trip. A `Membership` is someone who can open it; a `Traveler` is someone who is going. A person can be either or both. A plan with no travelers is for everyone.

## Operating principle

Make the smallest coherent change that solves the problem. Include adjacent low-risk fixes only when directly relevant. Inspect related files before editing, parallelize independent reads and checks, and run targeted validation during iteration. Avoid unrelated refactors, dependency changes, broad formatting churn, and production builds unless the task requires them.

## Project shape

- **Stack**: Laravel 13 on PHP ^8.5, React 19 + TypeScript, Vite, Tailwind CSS v4.
- **Package manager**: pnpm — never use npm or npx directly.
- **Database**: SQLite only in development and tests (in-memory for tests).
- **Dependency management**: Composer (PHP) + pnpm (JS). Do not mix.
- **Blob storage**: if the app stores user-uploaded files, follow
  [docs/BLOB_STORAGE.md](docs/BLOB_STORAGE.md) — stream through the app rather than
  presigning, keep every local disk root under a deploy `persistent-paths` entry, and reclaim orphans via a
  schema-derived reference map with quarantine. Each rule there records the production
  failure that motivated it.

## Domain rules

- **Access is decided in one place.** Every read and write goes through `App\Domain\Access\Viewer`. A stranger gets a 404, a member who may not do something gets a 403.
- **AI apps go through one list.** What they can do is declared in `App\Api\V1\Operations`, which makes the REST routes, the OpenAPI document and the MCP tools. Handlers reuse the website's Form Requests and domain classes. Read [docs/AI_CONNECTION.md](docs/AI_CONNECTION.md) first.
- **Private details are removed in one place.** Confirmation numbers and prices leave the database only through `App\Domain\Plans\PlanPresenter`. Views, JSON, mail, API and MCP output use its arrays, never a `Plan` model.
- **Comments are posted in one place**, `App\Domain\Trips\PostComment`, which also tells the others by email.
- **Rides change only inside `App\Domain\Trips\RideNews::watch`**, which tells the people on them by email. It also locks the trip, so nothing else has to.
- **A share link needs no sign-in either.** Whoever has a trip's link is `Viewer::byLink`, which can only look and never gets confirmation numbers, prices or notes. Read [docs/SHARING.md](docs/SHARING.md) first.
- **A calendar address needs no sign-in.** `App\Domain\Trips\CalendarFeed` never has confirmation numbers, prices or notes. Read [docs/CALENDAR.md](docs/CALENDAR.md) first.
- **Text people typed goes into a mail header only through `App\Mail\OneLine`.**
- **Times are local to a place.** A plan stores the wall-clock time and the time zone; `starts_at` and `ends_at` are UTC copies for sorting, always written by `PlanTimes`.
- **Pages are Blade, except a trip's days.** React islands (`resources/js/trips`) handle dialogs and comments, then refresh the `#live` region. A trip's days are laid out in the browser: the server decides what there is to show and what a person may see, `days.ts` puts it in days and columns, and `Itinerary.tsx` draws it. Read [docs/ITINERARY.md](docs/ITINERARY.md) first, and change it with the rules.
- The CSP blocks `style="…"`. The side-by-side columns use the classes at the end of `resources/css/app.css`.
- Never commit hostnames, client ids, account ids or other deployment details.

## Commands

```bash
# Setup
composer install && pnpm install
cp .env.example .env && php artisan key:generate
# Do not run migrations unless explicitly requested; see Database Safety.

# Development
composer dev
# Or run services separately:
php artisan serve
pnpm run dev

# Frontend checks
pnpm run type-check
pnpm run lint
pnpm run test
pnpm run build

# Backend checks
./vendor/bin/pint --test
composer analyse   # Larastan, level 7 (phpstan.neon)
composer test      # PHPUnit through ParaTest (--parallel)
```

**Claude Code cloud sessions:** the `SessionStart` hook in `.claude/settings.json` first runs `scripts/cloud/vendor-bundle.sh install`, then `cloud-repo-bootstrap` (installed by the cloud environment's setup script). `vendor-bundle.sh` installs `vendor/` from this repo's prebuilt bundle for the current `composer.lock` (`.github/workflows/cloud-vendor.yml` publishes one per lock to the `cloud-vendor` draft release, from `main` only), and refuses it unless its sha256 matches an immutable Actions artifact from a successful run of that workflow on `main` binding the repository, workflow, ref, commits, lock and bundle name. It stamps `vendor/` so `cloud-repo-bootstrap` sees it already matches the lock; `cloud-repo-bootstrap` then seeds `.env`, sets `APP_KEY`, runs pnpm and prints a `[cloud-repo-bootstrap]` status report. Do not take a clean report as proof that `vendor/` matches `composer.lock`: when a PHP result is surprising, run `scripts/cloud/vendor-bundle.sh verify`, and `scripts/cloud/vendor-bundle.sh install --force` to re-fetch a damaged tree. In the cloud never run `composer install`/`update` against the network and never call `add_repo` for a dependency repository: the cloud GitHub proxy refuses GitHub archive downloads for repositories not attached to the session, and each `add_repo` is a manual permission grant. Only `main` publishes bundles: if `install` finds no bundle for this lock, land the lock on `main`, wait for **Cloud vendor bundle**, and rerun `scripts/cloud/vendor-bundle.sh install --force`; branch runs build read-only and publish nothing. On a `[vendor-bundle]` `REFUSED`, do not set `CLOUD_VENDOR_ALLOW_UNTRUSTED=1` without the user's say-so. Keep the `cloud-vendor` release a draft: publishing it would create a tag and fire release workflows.

**Trust anchor:** the installer trusts bundles only from the literal repository in `scripts/cloud/vendor-bundle.sh` (`REPO`), matched by the fixtures that exercise it. Change them together if the repository is ever renamed.

## Database safety

1. Never run `php artisan migrate` or `php artisan schema:dump` unless the user explicitly requests it.
2. When explicitly requested, use SQLite only: `php artisan migrate --database=sqlite --no-interaction`.
3. For schema dumps: `php artisan schema:dump --database=sqlite` — never use `--prune`.
4. Tests must use SQLite in-memory. Do not configure tests to use any other driver.

## Laravel conventions

- Typed return types on all methods.
- Use Form Requests for validation; do not inline `$request->validate()` in controllers.
- Eager-load relationships; avoid N+1 queries.
- Follow PSR-4 autoloading; keep class files in the directory matching their namespace.

## Security invariants

CI enforces these. Each census prints the fix in its failure message, and every allowlist entry needs a reason.

- **Every write is throttled, in its own bucket.** No `throttle:N,M` without a prefix, which shares one per-user bucket across routes. Every non-GET/HEAD/OPTIONS route, and every export route, carries a named limiter. Routes that send mail, call an AI/LLM service, fan out notifications or export data get a dedicated limiter; reviewers must check this, because the census sees only middleware. Enforced by `tests/Feature/Security/RouteThrottleCensusTest.php`.
- **Input is bounded.** Every `array`/`list` rule has `max:` (or `size:`/`between:`), every date has `after`/`before`, and every year or month key has a range. Cap the span of a from/to window in code. Enforced by `tests/Unit/Security/ValidationBoundsCensusTest.php`.
- **Only `main` ancestry reaches deploy credentials.** A job with an `environment:`, deploy-class secrets or write-class token permissions must do one of three things: run only on push to `main`, gate on `github.ref == 'refs/heads/main'`, or fail closed on `git merge-base --is-ancestor`. Enforced by `tests/Unit/Security/WorkflowCredentialCensusTest.php` (and `CloudVendorProvenanceTest` for vendor bundles). Also restrict each Environment's deployment branches to `main`.
- **Authorize on the relationship, not a role flag.** Policies and visibility scopes check how the user is linked to the record (owner, member, grantee), never a bare `isBuyer()`/`isAdmin()`. There is no census for this yet, so it is a review rule.
- **An MCP server caps JSON-RPC batch size** (refuse or bound a batch before dispatching any of it). `McpHttpSecurityMiddleware` refuses every batch on `/api/v1/mcp`; `tests/Feature/Api/AiConnectionTest.php` checks it.
- **When you fix a security bug class**, check the other applications built from this template, and the template itself, for the same class, and file or fix it there. Port the census when one exists.
- **Trust assumptions** the code relies on but does not verify (for example "the IdP verifies email changes") belong in [SECURITY.md](SECURITY.md).

## React / TypeScript conventions

- Use `interface` for component props.
- Named function declarations for components (not arrow-function const exports).
- Strict TypeScript — no `any` unless unavoidable and commented.
- Import aliases via `@/` where configured in `tsconfig.json`.
- Use existing utility and component abstractions before creating new ones.

## File uploads & image previews

- Inline image previews must gate on `isBrowserRenderableImage()` from
  `resources/js/lib/isBrowserRenderableImage.ts` — never on
  `mime_type.startsWith('image/')`. HEIC/HEIF decode only in Safari and TIFF does not
  decode in Chrome or Firefox, so a prefix check renders a broken `<img>` for most
  users. For non-renderable types, offer a download link instead.
- Upload endpoints must enforce a server-side MIME allowlist in their Form Request
  (e.g. `mimetypes:image/jpeg,image/png,image/gif,image/webp,image/avif` for images).
  Frontend `accept` attributes do not gate storage; import pipelines that store MIME
  types verbatim are another entry route. See the example in
  `app/Services/FileStorageService.php`.

## Context budget

Keep the active context focused on the files relevant to the change. Do not read the full documentation tree or load every config file on every task. Load specific controllers, services, tests, and config for the touched paths only.

## Session rules

- Keep workstation preferences and personal overrides out of committed files; use a local gitignored file if needed.
- Run the changed-area gate from `TESTING.AGENTS.md` before opening a PR or pushing for review.
- For a fresh worktree use `scripts/wt/create.sh <name> [base-ref]` (prints the path; `WORKTREE_ROOT` overrides where it goes), `scripts/wt/bootstrap.sh` to reconcile an existing one, and `scripts/wt/remove.sh <path> [--force]` to remove one. They CoW-clone `vendor/` from the primary checkout, seed `.env` from it, and run `pnpm install --frozen-lockfile --prefer-offline` and `composer install`. Never `npm ci`.
- Use existing worktree wrappers and hooks if present in `.claude/`.
- Prefer the `gh` CLI for all GitHub interactions.
