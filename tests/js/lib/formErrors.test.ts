import { firstErrorUnder, firstMessage } from '@/lib/formErrors';
import { describe, expect, it } from 'vitest';

// docs/development.md, "Errors under a list": a list is checked item by item and an error comes back under the item's own key.

describe('firstErrorUnder', () => {
    it('finds the error of any item, not only the first', () => {
        expect(firstErrorUnder({ 'features.7': 'Feature 8 is too long.' }, 'features')).toBe('Feature 8 is too long.');
        expect(firstErrorUnder({ 'options.3.label': 'Option 4 needs a label.' }, 'options')).toBe('Option 4 needs a label.');
    });

    it('puts the error of the list as a whole first', () => {
        expect(firstErrorUnder({ 'options.1.label': 'Option 2 needs a label.', options: 'Give at least two options.' }, 'options')).toBe(
            'Give at least two options.',
        );
    });

    it('gives the items in the order the server sent them', () => {
        expect(firstErrorUnder({ 'features.4': 'fifth', 'features.1': 'second' }, 'features')).toBe('fifth');
    });

    it('reads one item when asked, without its neighbours that share the first digits', () => {
        const errors = { 'options.10.label': 'Option 11 needs a label.', 'options.1.label': 'Option 2 needs a label.' };

        expect(firstErrorUnder(errors, 'options.1')).toBe('Option 2 needs a label.');
        expect(firstErrorUnder({ 'options.10.label': 'Option 11 needs a label.' }, 'options.1')).toBeUndefined();
    });

    it('does not take a field whose name only starts the same way', () => {
        expect(firstErrorUnder({ features_note: 'Too long.' }, 'features')).toBeUndefined();
    });

    it('skips empty messages', () => {
        expect(firstErrorUnder({ features: '', 'features.2': '', 'features.3': 'Too long.' }, 'features')).toBe('Too long.');
        expect(firstErrorUnder({}, 'features')).toBeUndefined();
    });
});

describe('firstMessage', () => {
    it('gives the first message under any key, from a string or a list', () => {
        expect(firstMessage({ user: 'You cannot follow yourself.' })).toBe('You cannot follow yourself.');
        expect(firstMessage({ post_id: ['That post is gone.', 'Another.'] })).toBe('That post is gone.');
    });

    it('passes over keys that hold nothing to say', () => {
        expect(firstMessage({ a: '', b: [], c: null, d: 42, e: 'Said.' })).toBe('Said.');
        expect(firstMessage({})).toBeUndefined();
    });
});
