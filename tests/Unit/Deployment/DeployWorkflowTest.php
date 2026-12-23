<?php

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * The deploy workflow's contract with the shared cPanel deploy action. A repository made
 * from this template edits the values; these are the properties it should keep.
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
        self::assertSame('${{ vars.WEBROOT_SYMLINK }}', $with['webroot-symlink']);
        self::assertSame('storage/logs/scheduler.log', $with['scheduler-log']);

        $quiesce = dirname(__DIR__, 3).'/'.$with['quiesce-script'];
        self::assertFileExists($quiesce);
        self::assertTrue(is_executable($quiesce), $with['quiesce-script'].' is not executable');
    }

    public function test_the_environment_must_carry_the_sign_in_and_mail_settings(): void
    {
        $keys = explode("\n", trim($this->deployStep()['with']['required-env-keys']));

        foreach (['APP_KEY', 'APP_URL', 'MAIL_MAILER', 'OAUTH_PROVIDER', 'OAUTH_PROVIDER_URL', 'OAUTH_CLIENT_ID', 'OAUTH_CLIENT_SECRET'] as $key) {
            self::assertContains($key, $keys);
        }
    }

    public function test_a_queue_worker_runs_beside_the_scheduler(): void
    {
        $with = $this->deployStep()['with'];
        $line = trim($with['extra-cron-lines']);

        self::assertStringStartsWith('* * * * * cd "$HOME/${{ vars.DEPLOY_DIR }}" && ', $line);
        // The action refuses an Artisan cron line that does not use its PHP binary.
        self::assertStringContainsString('/opt/cpanel/ea-php'.str_replace('.', '', $with['php-version']).'/root/usr/bin/php artisan queue:work', $line);
        self::assertStringContainsString('--stop-when-empty --max-time=50', $line);
        self::assertStringEndsWith('# JOB:${{ vars.DEPLOY_DIR }}-queue-worker', $line);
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
