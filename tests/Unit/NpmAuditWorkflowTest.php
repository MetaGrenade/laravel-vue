<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * What the `security` workflow audits in npm (ROADMAP-v1.0.0.md, decision 14).
 *
 * Every change is checked for the packages that ship. That leaves out the tools that build and test the site, where four findings (one of
 * them critical) went unseen until a plain `npm audit` was run by hand. So the weekly run, and a run started by hand, also audit every
 * package: but not a push or a pull request, which a finding in a tool it did not touch would turn red.
 */
class NpmAuditWorkflowTest extends TestCase
{
    /** @return array<string, mixed> */
    private function workflow(): array
    {
        $workflow = Yaml::parseFile(base_path('.github/workflows/security.yml'));
        $this->assertIsArray($workflow);

        return $workflow;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function advisorySteps(): array
    {
        $steps = $this->workflow()['jobs']['advisories']['steps'] ?? null;
        $this->assertIsArray($steps);

        return array_values($steps);
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function stepRunning(string $command): array
    {
        $found = [];

        foreach ($this->advisorySteps() as $index => $step) {
            foreach (preg_split('/\R/', (string) ($step['run'] ?? '')) ?: [] as $line) {
                if (trim($line) === $command) {
                    $found[] = [$index, $step];
                }
            }
        }

        $this->assertCount(1, $found, "Exactly one step should run `{$command}`.");

        return $found[0];
    }

    #[Test]
    public function every_change_is_checked_for_the_packages_that_ship(): void
    {
        [, $step] = $this->stepRunning('npm audit --omit=dev --audit-level=high');

        $this->assertArrayNotHasKey('if', $step, 'The check of what ships must run on every change.');
    }

    #[Test]
    public function the_weekly_run_and_a_run_by_hand_also_audit_every_package_but_a_push_or_a_pull_request_does_not(): void
    {
        [$index, $step] = $this->stepRunning('npm audit --audit-level=high');
        [$installed] = $this->stepRunning('npm ci --ignore-scripts');

        $this->assertGreaterThan($installed, $index, 'The packages have to be installed before they are audited.');

        $condition = (string) ($step['if'] ?? '');
        $this->assertStringContainsString("github.event_name == 'schedule'", $condition);
        $this->assertStringContainsString("github.event_name == 'workflow_dispatch'", $condition);
        $this->assertStringNotContainsString('push', $condition);
        $this->assertStringNotContainsString('pull_request', $condition);
        $this->assertStringNotContainsString('&&', $condition, 'An and would narrow it to neither.');
    }

    #[Test]
    public function the_workflow_is_started_each_week_and_by_hand_or_that_step_would_never_run(): void
    {
        $workflow = $this->workflow();
        $triggers = $workflow['on'] ?? $workflow[true] ?? null;

        $this->assertIsArray($triggers);
        $this->assertArrayHasKey('schedule', $triggers);
        $this->assertArrayHasKey('workflow_dispatch', $triggers);
        $this->assertNotEmpty($triggers['schedule'][0]['cron'] ?? null);
    }
}
