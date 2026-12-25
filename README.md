# Trips

Trip itineraries for families: flights, stays and plans for everyone on a trip, side by side, with who is there when and who still needs a ride.

## Features

- Trips with flights, trains, drives, stays, cars, rides and events, in the local time of each place
- Trip dates that follow the plans, unless you set them
- Parts, such as a city or a drive, each with its own days and people, for a trip where people come and go
- What is not decided yet, without a made-up date, until someone turns it into a plan
- A column for each traveler once there is more than one, or one for people who travel together, with shared plans ([docs/ITINERARY.md](docs/ITINERARY.md))
- A place for a ride before and after each flight: someone on the trip, public transit, a rideshare, or anyone else by name
- A link to each flight's status from three days before it leaves
- Sharing by email with view or edit access; comments on every trip
- An email to the driver and the passengers when a ride changes ([docs/MAIL.md](docs/MAIL.md))
- Your own plans in Apple, Google or another calendar ([docs/CALENDAR.md](docs/CALENDAR.md))
- Can be installed on a phone, and works without a connection: read trips, change plans and comment, and it is sent later ([docs/OFFLINE.md](docs/OFFLINE.md))
- Your own AI app can look up and change your trips ([docs/AI_CONNECTION.md](docs/AI_CONNECTION.md))
- Confirmation numbers and prices hidden from viewers unless the owner shows them

## Tech Stack

- **Backend**: Laravel 13 on PHP ^8.5
- **Frontend**: React 19 with TypeScript
- **UI Components**: shadcn-style components backed by Base UI primitives
- **Styling**: Tailwind CSS v4
- **Build**: Vite
- **Database**: SQLite by default for development and tests
- **Package manager**: pnpm for JavaScript dependencies

## Getting Started

### Prerequisites

- PHP 8.5 or higher
- Composer
- Node.js 22.22.2+, 24.15.0+, or 26+
- pnpm 12.23.0
- SQLite

### Installation

1. **Clone the repository**
   ```bash
   git clone https://github.com/bherila/trips.git
   cd trips
   ```

2. **Install dependencies**
   ```bash
   composer install
   pnpm install
   ```

3. **Configure environment**
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```

   The default `.env.example` uses the local SQLite file at
   `database/database.sqlite`.

4. **Initialize the local SQLite database when needed**
   ```bash
   php artisan migrate --database=sqlite --no-interaction
   ```

   Do not run migrations against MySQL or another shared database from this
   template. Tests are configured separately to use SQLite in-memory.

5. **Build assets when needed**
   ```bash
   pnpm run build
   ```

### Development

Run the full local development stack:

```bash
composer dev
```

Or run services separately:

```bash
php artisan serve
pnpm run dev
```

## Project Structure

- `app/` - Laravel application code
- `database/migrations/` - SQLite-compatible migrations
- `resources/js/` - React and TypeScript source
- `resources/js/components/ui/` - shadcn-style UI components
- `resources/css/` - Tailwind CSS entry point
- `tests/` - PHPUnit feature and unit tests

## Validation

### Frontend

```bash
pnpm run type-check
pnpm run lint
pnpm run test
pnpm run build
```

### Backend

```bash
./vendor/bin/pint --test
composer test
```

## Database Safety

Development defaults to SQLite using `database/database.sqlite`.

Tests always use SQLite in-memory. This is enforced in two places:

1. `phpunit.xml` sets `DB_CONNECTION=sqlite` and `DB_DATABASE=:memory:`.
2. `Tests\SafeTestCase` verifies the active test database at runtime.

This prevents tests from accidentally running against a persistent or shared
database.

## Writing Tests

**Feature Tests** (tests that need the Laravel application):

```php
namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MyFeatureTest extends TestCase
{
    use RefreshDatabase;

    public function test_something(): void
    {
        // Your test code here
    }
}
```

**Unit Tests** (pure PHP tests without Laravel):

```php
namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class MyUnitTest extends TestCase
{
    public function test_something(): void
    {
        // Your test code here
    }
}
```

## Secrets

**No real secret value belongs in this repository.** This template is copied into every
new site, so anything committed here propagates by construction — and git history cannot
be retracted, which means a mistake is permanent even after a later commit deletes it.

- `.env.example` is tracked and holds **placeholders only**.
- The real `.env` is untracked, lives on the server, and is excluded from the deploy
  rsync so a deploy can never overwrite it.
- Keep the off-server copy of record in a private secret store that is **not** a git
  repository with a remote. A dotfiles or notes repository that is pushed anywhere is the
  wrong place: a gitignore is one `git add -f` away from failing.

When provisioning a secret on a server, write it server-side and never echo it — pipe
into the target `.env` over ssh rather than printing it. This applies to terminals, CI
logs, and agent transcripts alike.

Two values deserve specific care:

- **`APP_KEY`** decrypts every encrypted column. Rotating it against a populated
  production database renders that data permanently unreadable. There is no recovery
  path, so never run `key:generate` on a live database.
- **OAuth client secrets** are cheap by comparison — regenerate and re-authenticate.
  Back them up for convenience, not because loss is fatal.

## Deployment

`.github/workflows/deploy.yml` deploys to a cPanel account on every push to `main`, after
the test job passes, using the shared atomic deploy action. It is **off until you opt in**
with the `DEPLOY_ENABLED` variable, so the template itself never deploys.

[.github/workflows/README.md](.github/workflows/README.md) covers the one-time setup, the
secrets and variables, the `.env` keys a deploy requires, and the scheduler and queue worker
cron lines the action installs. Two rules worth knowing up front:

- **Migrations must be safe under the previous release.** They run before the new release
  is selected, and a failure leaves the old release in maintenance. Add defaulted columns;
  drop or rename in a later release.
- **Runtime state lives in `storage/`.** Every release shares it. Anything the app writes
  elsewhere in the application directory is replaced on the next deploy.

## License

Private - All rights reserved
