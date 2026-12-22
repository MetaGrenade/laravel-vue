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
import { usePage } from '@inertiajs/vue3';

export type DateInput = Date | string | number | null | undefined;

/** A day and a time: "Mar 10, 2027, 9:00 AM". */
export const DATE_AND_TIME: Intl.DateTimeFormatOptions = { dateStyle: 'medium', timeStyle: 'short' };

/** A day: "Mar 10, 2027". */
export const DAY: Intl.DateTimeFormatOptions = { dateStyle: 'medium' };

/** The zone the browser's clock is on, or UTC when it does not say. */
export function browserTimeZone(): string {
    try {
        return Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
    } catch {
        return 'UTC';
    }
}

/** The zone this page writes times in: the member's saved zone, or the browser's. */
export function displayTimeZone(): string {
    const props = usePage()?.props as { timeZone?: string | null } | undefined;

    return props?.timeZone || browserTimeZone();
}

const toDate = (value: DateInput): Date | null => {
    if (value === null || value === undefined || value === '') {
        return null;
    }

    const date = value instanceof Date ? value : new Date(value);

    return Number.isNaN(date.getTime()) ? null : date;
};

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

const pad = (value: number): string => String(value).padStart(2, '0');

type Clock = { year: number; month: number; day: number; hour: number; minute: number; second: number };

const clockFormats = new Map<string, Intl.DateTimeFormat>();

/** The wall clock in `timeZone` at a moment, to the second. */
function clockAt(time: number, timeZone: string): Clock {
    let format = clockFormats.get(timeZone);

    if (format === undefined) {
        format = new Intl.DateTimeFormat('en-US', {
            timeZone,
            hourCycle: 'h23',
            year: 'numeric',
            month: 'numeric',
            day: 'numeric',
            hour: 'numeric',
            minute: 'numeric',
            second: 'numeric',
        });
        clockFormats.set(timeZone, format);
    }

    const parts: Record<string, number> = {};

    for (const part of format.formatToParts(new Date(time))) {
        if (part.type !== 'literal') {
            parts[part.type] = Number(part.value);
        }
    }

    return { year: parts.year, month: parts.month, day: parts.day, hour: parts.hour % 24, minute: parts.minute, second: parts.second };
}

const asUtc = (clock: Clock): number => Date.UTC(clock.year, clock.month - 1, clock.day, clock.hour, clock.minute, clock.second);

/** How far `timeZone` is ahead of UTC at a moment, in milliseconds. */
const offsetAt = (time: number, timeZone: string): number =>
    asUtc(clockAt(Math.floor(time / 1000) * 1000, timeZone)) - Math.floor(time / 1000) * 1000;

/**
 * What a `datetime-local` box shows for a moment, in `timeZone`: `2027-03-10T09:00`. Empty for no moment or a value that is not a date.
 */
export function wallClock(value: DateInput, timeZone: string): string {
    const date = toDate(value);

    if (date === null) {
        return '';
    }

    const clock = clockAt(date.getTime(), timeZone);

    return `${String(clock.year).padStart(4, '0')}-${pad(clock.month)}-${pad(clock.day)}T${pad(clock.hour)}:${pad(clock.minute)}`;
}

/**
 * The moment a wall clock (`2027-03-10T09:00`, what a `datetime-local` box holds) names in `timeZone`, or null when it is not one. As a
 * browser reads its own clock: an hour that happens twice when the clocks go back is the first of the two, and one that never happens when
 * they go forward is moved on by the hour skipped.
 */
export function instantFromWallClock(value: string, timeZone: string): Date | null {
    const match = /^(\d{4,})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?/.exec(value);

    if (match === null) {
        return null;
    }

    const [, year, month, day, hour, minute, second] = match;
    const guess = Date.UTC(Number(year), Number(month) - 1, Number(day), Number(hour), Number(minute), Number(second ?? 0));

    if (Number.isNaN(guess)) {
        return null;
    }

    // The zone's offset a day either side of the clock covers both offsets of a change; whichever reads back as this clock is the moment.
    const before = offsetAt(guess - 86_400_000, timeZone);
    const after = offsetAt(guess + 86_400_000, timeZone);
    const moments = [...new Set([before, after])].map((offset) => guess - offset).filter((time) => asUtc(clockAt(time, timeZone)) === guess);

    return new Date(moments.length > 0 ? Math.min(...moments) : guess - before);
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
