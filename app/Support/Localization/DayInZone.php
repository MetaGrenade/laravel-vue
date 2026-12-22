<?php

namespace App\Support\Localization;

use App\Models\User;
use App\Support\Database\TimestampRange;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * The first or last moment of a day typed into a list's filter (*From*, *To*), on the clock of the person who typed it, in UTC as the site
 * stores times (docs/i18n.md, "Time zones"). A staff member in Tokyo who asks for the 10th means the 10th in Tokyo, which starts at 15:00
 * on the 9th in UTC. Null when the value is not a date.
 */
final class DayInZone
{
    public static function start(string $value, ?User $viewer = null): ?Carbon
    {
        return self::bound($value, $viewer, false);
    }

    public static function end(string $value, ?User $viewer = null): ?Carbon
    {
        return self::bound($value, $viewer, true);
    }

    private static function bound(string $value, ?User $viewer, bool $end): ?Carbon
    {
        $viewer ??= auth()->user();
        $zone = DateFormatter::for($viewer instanceof User ? $viewer : null)->timezone();

        try {
            $day = Carbon::parse($value, $zone);
        } catch (Throwable) {
            return null;
        }

        // After the change of zone, which can carry the first day of a year into the year before.
        return TimestampRange::nearest(($end ? $day->endOfDay() : $day->startOfDay())->utc());
    }
}
