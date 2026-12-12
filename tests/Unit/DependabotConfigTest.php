<?php

namespace Tests\Unit;

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class DependabotConfigTest extends TestCase
{
    public function test_weekly_updates_cover_composer_npm_and_github_actions(): void
    {
        $parsed = Yaml::parseFile(base_path('.github/dependabot.yml'));

        $this->assertIsArray($parsed);
        $this->assertSame(2, $parsed['version'] ?? null);

        $updates = $parsed['updates'] ?? null;
        $this->assertIsArray($updates);

        $found = [];

        foreach ($updates as $update) {
            $this->assertIsArray($update);

            $ecosystem = $update['package-ecosystem'] ?? null;
            $this->assertIsString($ecosystem);
            $this->assertSame('/', $update['directory'] ?? null);

            $schedule = $update['schedule'] ?? null;
            $this->assertIsArray($schedule);
            $this->assertSame('weekly', $schedule['interval'] ?? null);

            $found[] = $ecosystem;
        }

        foreach (['composer', 'npm', 'github-actions'] as $ecosystem) {
            $this->assertContains($ecosystem, $found);
        }
    }

    public function test_the_tiptap_packages_are_updated_together_in_one_pull_request(): void
    {
        $parsed = Yaml::parseFile(base_path('.github/dependabot.yml'));
        $npm = collect($parsed['updates'])->firstWhere('package-ecosystem', 'npm');

        $this->assertIsArray($npm);
        $patterns = $npm['groups']['tiptap']['patterns'] ?? null;
        $this->assertSame(['@tiptap/*'], $patterns, 'one group names every @tiptap package');

        $package = json_decode((string) file_get_contents(base_path('package.json')), true);
        $tiptap = collect(array_keys(array_merge($package['dependencies'] ?? [], $package['devDependencies'] ?? [])))
            ->filter(fn (string $name) => str_starts_with($name, '@tiptap/'));

        $this->assertNotEmpty($tiptap->all(), 'the project uses the editor packages this group is for');

        // The first group a package matches takes it, so no group written before this one may name an editor package.
        foreach ($npm['groups'] as $name => $group) {
            if ($name === 'tiptap') {
                break;
            }

            foreach ($tiptap as $dependency) {
                foreach ($group['patterns'] as $pattern) {
                    $this->assertFalse(
                        fnmatch($pattern, $dependency),
                        "{$dependency} would be taken by the {$name} group before the tiptap group sees it.",
                    );
                }
            }
        }
    }
}
