<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * tests/Support/shift-the-clock.php runs the suite as if it were a later day (docs/development.md). Nothing in a normal run loads it,
 * so this runs a small PHPUnit of its own over tests/Fixtures/ShiftedClock/ClockProbeTest, which says whether every clock answered with
 * the date it was sent to, and whether a test that clears or sets the clock still gets the right one.
 */
class ShiftedClockTest extends TestCase
{
    /**
     * The day the probe is sent to: noon, two years after the real one. It is read from the real clock, never written down: on a fixed day
     * the run without a date would say that very day with no help and pass, and this test would then fail on that day in every normal run.
     * The leading backslash skips the time() that shift-the-clock.php gives this namespace, for the case that this run is shifted as well.
     */
    private function sentTo(): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestampUTC(\time())->addYears(2)->setTime(12, 0);
    }

    private function probe(bool $shifted): ProcessResult
    {
        $day = $this->sentTo();

        return Process::path(base_path())
            ->env([
                'PROBE_EXPECTS' => $day->toDateString(),
                // The run that is checking may itself be shifted: this one is told what to do, whatever the parent's environment says.
                'SHIFT_CLOCK_TO' => $shifted ? $day->toDateTimeString() : false,
            ])
            ->timeout(120)
            ->run([
                PHP_BINARY,
                base_path('vendor/phpunit/phpunit/phpunit'),
                '--no-configuration',
                '--colors=never',
                '--bootstrap',
                base_path('tests/Support/shift-the-clock.php'),
                base_path('tests/Fixtures/ShiftedClock/ClockProbeTest.php'),
            ]);
    }

    #[Test]
    public function every_clock_says_the_date_it_was_sent_to_and_keeps_running(): void
    {
        $result = $this->probe(shifted: true);

        $this->assertTrue($result->successful(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('OK (5 tests', $result->output());
    }

    #[Test]
    public function without_a_date_nothing_is_moved(): void
    {
        $result = $this->probe(shifted: false);

        $this->assertFalse($result->successful(), 'the probe passed with the real clock, so it proves nothing');
        $this->assertStringContainsString('every_clock_says_the_date_it_was_sent_to', $result->output());
        $this->assertStringContainsString('the_test_after_a_clear_has_the_clock_again', $result->output());
    }
}
