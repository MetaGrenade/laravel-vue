// A time typed into an admin form (docs/upgrading.md, "Times typed in the admin area").
//
// A `datetime-local` box holds a wall clock with no zone: "2027-03-10T09:00" is 09:00 on the admin's own clock, and means a different moment
// in Denver than in Tokyo. Posted as it is, the server reads it in the site's zone (UTC), so a post scheduled for 09:00 in Denver went live
// at 09:00 UTC, which is 02:00 there; and the page that loads it back turns the stored moment into the admin's wall clock, so saving a form
// without touching the time moved it again by the same hours. A form sends the moment the box names (`instantFromInput`) and fills the box
// from a moment the server sent (`inputFromInstant`). Both read the clock of the staff member's saved zone, the one every time on their
// pages is written in (lib/dateTime.ts, which tells this file that zone), and the browser's for somebody the site has no zone for yet.
//
// This file imports nothing: `npm run bundle:test` (scripts/local-time.test.mjs) loads it into Node as it is, with the clock of each zone.
// The wall-clock arithmetic lives here for that reason, and lib/dateTime.ts uses it from here.

export type DateInput = Date | string | number | null | undefined;

/** The zone the browser's clock is on, or UTC when it does not say. */
export function browserTimeZone(): string {
    try {
        return Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
    } catch {
        return 'UTC';
    }
}

let pageTimeZone: () => string = browserTimeZone;

/** Where the zone of the page comes from (lib/dateTime.ts: the member's saved zone, or the browser's). */
export function readPageTimeZoneFrom(read: () => string): void {
    pageTimeZone = read;
}

/** A moment as a Date, or null for no moment or a value that is not a date. */
export function toDate(value: DateInput): Date | null {
    if (value === null || value === undefined || value === '') {
        return null;
    }

    const date = value instanceof Date ? value : new Date(value);

    return Number.isNaN(date.getTime()) ? null : date;
}

export const pad = (value: number): string => String(value).padStart(2, '0');

export type Clock = { year: number; month: number; day: number; hour: number; minute: number; second: number };

const clockFormats = new Map<string, Intl.DateTimeFormat>();

/** The wall clock in `timeZone` at a moment, to the second. */
export function clockAt(time: number, timeZone: string): Clock {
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

/**
 * What a `datetime-local` box holds for a moment: its wall clock in the page's zone, to the minute (`2027-03-10T09:00`). Empty when there
 * is no moment or the value is not a date.
 */
export function inputFromInstant(value: Date | string | null | undefined, timeZone: string = pageTimeZone()): string {
    return wallClock(value, timeZone);
}

/**
 * The moment a `datetime-local` box names, as an ISO date in UTC (`2027-03-10T16:00:00.000Z` for 09:00 in Denver). An empty box stays empty,
 * and a value that is not a date comes back as it was, for the server to refuse.
 */
export function instantFromInput(value: string | null | undefined, timeZone: string = pageTimeZone()): string {
    if (value === null || value === undefined || value === '') {
        return '';
    }

    return instantFromWallClock(value, timeZone)?.toISOString() ?? value;
}
