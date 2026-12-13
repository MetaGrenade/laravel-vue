<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * docs/theming.md tells whoever rebrands the site where a colour is written out and so is not reached by changing the tokens. It was
 * written by reading the code, and it missed places: the landscape along the bottom of the sign-in pages and the 404 page still drew the
 * old blue and gold after a trial rebrand, the loading bar and the editor's drop line were an indigo of their own, and the guide said the
 * admin charts read `--chart-1` to `--chart-5` when nothing does (they read two `--vis-*` colours, one of them a green).
 *
 * This holds the guide to the code. Every file in the application that writes out a colour with some colour in it (not a grey) has to be
 * in the guide's table of written-out colours, or be one of the few listed here as not the brand. A colour added later is then noticed
 * by the test, not by the next person to rebrand.
 */
class ThemingGuideTest extends TestCase
{
    /** Where the application's own colours are written. */
    private const DIRECTORIES = ['app', 'config', 'resources', 'routes'];

    /** Below this a colour is a grey (a shade of the neutral scale or a black shadow) and is not looked at. */
    private const MIN_SATURATION = 0.2;

    /**
     * The files that write out a colour that is not the brand, so a rebrand leaves it alone, and why.
     *
     * @var array<string, string>
     */
    private const NOT_THE_BRAND = [
        'resources/js/components/ui/alert/index.ts' => 'The green and amber of the success and warning alerts.',
        'resources/js/components/ui/button/index.ts' => 'The green of the success button.',
        'resources/views/mail/brand.blade.php' => 'The green and red of the success and error buttons in an email.',
        'resources/views/maintenance.blade.php' => 'The greys of the maintenance page (Tailwind\'s gray-900 on gray-50).',
    ];

    private const GUIDE = 'docs/theming.md';

    private function guide(): string
    {
        return (string) file_get_contents(base_path(self::GUIDE));
    }

    /** The part of the guide that lists the written-out colours. */
    private function table(): string
    {
        $guide = $this->guide();
        $start = strpos($guide, '### Where a colour is written twice');
        $end = strpos($guide, "\n## ", (int) $start);

        $this->assertNotFalse($start, 'The guide has lost its section on colours that are written out.');
        $this->assertNotFalse($end);

        return substr($guide, $start, $end - $start);
    }

    /**
     * Each file that writes out a colour with some colour in it, with the first such colour in it.
     *
     * @return array<string, string>
     */
    private function filesWritingAColour(): array
    {
        $finder = Finder::create()->files()->in(array_map('base_path', self::DIRECTORIES))
            ->name(['*.css', '*.vue', '*.ts', '*.js', '*.php', '*.svg', '*.html']);

        $files = [];

        foreach ($finder as $file) {
            $colour = $this->firstColourIn((string) file_get_contents($file->getPathname()));

            if ($colour !== null) {
                $files[str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1))] = $colour;
            }
        }

        ksort($files);

        return $files;
    }

    /**
     * The first colour with some colour in it that the text writes out: `#5346e8`, `rgb(20 24 36 / .4)`, `hsl(264 70% 52%)` (and Tailwind's
     * arbitrary-value form of it, with underscores), or one of Tailwind's numbered colours (`bg-indigo-500`).
     */
    private function firstColourIn(string $text): ?string
    {
        if (preg_match('/\b(?:bg|text|border|ring|from|to|via|fill|stroke|shadow|outline|divide|decoration|accent|caret|placeholder)-(?:red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose)-\d{2,3}\b/', $text, $match) === 1) {
            return $match[0];
        }

        $found = [];

        preg_match_all('/(?<![&\w-])#([0-9a-fA-F]{6})\b/', $text, $hex, PREG_OFFSET_CAPTURE);
        foreach ($hex[0] as $i => [$written, $offset]) {
            $found[$offset] = [$written, $this->saturationOfRgb(hexdec(substr($hex[1][$i][0], 0, 2)), hexdec(substr($hex[1][$i][0], 2, 2)), hexdec(substr($hex[1][$i][0], 4, 2)))];
        }

        preg_match_all('/rgba?\(\s*(\d{1,3})[\s_,]+(\d{1,3})[\s_,]+(\d{1,3})/', $text, $rgb, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($rgb as $m) {
            $found[$m[0][1]] = [$m[0][0].')', $this->saturationOfRgb((int) $m[1][0], (int) $m[2][0], (int) $m[3][0])];
        }

        preg_match_all('/hsla?\(\s*(\d{1,3})[\s_,]+(\d{1,3})%[\s_,]+(\d{1,3})%/', $text, $hsl, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($hsl as $m) {
            $found[$m[0][1]] = [$m[0][0].')', (int) $m[2][0] / 100];
        }

        ksort($found);

        foreach ($found as [$written, $saturation]) {
            if ($saturation >= self::MIN_SATURATION) {
                return $written;
            }
        }

        return null;
    }

    private function saturationOfRgb(int|float $r, int|float $g, int|float $b): float
    {
        [$r, $g, $b] = [$r / 255, $g / 255, $b / 255];
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);

        if ($max === $min) {
            return 0.0;
        }

        $lightness = ($max + $min) / 2;

        return ($max - $min) / ($lightness > 0.5 ? 2 - $max - $min : $max + $min);
    }

    #[Test]
    public function every_file_that_writes_a_colour_out_is_in_the_guide_or_is_not_the_brand(): void
    {
        $table = $this->table();
        $missing = [];

        foreach ($this->filesWritingAColour() as $path => $colour) {
            if (! array_key_exists($path, self::NOT_THE_BRAND) && ! str_contains($table, '`'.$path.'`')) {
                $missing[] = "{$path} writes {$colour}";
            }
        }

        $this->assertSame([], $missing, 'These files write a colour out, and '.self::GUIDE.' does not say so. Add each to its table of written-out colours ("Where a colour is written twice"), or, if it is not the brand (a success green, a grey), to NOT_THE_BRAND in this test and to the guide\'s sentence on colours that stay.');
    }

    #[Test]
    public function the_files_called_not_the_brand_are_named_in_the_guide_and_still_write_a_colour(): void
    {
        $table = $this->table();
        $writing = $this->filesWritingAColour();

        foreach (self::NOT_THE_BRAND as $path => $why) {
            $this->assertStringContainsString('`'.$path.'`', $table, "{$path} is called not the brand here ({$why}) but the guide does not say it stays.");
            $this->assertArrayHasKey($path, $writing, "{$path} no longer writes a colour out: take it out of NOT_THE_BRAND.");
        }
    }

    #[Test]
    public function every_file_the_guide_lists_is_there(): void
    {
        preg_match_all('#`((?:app|config|resources|routes)/[A-Za-z0-9_./-]+\.(?:php|vue|ts|js|css))`#', $this->table(), $matches);
        $paths = array_values(array_unique($matches[1]));

        $this->assertGreaterThan(15, count($paths), 'The guide lists far fewer files than it did.');

        foreach ($paths as $path) {
            $this->assertFileExists(base_path($path), "docs/theming.md names {$path} and it is not there (renamed or deleted?).");
        }
    }

    #[Test]
    public function the_guide_names_the_two_colours_the_admin_charts_read(): void
    {
        $chart = (string) file_get_contents(base_path('resources/js/components/ui/chart/index.ts'));
        preg_match_all('/var\((--vis-[a-z]+-color)\)/', $chart, $matches);
        $read = array_values(array_unique($matches[1]));

        $this->assertSame(['--vis-primary-color', '--vis-secondary-color'], $read, 'The admin charts read other colours than the two the guide describes.');

        $css = (string) file_get_contents(base_path('resources/css/app.css'));

        foreach ($read as $name) {
            $this->assertStringContainsString('`'.$name.'`', $this->guide(), "docs/theming.md does not name {$name}, which the admin charts read.");
            $this->assertMatchesRegularExpression('/^\s*'.preg_quote($name, '/').':/m', $css, "{$name} is read by the charts and defined nowhere.");
        }
    }

    #[Test]
    public function no_component_reads_the_chart_tokens_the_guide_says_nothing_reads(): void
    {
        $reads = [];

        foreach (Finder::create()->files()->in(base_path('resources/js'))->name(['*.vue', '*.ts']) as $file) {
            if (preg_match('/(?:chart-[1-5]\b|--chart-)/', (string) file_get_contents($file->getPathname())) === 1) {
                $reads[] = $file->getRelativePathname();
            }
        }

        // If a component starts to read --chart-1 to --chart-5, the guide's sentence that "the app's own charts do not read them" is untrue.
        $this->assertSame([], $reads, 'A component reads the chart tokens: change the row for `--chart-1` to `--chart-5` in docs/theming.md.');
    }

    #[Test]
    public function every_token_the_guide_names_is_defined(): void
    {
        $defined = (string) file_get_contents(base_path('resources/css/app.css'))
            .(string) file_get_contents(base_path('resources/views/errors/minimal.blade.php'));

        preg_match_all('/`(--[a-z][a-z0-9-]*)`/', $this->guide(), $matches);
        $named = array_values(array_unique($matches[1]));

        $this->assertGreaterThan(10, count($named));

        foreach ($named as $name) {
            $this->assertMatchesRegularExpression('/'.preg_quote($name, '/').'\s*:/', $defined, "docs/theming.md names {$name} and neither the stylesheet nor the error page defines it.");
        }
    }
}
