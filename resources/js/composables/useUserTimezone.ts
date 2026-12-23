import { displayTimeZone } from '@/lib/dateTime';
import dayjs from '@/lib/dayjs';
import { computed } from 'vue';

/**
 * Times written with a Day.js pattern, in the zone the page writes every time in: the member's saved zone, or the browser's for a guest
 * (resources/js/lib/dateTime.ts, docs/i18n.md "Time zones").
 */
export function useUserTimezone() {
    const timezone = computed(() => displayTimeZone());

    /**
     * A moment in the page's zone.
     * @param d anything Day.js accepts (Date, string, number); a string with no zone is read as UTC, as the server sends times
     * @param fmt a Day.js pattern
     */
    function formatDate(d: dayjs.ConfigType, fmt = 'YYYY‑MM‑DD HH:mm:ss') {
        return dayjs.utc(d).tz(timezone.value).format(fmt);
    }

    /**
     * How long ago, or how far ahead ("3 hours ago"). The same in every zone.
     */
    function fromNow(d: dayjs.ConfigType) {
        return dayjs.utc(d).fromNow();
    }

    return {
        formatDate,
        fromNow,
        timezone,
    };
}
