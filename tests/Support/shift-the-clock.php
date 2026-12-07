<?php

/**
 * Runs the suite as if it were a later day (docs/development.md, "Running the suite on a later date"):
 *
 *     SHIFT_CLOCK_TO="2027-06-01 12:00:00" vendor/bin/phpunit --bootstrap tests/Support/shift-the-clock.php
 *
 * Without SHIFT_CLOCK_TO this file does nothing but load the autoloader, as phpunit.xml's own bootstrap does.
 *
 * 1. Carbon's "now" becomes a closure that adds the difference to the real time, so the clock starts at that moment and keeps running. A
 *    frozen clock hangs a test that waits for a deadline on it: a lock that is waited for with block() never times out.
 *    A test that travels to a date of its own freezes the clock as it always does. Laravel clears the clock in its tearDown, so it is
 *    moved again before every test.
 * 2. time(), date(), gmdate() and strtotime() read the PHP clock, which Carbon's does not move, so a test that signs a Stripe webhook with
 *    time() and an app that checks the signature against now() would differ by the whole distance. A call to one of them without a leading
 *    backslash is looked for in the caller's namespace first, so every namespace of tests/, app/ and database/, and of the Discord package,
 *    is given a version that follows Carbon.
 *
 * What it does not move: the clock of the database, the modification time of a file, a call inside the framework or another package, and a
 * compiled Blade view (the year in an email's footer). A test that fails only here may have compared one of those with a moved one.
 */

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use PHPUnit\Event\Facade;
use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;

$root = dirname(__DIR__, 2);

require $root.'/vendor/autoload.php';

if (! getenv('SHIFT_CLOCK_TO')) {
    return;
}

$namespaces = [];

foreach (['tests', 'app', 'database', 'vendor/metagrenade/metaforge-discord/laravel/src'] as $directory) {
    if (! is_dir("$root/$directory")) {
        continue;
    }

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$directory", FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php' && preg_match('/^namespace\s+([A-Za-z0-9_\\\\]+)\s*;/m', (string) file_get_contents($file->getPathname()), $found)) {
            $namespaces[$found[1]] = true;
        }
    }
}

$template = <<<'PHP'
namespace __NAMESPACE__;

function time(): int
{
    return \Carbon\Carbon::now()->getTimestamp();
}

function date(string $format, ?int $timestamp = null): string
{
    return \date($format, $timestamp ?? \Carbon\Carbon::now()->getTimestamp());
}

function gmdate(string $format, ?int $timestamp = null): string
{
    return \gmdate($format, $timestamp ?? \Carbon\Carbon::now()->getTimestamp());
}

function strtotime(string $datetime, ?int $baseTimestamp = null): int|false
{
    return \strtotime($datetime, $baseTimestamp ?? \Carbon\Carbon::now()->getTimestamp());
}
PHP;

foreach (array_keys($namespaces) as $namespace) {
    if (! function_exists($namespace.'\\time')) {
        eval(str_replace('__NAMESPACE__', $namespace, $template));
    }
}

final class ShiftTheClock implements PreparationStartedSubscriber
{
    private static ?int $difference = null;

    public function notify(PreparationStarted $event): void
    {
        self::$difference ??= Carbon::parse((string) getenv('SHIFT_CLOCK_TO'), 'UTC')->getTimestamp() - time();

        $clock = static fn (CarbonInterface $real): CarbonInterface => $real->addSeconds(self::$difference);

        Carbon::setTestNow($clock);
        CarbonImmutable::setTestNow($clock);
    }
}

Facade::instance()->registerSubscriber(new ShiftTheClock);
