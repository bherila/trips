<?php

namespace Tests;

/**
 * Base TestCase for all feature tests.
 *
 * Extends SafeTestCase which enforces SQLite in-memory database usage,
 * ensuring tests never accidentally connect to MySQL (even if .env has credentials).
 *
 * Usage:
 *   - Feature tests should extend this class
 *   - Use RefreshDatabase trait for tests that need a clean database
 *   - Use DatabaseTransactions trait for tests that should rollback changes
 *
 * Example:
 *   class MyFeatureTest extends TestCase
 *   {
 *       use RefreshDatabase;
 *
 *       public function test_something(): void
 *       {
 *           // Database is guaranteed to be SQLite in-memory
 *           $user = User::factory()->create();
 *           // ...
 *       }
 *   }
 */
abstract class TestCase extends SafeTestCase
{
    /**
     * Prepare each feature test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        // Stub Vite so a test that renders a Blade view does not require
        // `public/build/manifest.json`. Without this the backend suite can only
        // pass in a job that has already run `pnpm run build`, which silently
        // couples it to the frontend toolchain.
        $this->withoutVite();
    }
}
