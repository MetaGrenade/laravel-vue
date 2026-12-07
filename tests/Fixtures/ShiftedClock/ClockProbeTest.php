<?php

namespace Tests\Fixtures\ShiftedClock;

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

/**
 * Not part of the suite: phpunit.xml reads tests/Unit and tests/Feature only. tests/Feature/ShiftedClockTest runs this file in a PHPUnit
 * of its own, with and without tests/Support/shift-the-clock.php, and says whether the clocks answered with the date in PROBE_EXPECTS
 * (Y-m-d). It lives in a namespace under tests/ so that the bootstrap gives it its own time(), date(), gmdate() and strtotime().
 */
final class ClockProbeTest extends TestCase
{
    private function expectedDate(): string
    {
        return (string) getenv('PROBE_EXPECTS');
    }

    private function assertEveryClockSays(string $date): void
    {
        $this->assertSame($date, Carbon::now()->toDateString(), 'Carbon');
        $this->assertSame($date, date('Y-m-d'), 'date()');
        $this->assertSame($date, gmdate('Y-m-d'), 'gmdate()');
        $this->assertSame($date, date('Y-m-d', strtotime('now')), 'strtotime()');
        $this->assertLessThanOrEqual(2, abs(time() - Carbon::now()->getTimestamp()), 'time()');
    }

    public function test_every_clock_says_the_date_it_was_sent_to(): void
    {
        $this->assertEveryClockSays($this->expectedDate());
    }

    public function test_the_clock_keeps_running(): void
    {
        $before = Carbon::now()->getPreciseTimestamp(3);

        usleep(30_000);

        $this->assertGreaterThan($before + 20, Carbon::now()->getPreciseTimestamp(3), 'a frozen clock never reaches a deadline');
    }

    public function test_a_test_that_clears_the_clock_has_it_back_for_the_next_one(): void
    {
        Carbon::setTestNow();

        $this->assertTrue(true);
    }

    public function test_the_test_after_a_clear_has_the_clock_again(): void
    {
        $this->assertEveryClockSays($this->expectedDate());
    }

    public function test_a_test_that_travels_freezes_every_clock_at_its_own_date(): void
    {
        Carbon::setTestNow('2026-10-05 12:00:00');

        usleep(20_000);

        $this->assertEveryClockSays('2026-10-05');
        $this->assertSame(Carbon::parse('2026-10-05 12:00:00', 'UTC')->getTimestamp(), time());
    }
}
