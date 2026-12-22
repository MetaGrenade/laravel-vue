import { addressLines, countryName, countryOptions, emptyAddress } from '@/lib/address';
import { formatBytes } from '@/lib/bytes';
import { couponStatusVariant, describeCoupon, generateCouponCode } from '@/lib/coupons';
import { describeGiven } from '@/lib/entitlements';
import { formatMoney } from '@/lib/money';
import { formatDateTime, hasReceivedPayment, orderStatusVariant, paymentStatusVariant } from '@/lib/orderStatus';
import { describe, expect, it } from 'vitest';

describe('formatBytes', () => {
    it('counts bytes under a kilobyte as they are', () => {
        expect(formatBytes(0)).toBe('0 B');
        expect(formatBytes(1023)).toBe('1023 B');
    });

    it('keeps one decimal under ten of a unit and rounds from ten up', () => {
        expect(formatBytes(1024)).toBe('1 KB');
        expect(formatBytes(1536)).toBe('1.5 KB');
        expect(formatBytes(10 * 1024 * 1024)).toBe('10 MB');
        expect(formatBytes(10.6 * 1024 * 1024)).toBe('11 MB');
    });

    it('stops at terabytes', () => {
        expect(formatBytes(2048 * 1024 ** 4)).toBe('2048 TB');
    });

    it('says nothing for a size that is not one', () => {
        expect(formatBytes(-1)).toBe('');
        expect(formatBytes(Number.NaN)).toBe('');
        expect(formatBytes(Number.POSITIVE_INFINITY)).toBe('');
    });
});

describe('formatMoney', () => {
    it('reads the decimal string the server sends, whatever the case of the currency', () => {
        expect(formatMoney('19.99', 'usd')).toBe(new Intl.NumberFormat(undefined, { style: 'currency', currency: 'USD' }).format(19.99));
    });

    it('shows nothing it cannot read as zero, not NaN', () => {
        const zero = new Intl.NumberFormat(undefined, { style: 'currency', currency: 'EUR' }).format(0);

        expect(formatMoney('not a number', 'EUR')).toBe(zero);
        expect(formatMoney('', 'EUR')).toBe(zero);
    });
});

describe('describeCoupon', () => {
    it('says what each kind of code takes off', () => {
        expect(describeCoupon('percent', '10', null)).toBe('10% off');
        expect(describeCoupon('fixed', '5', 'gbp')).toBe(`${formatMoney('5', 'GBP')} off`);
        expect(describeCoupon('free_shipping', null, null)).toBe('Free shipping');
    });

    it('fills in a missing value and currency', () => {
        expect(describeCoupon('percent', null, null)).toBe('0% off');
        expect(describeCoupon('fixed', null, null)).toBe(`${formatMoney('0', 'USD')} off`);
    });

    it('draws a code that can no longer be used as a warning', () => {
        expect(couponStatusVariant('expired')).toBe('destructive');
        expect(couponStatusVariant('used_up')).toBe('destructive');
        expect(couponStatusVariant('active')).toBe('default');
        expect(couponStatusVariant('scheduled')).toBe('outline');
        expect(couponStatusVariant('inactive')).toBe('secondary');
    });
});

describe('generateCouponCode', () => {
    it('makes a code of the length asked for, from letters and digits that cannot be mistaken for each other', () => {
        for (let i = 0; i < 50; i++) {
            expect(generateCouponCode()).toMatch(/^[A-HJKMNP-Z2-9]{8}$/);
        }

        expect(generateCouponCode(12)).toHaveLength(12);
    });
});

describe('order and payment statuses', () => {
    it('counts money that was later returned as received', () => {
        expect(hasReceivedPayment('paid')).toBe(true);
        expect(hasReceivedPayment('partially_refunded')).toBe(true);
        expect(hasReceivedPayment('refunded')).toBe(true);
        expect(hasReceivedPayment('pending')).toBe(false);
        expect(hasReceivedPayment('failed')).toBe(false);
    });

    it('draws each status as its own badge and an unknown one plainly', () => {
        expect(orderStatusVariant('completed')).toBe('default');
        expect(orderStatusVariant('cancelled')).toBe('destructive');
        expect(orderStatusVariant('something new')).toBe('outline');
        expect(paymentStatusVariant('refunded')).toBe('highlight');
        expect(paymentStatusVariant('failed')).toBe('destructive');
        expect(paymentStatusVariant('something new')).toBe('outline');
    });

    it('shows a dash for no date and the text itself for one that is not a date', () => {
        expect(formatDateTime(null)).toBe('—');
        expect(formatDateTime('')).toBe('—');
        expect(formatDateTime('soon')).toBe('soon');
        // Written in the page's zone (lib/dateTime.ts): Denver's here, where the tests run, for a guest.
        expect(formatDateTime('2027-03-10T16:00:00Z')).toBe('Mar 10, 2027, 9:00 AM');
    });
});

describe('addresses', () => {
    it('starts a blank address in the country given', () => {
        expect(emptyAddress('NL')).toMatchObject({ line1: '', country: 'NL' });
        expect(emptyAddress().country).toBe('');
    });

    it('names a country in the language asked for, and falls back to its code', () => {
        expect(countryName('nl', 'en')).toBe('Netherlands');
        expect(countryName('de', 'de')).toBe('Deutschland');
        expect(countryName('')).toBe('');
        expect(countryName('not a code', 'en')).toBe('not a code');
    });

    it('sorts the countries of a picker by name, not by code', () => {
        expect(countryOptions(['DE', 'AT', 'NL'], 'en').map((option) => option.code)).toEqual(['AT', 'DE', 'NL']);
        expect(countryOptions(['DE', 'AT', 'NL'], 'de').map((option) => option.name)).toEqual(['Deutschland', 'Niederlande', 'Österreich']);
    });

    it('writes an address on its lines and leaves out the empty ones', () => {
        expect(
            addressLines({ name: 'Ada', company: ' ', line1: '1 Way', line2: '', city: 'Leeds', region: '', postal_code: 'LS1', country: 'GB' }),
        ).toEqual(['Ada', '1 Way', 'Leeds, LS1', countryName('GB')]);
        expect(addressLines(null)).toEqual([]);
        expect(addressLines({})).toEqual([]);
    });
});

describe('describeGiven', () => {
    it('gives a limit with how much and a feature by its name', () => {
        expect(describeGiven({ label: 'Projects', type: 'limit', value: 25 })).toBe('Projects: 25');
        expect(describeGiven({ label: 'Priority support', type: 'feature', value: null })).toBe('Priority support');
        expect(describeGiven({ label: 'Seats', type: 'limit', value: null })).toBe('Seats');
    });
});
