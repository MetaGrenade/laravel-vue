import { choose, interpolate } from '@/lib/i18n';
import { describe, expect, it } from 'vitest';

// The same message syntax as Laravel's __() and trans_choice(), so that one lang/*.php file serves PHP and Vue.

describe('interpolate', () => {
    it('fills a placeholder in the case it is written in', () => {
        expect(interpolate('Hello :name', { name: 'ada' })).toBe('Hello ada');
        expect(interpolate('Hello :Name', { name: 'ada' })).toBe('Hello Ada');
        expect(interpolate('Hello :NAME', { name: 'ada' })).toBe('Hello ADA');
    });

    it('prefers a replacement given in the exact case', () => {
        expect(interpolate(':Name', { name: 'ada', Name: 'Grace' })).toBe('Grace');
    });

    it('leaves a placeholder it has nothing for as it is', () => {
        expect(interpolate('Hello :name, :missing', { name: 'Ada' })).toBe('Hello Ada, :missing');
    });

    it('takes numbers, and a placeholder next to punctuation', () => {
        expect(interpolate('© :year :name.', { year: 2027, name: 'Acme' })).toBe('© 2027 Acme.');
    });
});

describe('choose', () => {
    it('picks the singular for one and the plural for everything else', () => {
        expect(choose('one apple|:count apples', 1)).toBe('one apple');
        expect(choose('one apple|:count apples', 0)).toBe(':count apples');
        expect(choose('one apple|:count apples', 2)).toBe(':count apples');
    });

    it('honours exact counts and ranges first', () => {
        const message = '{0} No replies|{1} One reply|[2,9] A few replies|[10,*] Many replies';

        expect(choose(message, 0)).toBe('No replies');
        expect(choose(message, 1)).toBe('One reply');
        expect(choose(message, 5)).toBe('A few replies');
        expect(choose(message, 1000)).toBe('Many replies');
    });

    it('falls back to the plain forms when no condition matches', () => {
        expect(choose('{0} none|one|many', 1)).toBe('one');
        expect(choose('{0} none|one|many', 3)).toBe('many');
    });

    it('uses the last form when every form has a condition and none matches', () => {
        expect(choose('{0} none|{1} one', 7)).toBe('one');
    });

    it('uses the plural rules of the language', () => {
        // In French, zero takes the singular.
        expect(choose('un fichier|:count fichiers', 0, 'fr')).toBe('un fichier');
        expect(choose('un fichier|:count fichiers', 0, 'en')).toBe(':count fichiers');
    });

    it('keeps a message with a single form whatever the count', () => {
        expect(choose('Replies', 3)).toBe('Replies');
    });
});
