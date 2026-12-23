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
    /** @var array{private: string, public: string}|null one ephemeral OAuth signing pair per test process */
    private static ?array $oauthSigningKeys = null;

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

        // Passport validates bearer tokens with real keys; generate one pair per process
        // rather than one per test.
        if (self::$oauthSigningKeys === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            $this->assertNotFalse($key);
            $this->assertTrue(openssl_pkey_export($key, $privateKey));
            $this->assertIsString($privateKey);
            $details = openssl_pkey_get_details($key);
            $this->assertIsArray($details);
            self::$oauthSigningKeys = ['private' => $privateKey, 'public' => (string) $details['key']];
        }
        config(['passport.private_key' => self::$oauthSigningKeys['private'], 'passport.public_key' => self::$oauthSigningKeys['public']]);
    }
}
