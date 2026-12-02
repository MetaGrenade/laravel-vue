<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * The guides name settings in backticks (`STRIPE_TIMEOUT`, `APP_URL`). A setting that a guide names and nothing reads is a promise that
 * does nothing: three guides told whoever runs the site to set `APP_TIMEZONE`, which nothing in the application reads (the site runs on
 * UTC), so a site that set it kept its UTC times and nobody was told.
 *
 * Every name that looks like a setting (capitals, with an underscore) in a guide has to be a name the application's own files mention:
 * its configuration, code, scripts, build and container files and the browser suites. The ones that are not are listed here, each with
 * the reason. `docs/ROADMAP-v1.0.0.md` is a plan of what is to come, and the changelog is history, so neither is looked at.
 *
 * (docs/configuration.md has a stricter test of its own: ConfigurationDocsTest.)
 */
class DocsNameRealSettingsTest extends TestCase
{
    /** @var array<string, string> a name a guide may use that the application's files do not mention, and why */
    private const NOT_READ_HERE = [
        'APP_TIMEZONE' => 'Named to say there is no such setting: the site runs on UTC (docs/configuration.md).',
        'STEAM_REDIRECT_URI' => 'Named to say that the setting is gone and what to do with a copy of it (docs/social-login.md).',
        'BCRYPT_ROUNDS' => "Laravel's own, read from the framework's hashing configuration.",
        'SCOUT_PREFIX' => "Laravel Scout's own, read from the package's configuration, which is merged under config/scout.php.",
        'OCTANE_HTTPS' => "Laravel Octane's own: Octane is not installed, and docs/octane.md says what to set when it is.",
        'PHP_CLI_SERVER_WORKERS' => "PHP's own: how many workers `php artisan serve` starts.",
        'METAFORGE_WEBHOOK_URL' => "The Discord bot's own, set in the .env of the bot, which is in another repository.",
    ];

    /**
     * The directories and files whose mention of a name counts as the application knowing it.
     *
     * @var list<string>
     */
    private const CODE = [
        'app', 'bootstrap', 'config', 'database', 'resources', 'routes', 'scripts', 'docker', '.github',
        'tests/e2e', 'tests/a11y', 'tests/lighthouse', 'tests/ttfb',
    ];

    private const NAME = '[A-Z][A-Z0-9]*(?:_[A-Z0-9]+)+';

    /**
     * Every name a guide puts in backticks, with the guides that do.
     *
     * @return array<string, list<string>>
     */
    private function namesInTheGuides(): array
    {
        $guides = Finder::create()->files()->in(base_path('docs'))->name('*.md')->notName('ROADMAP-v1.0.0.md');
        $paths = array_map(fn ($file) => $file->getPathname(), iterator_to_array($guides, false));
        array_push($paths, base_path('README.md'), base_path('CONTRIBUTING.md'));

        $names = [];

        foreach ($paths as $path) {
            preg_match_all('/`('.self::NAME.')(?:=[^`]*)?`/', (string) file_get_contents($path), $matches);

            foreach ($matches[1] as $name) {
                $names[$name][] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $path);
            }
        }

        return array_map(fn (array $files) => array_values(array_unique($files)), $names);
    }

    /**
     * Every name of that shape the application's own files mention.
     *
     * @return array<string, true>
     */
    private function namesInTheCode(): array
    {
        $directories = array_values(array_filter(array_map(base_path(...), self::CODE), is_dir(...)));

        $files = Finder::create()->files()->ignoreDotFiles(false)->exclude(['node_modules', 'vendor', 'build'])->in($directories);
        $root = Finder::create()->files()->ignoreDotFiles(false)->depth(0)->in(base_path())
            ->name(['/^(compose|docker-compose).*\.ya?ml$/', '/^Dockerfile/', 'package.json', 'composer.json', '/^vite\.config\./', '*.mjs', '*.sh']);

        $names = [];

        foreach ([$files, $root] as $finder) {
            foreach ($finder as $file) {
                if (preg_match_all('/'.self::NAME.'/', (string) file_get_contents($file->getPathname()), $matches)) {
                    foreach ($matches[0] as $name) {
                        $names[$name] = true;
                    }
                }
            }
        }

        return $names;
    }

    #[Test]
    public function a_setting_a_guide_names_is_one_the_application_knows(): void
    {
        $known = $this->namesInTheCode();
        $unknown = [];

        foreach ($this->namesInTheGuides() as $name => $guides) {
            if (! isset($known[$name]) && ! isset(self::NOT_READ_HERE[$name])) {
                $unknown[] = $name.' (in '.implode(', ', $guides).')';
            }
        }

        sort($unknown);

        $this->assertSame([], $unknown, "These names are in a guide and nothing in the application mentions them. If it is a setting, the guide promises something that does nothing: fix the guide, or read the setting. If it is not one, or is somebody else's, add it to NOT_READ_HERE with the reason:\n  ".implode("\n  ", $unknown));
    }

    #[Test]
    public function the_names_allowed_to_go_unread_are_still_in_a_guide_and_still_not_read(): void
    {
        $guides = $this->namesInTheGuides();
        $known = $this->namesInTheCode();

        $gone = array_keys(array_diff_key(self::NOT_READ_HERE, $guides));
        $read = array_keys(array_intersect_key(self::NOT_READ_HERE, $known));

        $this->assertSame([], $gone, 'These names are no longer in any guide: take them out of NOT_READ_HERE.');
        $this->assertSame([], $read, 'The application mentions these names now: take them out of NOT_READ_HERE, so the guides are held to them.');
    }
}
