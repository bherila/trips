<?php

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * The deploy workflow's contract with the shared deploy action, targeting a dedicated account
 * on a plain Linux host (nginx, the account's own PHP-FPM pool, host-owned cron).
 */
final class DeployWorkflowTest extends TestCase
{
    private const ACTION = 'bherila/shared-cpanel-deployment@2c24b93b3056dca98dd78953a487c70b5cbd8971';

    /** @var array<string, mixed> */
    private array $workflow;

    protected function setUp(): void
    {
        $workflow = Yaml::parseFile(dirname(__DIR__, 3).'/.github/workflows/deploy.yml');
        self::assertIsArray($workflow);
        $this->workflow = $workflow;
    }

    public function test_the_template_never_deploys_until_a_repository_opts_in(): void
    {
        $deploy = $this->job('deploy');

        self::assertSame("\${{ vars.DEPLOY_ENABLED == 'true' }}", $deploy['if']);
        self::assertSame(['contents' => 'read'], $this->workflow['permissions']);
        self::assertSame('test', $deploy['needs']);
    }

    public function test_deploys_are_serialised_and_bounded(): void
    {
        $deploy = $this->job('deploy');

        self::assertIsArray($deploy['concurrency']);
        self::assertFalse($deploy['concurrency']['cancel-in-progress']);
        foreach ($this->workflow['jobs'] as $name => $job) {
            self::assertIsArray($job);
            self::assertIsInt($job['timeout-minutes'] ?? null, "job $name has no timeout");
        }
    }

    public function test_every_action_is_pinned_to_a_commit(): void
    {
        foreach ($this->workflow['jobs'] as $name => $job) {
            self::assertIsArray($job);
            foreach ($job['steps'] as $step) {
                if (isset($step['uses'])) {
                    self::assertMatchesRegularExpression('/@[0-9a-f]{40}$/', $step['uses'], "job $name: {$step['uses']}");
                }
            }
        }
    }

    public function test_the_shared_action_deploys_atomically_with_workers_quiesced(): void
    {
        $with = $this->deployStep()['with'];

        self::assertSame('atomic', $with['deployment-mode']);
        self::assertSame('stable-directory', $with['atomic-layout']);
        self::assertSame('storage', $with['persistent-paths']);
        self::assertSame('true', $with['run-migrations']);

        $this->assertExecutableHook($with['quiesce-script']);
    }

    public function test_it_targets_a_plain_linux_host_without_cpanel_assumptions(): void
    {
        $with = $this->deployStep()['with'];

        self::assertSame('linux', $with['host-profile']);
        // The action's default php-binary for linux is the system PHP; a cPanel path must not
        // come back through any input, cron line or hook argument.
        self::assertArrayNotHasKey('php-binary', $with);
        self::assertStringNotContainsString('/opt/cpanel', (string) file_get_contents(dirname(__DIR__, 3).'/.github/workflows/deploy.yml'));
        self::assertArrayNotHasKey('set-php-handler', $with);
        // nginx serves <deploy-dir>/public directly; a cPanel-style webroot symlink would only
        // leave a stray link in the account home.
        self::assertArrayNotHasKey('webroot-symlink', $with);
        // The vhost executes only index.php, so the temporary probe file could never run.
        self::assertSame('false', $with['verify-web-php']);
        // The health check reaches the host's own nginx over loopback, not through the CDN.
        self::assertSame('https://127.0.0.1', $with['origin-url']);
        self::assertSame('${{ secrets.SSH_PRIVATE_KEY }}', $with['ssh-private-key']);
    }

    public function test_host_owned_cron_is_paused_through_its_gate_marker(): void
    {
        $with = $this->deployStep()['with'];

        // The host's crontab calls a wrapper that does nothing unless the marker exists. Without
        // the gate, install-cron false would leave the scheduler and worker running through
        // quiescence and migration; with install-cron true they would run twice.
        self::assertSame('false', $with['install-cron']);
        self::assertMatchesRegularExpression('#^\.config/[A-Za-z0-9._-]+/cron-enabled$#', $with['cron-gate-file']);
        foreach (['cron-lines', 'extra-cron-lines', 'scheduler-log', 'cron-memory-limit'] as $input) {
            self::assertArrayNotHasKey($input, $with, "$input has no effect with host-owned cron");
        }
    }

    public function test_the_web_server_can_read_each_activated_release(): void
    {
        $with = $this->deployStep()['with'];

        $this->assertExecutableHook($with['post-activate-script']);

        $process = new Process(['bash', dirname(__DIR__, 2).'/scripts/grant-web-server-read-test.sh']);
        $process->setTimeout(60);
        $process->run();

        self::assertTrue($process->isSuccessful(), $process->getOutput().$process->getErrorOutput());
        self::assertStringContainsString('read access to public/ only', $process->getOutput());
        self::assertStringContainsString('grant-web-server-read.sh checks passed', $process->getOutput());
    }

    public function test_the_environment_must_carry_the_sign_in_and_mail_settings(): void
    {
        $keys = explode("\n", trim($this->deployStep()['with']['required-env-keys']));

        foreach (['APP_KEY', 'APP_URL', 'MAIL_MAILER', 'OAUTH_PROVIDER', 'OAUTH_PROVIDER_URL', 'OAUTH_CLIENT_ID', 'OAUTH_CLIENT_SECRET'] as $key) {
            self::assertContains($key, $keys);
        }
    }

    public function test_the_quiesce_script_refuses_while_a_worker_is_alive(): void
    {
        $process = new Process(['bash', dirname(__DIR__, 2).'/scripts/quiesce-workers-test.sh']);
        $process->setTimeout(60);
        $process->run();

        self::assertTrue($process->isSuccessful(), $process->getOutput().$process->getErrorOutput());
        self::assertStringContainsString('a live worker of this application stops the deploy', $process->getOutput());
        self::assertStringContainsString('quiesce-workers.sh checks passed', $process->getOutput());
    }

    private function assertExecutableHook(string $hook): void
    {
        $path = dirname(__DIR__, 3).'/'.$hook;
        self::assertFileExists($path);
        self::assertTrue(is_executable($path), $hook.' is not executable');
    }

    /**
     * @return array<string, mixed>
     */
    private function job(string $name): array
    {
        $job = $this->workflow['jobs'][$name] ?? null;
        self::assertIsArray($job);

        return $job;
    }

    /**
     * @return array<string, mixed>
     */
    private function deployStep(): array
    {
        foreach ($this->job('deploy')['steps'] as $step) {
            if (($step['uses'] ?? null) !== null && str_starts_with($step['uses'], self::ACTION)) {
                return $step;
            }
        }

        self::fail('deploy.yml does not use '.self::ACTION);
    }
}
