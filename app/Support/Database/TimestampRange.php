<?php

namespace App\Support\Database;

use Carbon\CarbonInterface;

/**
 * The dates the site can keep in the columns it uses for most times, on every database it runs on.
 *
 * MySQL and MariaDB hold only 1970-01-01 00:00:01 to 2038-01-19 03:14:07 (UTC) in a `timestamp` column and refuse the rest, PostgreSQL
 * refuses a year before 1, and the site cannot read back a year of more than four digits whatever the database kept. The range here is whole
 * years inside all of that, so a time at either end of it still fits after it is turned from one time zone into another.
 */
final class TimestampRange
{
    public const FIRST_YEAR = 1971;

    public const LAST_YEAR = 2037;

    /**
     * More days, or months, than the whole range has, and far fewer than the number at which date arithmetic wraps round to the other side
     * of today. A count from a setting is cut to this before it is added or taken away.
     */
    private const MOST_COUNTED = 1_000_000;

    public static function holds(CarbonInterface $moment): bool
    {
        return $moment->year >= self::FIRST_YEAR && $moment->year <= self::LAST_YEAR;
    }

    /**
     * The moment itself, or the end of the range that it is past. For a list filtered by date: nothing the site keeps lies outside the
     * range, so the end of it matches the same rows as the date that was asked for.
     *
     * @template TMoment of CarbonInterface
     *
     * @param  TMoment  $moment
     * @return TMoment
     */
    public static function nearest(CarbonInterface $moment): CarbonInterface
    {
        if (self::holds($moment)) {
            return $moment;
        }

        return $moment->year < self::FIRST_YEAR
            ? $moment->copy()->setDateTime(self::FIRST_YEAR, 1, 1, 0, 0, 0)
            : $moment->copy()->setDateTime(self::LAST_YEAR, 12, 31, 23, 59, 59);
    }

    /**
     * The end to store for something that is to last until `$end`: that moment, or the end of the range when it lasts past it. Once the
     * present is past the range, the moment asked for: cut short, it would end before it began, and what can keep today can keep it.
     */
    public static function ending(CarbonInterface $end): CarbonInterface
    {
        return $end->year > self::LAST_YEAR && now()->year <= self::LAST_YEAR ? self::nearest($end) : $end;
    }

    /** The end to store for something that lasts `$days` from now ({@see self::ending()}). */
    public static function daysFromNow(int $days): CarbonInterface
    {
        return self::ending(now()->addDays(min($days, self::MOST_COUNTED)));
    }

    /**
     * `$days` before now, for deleting what is older: never before the range begins, as nothing the site keeps is older than that. A later
     * moment is left as it is, whatever its year.
     */
    public static function daysAgo(int $days): CarbonInterface
    {
        return self::notBeforeTheRange(now()->subDays(min($days, self::MOST_COUNTED)));
    }

    /** The same for whole months: the start of the month `$months` before this one. */
    public static function monthsAgo(int $months): CarbonInterface
    {
        return self::notBeforeTheRange(now()->startOfMonth()->subMonths(min($months, self::MOST_COUNTED)));
    }

    private static function notBeforeTheRange(CarbonInterface $moment): CarbonInterface
    {
        return $moment->year < self::FIRST_YEAR ? self::nearest($moment) : $moment;
    }
}
