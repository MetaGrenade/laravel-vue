import { useUserTimezone } from '@/composables/useUserTimezone';
import {
    browserTimeZone,
    dayInZone,
    displayTimeZone,
    formatDay,
    formatMoment,
    instantFromWallClock,
    sendBrowserTimeZone,
    wallClock,
} from '@/lib/dateTime';
import { inputFromInstant, instantFromInput } from '@/lib/localTime';
import { afterEach, describe, expect, it, vi } from 'vitest';

// The shared props of the page: `timeZone` is the signed-in member's saved zone, null for a guest.
const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));

vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }));

const asMember = (timeZone: string | null, detectTimeZone = false) => {
    page.props = { timeZone, detectTimeZone };
};

afterEach(() => {
    page.props = {};
});

const clock = { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' } as const;

// vitest.config.ts runs the tests in Denver's zone, so a member whose times came out on Denver's clock would show here.
describe('the zone a time is written in', () => {
    it('is the browser’s for a guest', () => {
        expect(browserTimeZone()).toBe('America/Denver');
        expect(displayTimeZone()).toBe('America/Denver');
        expect(formatMoment('2027-01-10T12:00:00Z', clock)).toBe('05:00');
    });

    it('is the member’s saved zone, whatever the browser’s clock says', () => {
        asMember('Asia/Tokyo');

        expect(displayTimeZone()).toBe('Asia/Tokyo');
        expect(formatMoment('2027-01-10T12:00:00Z', clock)).toBe('21:00');
        // A day is the member's day too: 20:00 on the 10th in Denver is already the 11th in Tokyo.
        expect(formatDay('2027-01-11T03:00:00Z')).toBe(formatDay('2027-01-11T03:00:00Z', 'Asia/Tokyo'));
        expect(formatMoment('2027-01-11T03:00:00Z', { day: 'numeric' })).toBe('11');
        expect(formatMoment('2027-01-11T03:00:00Z', { day: 'numeric' }, 'America/Denver')).toBe('10');
    });

    it('is the browser’s for a member the site has no zone for yet', () => {
        asMember(null, true);

        expect(formatMoment('2027-01-10T12:00:00Z', clock)).toBe('05:00');
    });

    it('writes nothing for no time or one that is not a date', () => {
        expect(formatMoment(null)).toBe('');
        expect(formatMoment(undefined)).toBe('');
        expect(formatMoment('')).toBe('');
        expect(formatMoment('tomorrow')).toBe('');
    });

    it('is the one the dayjs composable writes in', () => {
        asMember('Asia/Tokyo');
        const { formatDate, timezone } = useUserTimezone();

        expect(timezone.value).toBe('Asia/Tokyo');
        expect(formatDate('2027-01-10T12:00:00Z', 'MMM D, YYYY h:mm A')).toBe('Jan 10, 2027 9:00 PM');
    });
});

describe('a wall clock in a zone', () => {
    it('is the clock of a moment in that zone, and back', () => {
        expect(wallClock('2027-03-10T16:00:00Z', 'Asia/Tokyo')).toBe('2027-03-11T01:00');
        expect(instantFromWallClock('2027-03-11T01:00', 'Asia/Tokyo')?.toISOString()).toBe('2027-03-10T16:00:00.000Z');
        expect(instantFromWallClock('2027-07-01T09:30', 'Europe/London')?.toISOString()).toBe('2027-07-01T08:30:00.000Z');
    });

    it('reads the hour that happens twice as the first of the two, as a browser does', () => {
        // Denver, behind UTC, and London, ahead of it, from the other side.
        expect(instantFromWallClock('2027-11-07T01:15', 'America/Denver')?.toISOString()).toBe('2027-11-07T07:15:00.000Z');
        expect(instantFromWallClock('2027-10-31T01:30', 'Europe/London')?.toISOString()).toBe('2027-10-31T00:30:00.000Z');
    });

    it('moves an hour that never happens forward, as a browser does', () => {
        expect(instantFromWallClock('2027-03-14T02:30', 'America/Denver')?.toISOString()).toBe('2027-03-14T09:30:00.000Z');
        expect(instantFromWallClock('2027-03-28T01:30', 'Europe/London')?.toISOString()).toBe('2027-03-28T01:30:00.000Z');
    });

    it('is nothing for a value that is not one', () => {
        expect(wallClock('tomorrow', 'Asia/Tokyo')).toBe('');
        expect(instantFromWallClock('tomorrow', 'Asia/Tokyo')).toBeNull();
    });

    it('is the member’s in an admin form’s time box', () => {
        asMember('Asia/Tokyo');

        expect(inputFromInstant('2030-03-10T00:00:00.000000Z')).toBe('2030-03-10T09:00');
        expect(instantFromInput('2030-03-10T09:00')).toBe('2030-03-10T00:00:00.000Z');
    });

    it('gives the day in the member’s zone', () => {
        const now = new Date('2027-01-11T03:00:00Z');

        expect(dayInZone(0, 'America/Denver', now)).toBe('2027-01-10');
        expect(dayInZone(0, 'Asia/Tokyo', now)).toBe('2027-01-11');
        expect(dayInZone(1, 'Asia/Tokyo', now)).toBe('2027-01-12');
        expect(dayInZone(31, 'Asia/Tokyo', now)).toBe('2027-02-11');
    });
});

describe('sending the browser’s zone', () => {
    it('sends it once, for a member the site has no zone for', async () => {
        const fetch = vi.fn(async () => new Response(null, { status: 204 }));
        vi.stubGlobal('fetch', fetch);

        expect(await sendBrowserTimeZone({ detectTimeZone: false })).toBe(false);
        expect(fetch).not.toHaveBeenCalled();

        expect(await sendBrowserTimeZone({ detectTimeZone: true })).toBe(true);
        expect(fetch).toHaveBeenCalledTimes(1);
        const [url, init] = fetch.mock.calls[0] as unknown as [string, RequestInit];
        expect(url).toBe('/settings/time-zone');
        expect(init.method).toBe('POST');
        expect(JSON.parse(String(init.body))).toEqual({ timezone: 'America/Denver' });

        // The next page may still say so (it was built before the answer came): not sent again.
        expect(await sendBrowserTimeZone({ detectTimeZone: true })).toBe(false);
        expect(fetch).toHaveBeenCalledTimes(1);
    });
});
