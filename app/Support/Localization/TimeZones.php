<?php

namespace App\Support\Localization;

use DateTimeZone;
use IntlTimeZone;

/**
 * A zone a browser named, as one of PHP's (`DateTimeZone::listIdentifiers()`, the list Settings offers), or nothing.
 *
 * Browsers name a zone by what their copy of the zone database calls it, and some still use a name the database has since retired:
 * Chrome gives `Asia/Calcutta` for India, which PHP's list only knows as `Asia/Kolkata`. Such a name is taken as the zone in the list that
 * is the same place, so the member is not left on UTC for their browser's spelling.
 */
class TimeZones
{
    public static function canonical(mixed $zone): ?string
    {
        if (! is_string($zone) || $zone === '' || strlen($zone) > 100) {
            return null;
        }

        $known = PreferenceOptions::timezoneValues();

        if (in_array($zone, $known, true)) {
            return $zone;
        }

        if (! in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true) || ! class_exists(IntlTimeZone::class)) {
            return null;
        }

        $count = IntlTimeZone::countEquivalentIDs($zone);

        for ($index = 0; $index < $count; $index++) {
            $equivalent = IntlTimeZone::getEquivalentID($zone, $index);

            if (in_array($equivalent, $known, true)) {
                return $equivalent;
            }
        }

        return null;
    }
}
