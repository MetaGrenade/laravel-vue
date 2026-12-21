<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * How CI runs the front-end unit tests and reports coverage (docs/development.md, "Front-end unit tests" and "Coverage").
 *
 * Both figures are reports, like Lighthouse: they are written into the summary of the run and kept as an artefact, and no number fails a
 * job. Only one job measures PHP coverage, because a coverage driver slows every test it runs.
 */
class CoverageWorkflowTest extends TestCase
{
    /** @return array<string, mixed> */
    private function yaml(string $path): array
    {
        $parsed = Yaml::parseFile(base_path($path));
        $this->assertIsArray($parsed);

        return $parsed;
    }

    /** @return list<array<string, mixed>> */
    private function steps(string $job): array
    {
        $steps = $this->yaml('.github/workflows/tests.yml')['jobs'][$job]['steps'] ?? null;
        $this->assertIsArray($steps, "The tests workflow should have a `{$job}` job.");

        return array_values($steps);
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function stepThat(array $steps, callable $matches, string $what): array
    {
        $found = array_filter($steps, $matches);
        $this->assertCount(1, $found, "Exactly one step should {$what}.");

        return [array_key_first($found), reset($found)];
    }

    /** @param  list<array<string, mixed>>  $steps */
    private function assertKeepsArtefact(array $steps, string $name, string $path): void
    {
        [, $upload] = $this->stepThat($steps, fn (array $step) => str_starts_with((string) ($step['uses'] ?? ''), 'actions/upload-artifact@'), 'upload an artefact');

        $this->assertSame('always()', $upload['if'] ?? null, 'The report is kept for a failed run too, when it says most.');
        $this->assertSame($name, $upload['with']['name'] ?? null);
        $this->assertSame($path, $upload['with']['path'] ?? null);
    }

    #[Test]
    public function the_front_end_unit_tests_run_with_coverage_in_a_job_of_their_own(): void
    {
        $steps = $this->steps('vitest');

        [$installed] = $this->stepThat($steps, fn (array $step) => trim((string) ($step['run'] ?? '')) === 'npm ci', 'install the Node packages');
        [$tested, $run] = $this->stepThat($steps, fn (array $step) => trim((string) ($step['run'] ?? '')) === 'npm run test:unit:coverage', 'run the unit tests');

        $this->assertGreaterThan($installed, $tested);
        $this->assertArrayNotHasKey('if', $run);
        $this->assertKeepsArtefact($steps, 'js-coverage', 'coverage/js');

        $scripts = json_decode((string) file_get_contents(base_path('package.json')), true)['scripts'] ?? [];
        $this->assertSame('vitest run', $scripts['test:unit'] ?? null);
        $this->assertSame('vitest run --coverage', $scripts['test:unit:coverage'] ?? null);
    }

    #[Test]
    public function the_front_end_coverage_is_written_where_the_job_reads_it_and_fails_nothing(): void
    {
        $config = (string) file_get_contents(base_path('vitest.config.ts'));

        $this->assertStringContainsString("provider: 'v8'", $config);
        $this->assertStringContainsString("reportsDirectory: 'coverage/js'", $config);
        $this->assertStringContainsString("'json-summary'", $config, 'The summary of the run is written from coverage-summary.json.');
        $this->assertStringNotContainsString('thresholds', $config, 'Coverage is a report: no figure fails the job.');
    }

    #[Test]
    public function the_sqlite_job_measures_php_coverage_with_pcov_and_keeps_the_report(): void
    {
        $steps = $this->steps('ci');

        [, $setup] = $this->stepThat($steps, fn (array $step) => ($step['uses'] ?? null) === './.github/actions/setup-app', 'set up the application');
        $this->assertSame('pcov', $setup['with']['coverage'] ?? null);

        [, $run] = $this->stepThat($steps, fn (array $step) => str_contains((string) ($step['run'] ?? ''), '--coverage-clover'), 'run the suite with coverage');
        $command = (string) $run['run'];

        // `artisan test` starts PHPUnit in a process of its own, which would not get the -d.
        $this->assertStringContainsString('php -d pcov.directory=app vendor/bin/phpunit --configuration=phpunit.coverage.xml', $command);

        // With coverage the suite needs more than phpunit.xml allows, and phpunit.xml's ini beats a -d: the run reads a copy that allows more.
        $limit = '<ini name="memory_limit" value="512M"/>';
        $raised = '<ini name="memory_limit" value="2G"/>';
        $this->assertStringContainsString($limit, (string) file_get_contents(base_path('phpunit.xml')), 'The copy for coverage replaces this exact line.');
        $this->assertStringContainsString("sed 's#{$limit}#{$raised}#' phpunit.xml > phpunit.coverage.xml", $command);
        $this->assertStringContainsString("grep -q '{$raised}' phpunit.coverage.xml", $command, 'A replacement that matched nothing must fail the job.');
        $this->assertStringContainsString('--coverage-text=coverage/php/summary.txt', $command);
        $this->assertStringNotContainsString('--min', $command, 'Coverage is a report: no figure fails the job.');

        $this->assertKeepsArtefact($steps, 'php-coverage', 'coverage/php');
    }

    #[Test]
    public function no_other_job_pays_for_a_coverage_driver(): void
    {
        $action = $this->yaml('.github/actions/setup-app/action.yml');
        $this->assertSame('none', $action['inputs']['coverage']['default'] ?? null);

        $setupPhp = array_values(array_filter($action['runs']['steps'], fn (array $step) => str_starts_with((string) ($step['uses'] ?? ''), 'shivammathur/setup-php@')));
        $this->assertSame('${{ inputs.coverage }}', $setupPhp[0]['with']['coverage'] ?? null);

        $measured = [];

        foreach (['tests', 'stability', 'lint', 'security'] as $workflow) {
            foreach ($this->yaml(".github/workflows/{$workflow}.yml")['jobs'] as $name => $job) {
                foreach ($job['steps'] ?? [] as $step) {
                    $driver = $step['with']['coverage'] ?? 'none';

                    if ($driver !== 'none') {
                        $measured[] = "{$workflow}/{$name}";
                    }
                }
            }
        }

        $this->assertSame(['tests/ci'], $measured);
    }

    #[Test]
    public function the_reports_are_not_committed(): void
    {
        $this->assertContains('/coverage', preg_split('/\R/', (string) file_get_contents(base_path('.gitignore'))) ?: []);
    }
}
