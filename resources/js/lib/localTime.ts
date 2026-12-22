// A time typed into an admin form (docs/upgrading.md, "Times typed in the admin area").
//
// A `datetime-local` box holds a wall clock with no zone: "2027-03-10T09:00" is 09:00 on the admin's own clock, and means a different moment
// in Denver than in Tokyo. Posted as it is, the server reads it in the site's zone (UTC), so a post scheduled for 09:00 in Denver went live
// at 09:00 UTC, which is 02:00 there; and the page that loads it back turns the stored moment into the admin's wall clock, so saving a form
// without touching the time moved it again by the same hours. A form sends the moment the box names (`instantFromInput`) and fills the box
// from a moment the server sent (`inputFromInstant`). Both read the clock of the staff member's saved zone, the one every time on their
// pages is written in (lib/dateTime.ts), and the browser's for somebody the site has no zone for yet.
import { displayTimeZone, instantFromWallClock, wallClock } from '@/lib/dateTime';

/**
 * What a `datetime-local` box holds for a moment: its wall clock in the page's zone, to the minute (`2027-03-10T09:00`). Empty when there
 * is no moment or the value is not a date.
 */
export function inputFromInstant(value: Date | string | null | undefined, timeZone: string = displayTimeZone()): string {
    return wallClock(value, timeZone);
}

/**
 * The moment a `datetime-local` box names, as an ISO date in UTC (`2027-03-10T16:00:00.000Z` for 09:00 in Denver). An empty box stays empty,
 * and a value that is not a date comes back as it was, for the server to refuse.
 */
export function instantFromInput(value: string | null | undefined, timeZone: string = displayTimeZone()): string {
    if (value === null || value === undefined || value === '') {
        return '';
    }

    return instantFromWallClock(value, timeZone)?.toISOString() ?? value;
}
