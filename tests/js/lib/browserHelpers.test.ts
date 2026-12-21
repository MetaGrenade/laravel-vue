import { csrfHeaders, jsonHeaders } from '@/lib/http';
import { inputFromInstant, instantFromInput } from '@/lib/localTime';
import { afterEach, describe, expect, it } from 'vitest';

// vitest.config.ts runs the tests in Denver's clock zone (UTC-7 in winter, UTC-6 in summer), so a time read in the wrong zone shows here.
describe('times typed into an admin form', () => {
    it('runs in a zone that is not UTC', () => {
        expect(new Date('2027-01-10T12:00:00Z').getTimezoneOffset()).toBe(420);
    });

    it('sends the moment the box names on the admin’s own clock', () => {
        expect(instantFromInput('2027-03-10T09:00')).toBe('2027-03-10T16:00:00.000Z');
        // After the clocks went forward on 14 March 2027, 09:00 is an hour closer to UTC.
        expect(instantFromInput('2027-03-20T09:00')).toBe('2027-03-20T15:00:00.000Z');
    });

    it('fills the box with the wall clock of a moment the server sent', () => {
        expect(inputFromInstant('2027-03-10T16:00:00.000000Z')).toBe('2027-03-10T09:00');
        expect(inputFromInstant(new Date('2027-07-01T00:30:00Z'))).toBe('2027-06-30T18:30');
    });

    it('gives back the same moment when a form is saved without touching the time', () => {
        for (const stored of ['2027-01-15T08:15:00.000Z', '2027-07-15T08:15:00.000Z', '2027-11-07T07:15:00.000Z']) {
            expect(instantFromInput(inputFromInstant(stored))).toBe(stored);
        }
    });

    it('reads the hour that happens twice when the clocks go back as the first of the two', () => {
        // 01:15 on 7 November 2027 is 07:15 UTC in summer time and 08:15 UTC an hour later. A box holds a wall clock and cannot say which;
        // the browser takes the first. Only a moment in that one hour moves when its form is saved.
        expect(inputFromInstant('2027-11-07T08:15:00.000Z')).toBe('2027-11-07T01:15');
        expect(instantFromInput('2027-11-07T01:15')).toBe('2027-11-07T07:15:00.000Z');
    });

    it('leaves an empty box empty, and a value that is not a date for the server to refuse', () => {
        expect(inputFromInstant(null)).toBe('');
        expect(inputFromInstant(undefined)).toBe('');
        expect(inputFromInstant('')).toBe('');
        expect(inputFromInstant('tomorrow')).toBe('');
        expect(instantFromInput('')).toBe('');
        expect(instantFromInput(null)).toBe('');
        expect(instantFromInput('tomorrow')).toBe('tomorrow');
    });
});

describe('CSRF headers for fetch', () => {
    afterEach(() => {
        document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/';
        document.head.innerHTML = '';
    });

    it('sends the cookie the server refreshes on every answer, decoded', () => {
        document.cookie = `XSRF-TOKEN=${encodeURIComponent('abc=+/def')}; path=/`;
        document.head.innerHTML = '<meta name="csrf-token" content="stale">';

        expect(csrfHeaders()).toEqual({ 'X-XSRF-TOKEN': 'abc=+/def' });
    });

    it('does not take a cookie whose name only ends the same way', () => {
        document.cookie = 'OLD-XSRF-TOKEN=wrong; path=/';
        document.head.innerHTML = '<meta name="csrf-token" content="from-meta">';

        expect(csrfHeaders()).toEqual({ 'X-CSRF-TOKEN': 'from-meta' });

        document.cookie = 'OLD-XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/';
    });

    it('sends nothing when there is no token at all', () => {
        expect(csrfHeaders()).toEqual({});
    });

    it('asks for JSON as an XHR, and lets the caller add or replace a header', () => {
        document.head.innerHTML = '<meta name="csrf-token" content="t">';

        expect(jsonHeaders({ Accept: 'text/csv', 'X-Extra': '1' })).toEqual({
            Accept: 'text/csv',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': 't',
            'X-Extra': '1',
        });
    });
});
