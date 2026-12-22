// Every date and time a page shows (docs/i18n.md, "Time zones").
//
// A signed-in member's times are written in their saved zone, the zone the server writes emails and its own text in, whatever clock the
// browser is on: a member in Tokyo who opens the site on a laptop still set to Denver sees one time for one moment, on a ticket, a forum
// post and the email about it. The page is told the zone as the shared prop `timeZone`. A guest, and a member the site has no zone for yet,
// get the browser's clock; such a member's browser sends its zone to be stored (`sendBrowserTimeZone`).
//
// Format with these, never with `toLocaleString()`, `toLocaleDateString()` or `Intl.DateTimeFormat` on their own: those use the browser's
// clock (eslint.config.js reports them).
import { csrfHeaders } from '@/lib/http';
import { browserTimeZone, clockAt, instantFromWallClock, pad, readPageTimeZoneFrom, toDate, wallClock, type DateInput } from '@/lib/localTime';
import { usePage } from '@inertiajs/vue3';

export { browserTimeZone, instantFromWallClock, wallClock };
export type { DateInput };

/** A day and a time: "Mar 10, 2027, 9:00 AM". */
export const DATE_AND_TIME: Intl.DateTimeFormatOptions = { dateStyle: 'medium', timeStyle: 'short' };

/** A day: "Mar 10, 2027". */
export const DAY: Intl.DateTimeFormatOptions = { dateStyle: 'medium' };

/** The zone this page writes times in: the member's saved zone, or the browser's. */
export function displayTimeZone(): string {
    const props = usePage()?.props as { timeZone?: string | null } | undefined;

    return props?.timeZone || browserTimeZone();
}

// Boxes for a time (lib/localTime.ts) read the same clock.
readPageTimeZoneFrom(displayTimeZone);

/**
 * A moment written in the page's zone (or the one given), in the browser's language. Empty for no moment or a value that is not a date,
 * so a caller can say what shows instead (`formatMoment(at) || 'Never'`).
 */
export function formatMoment(value: DateInput, options: Intl.DateTimeFormatOptions = DATE_AND_TIME, timeZone?: string): string {
    const date = toDate(value);

    if (date === null) {
        return '';
    }

    try {
        return new Intl.DateTimeFormat(undefined, { ...options, timeZone: timeZone ?? displayTimeZone() }).format(date);
    } catch {
        // A zone the browser's copy of the zone database does not have.
        return new Intl.DateTimeFormat(undefined, options).format(date);
    }
}

/** The day of a moment in the page's zone (or the one given): "Mar 10, 2027". */
export function formatDay(value: DateInput, timeZone?: string): string {
    return formatMoment(value, DAY, timeZone);
}

/** The date (`2027-03-10`, what a date box holds) a number of days from today, on the clock of `timeZone`. */
export function dayInZone(daysFromToday = 0, timeZone: string = displayTimeZone(), now: Date = new Date()): string {
    const today = clockAt(now.getTime(), timeZone);
    const day = new Date(Date.UTC(today.year, today.month - 1, today.day + daysFromToday));

    return `${String(day.getUTCFullYear()).padStart(4, '0')}-${pad(day.getUTCMonth() + 1)}-${pad(day.getUTCDate())}`;
}

let browserZoneSent = false;

/**
 * Store the browser's zone for a signed-in member the site has none for (`detectTimeZone`, shared by HandleInertiaRequests). Sent once
 * per visit: the server keeps the first zone it is given and never one over a zone the member picked. Whether it was sent.
 */
export async function sendBrowserTimeZone(props: { detectTimeZone?: boolean } | undefined): Promise<boolean> {
    if (browserZoneSent || props?.detectTimeZone !== true || typeof fetch === 'undefined') {
        return false;
    }

    browserZoneSent = true;

    try {
        await fetch('/settings/time-zone', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...csrfHeaders() },
            body: JSON.stringify({ timezone: browserTimeZone() }),
        });
    } catch {
        // Offline, or the site is down: the next visit sends it again.
    }

    return true;
}
