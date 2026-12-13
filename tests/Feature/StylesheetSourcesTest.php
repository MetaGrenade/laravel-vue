<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The stylesheet is built from the project's own files and from nothing a machine happens to hold.
 *
 * `resources/css/app.css` had `@source '../../storage/framework/views/*.php'`, which tells Tailwind to read the compiled Blade views too. They
 * are made when a page is first drawn, by `view:cache` and by `artisan optimize`, so the stylesheet depended on what had run on the machine
 * that built it: the same source gave 26,124 bytes gzipped on a clean checkout (what CI and the Docker image build) and 29,119 in a checkout
 * where the site and its tests had run, because the compiled views of Laravel's own error pages and mail templates carry hundreds of classes
 * the site never uses (docs/bundle-budget.md). The views the site draws are in `resources/views`, which Tailwind already reads.
 */
class StylesheetSourcesTest extends TestCase
{
    private const STYLESHEET = 'resources/css/app.css';

    /**
     * @return list<string>
     */
    private function sources(): array
    {
        $css = (string) file_get_contents(base_path(self::STYLESHEET));

        preg_match_all('/^\s*@source\s+(?:not\s+)?[\'"]([^\'"]+)[\'"]\s*;/m', $css, $found);

        return $found[1];
    }

    #[Test]
    public function the_scan_sees_the_sources_it_is_meant_to(): void
    {
        // A scan that reads nothing passes for ever: the stylesheet names the pagination views of the framework.
        $this->assertContains(
            '../../vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
            $this->sources(),
        );
    }

    #[Test]
    public function the_stylesheet_does_not_read_files_that_the_site_makes_while_it_runs(): void
    {
        $made = array_values(array_filter(
            $this->sources(),
            fn (string $path): bool => preg_match('#(^|/)(storage|bootstrap/cache|public)(/|$)#', $path) === 1,
        ));

        $this->assertSame(
            [],
            $made,
            "These @source lines make the stylesheet depend on what has run on the machine that builds it, so the same code gives a bigger file here than in CI:\n".implode("\n", $made),
        );
    }
}
