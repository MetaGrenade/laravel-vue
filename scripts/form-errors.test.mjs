// What a page reads from a form's errors: of a list, or of a button that has no field: `npm run bundle:test`.
// The helper is TypeScript; Node strips the types when it imports the file.

import assert from 'node:assert/strict';
import { describe, test } from 'node:test';
import { firstErrorUnder, firstMessage } from '../resources/js/lib/formErrors.ts';

describe('firstErrorUnder', () => {
    test('finds the error of an item by the key the server gives it', () => {
        assert.equal(firstErrorUnder({ 'options.1.label': 'Option 2 needs a label.' }, 'options.1'), 'Option 2 needs a label.');
        assert.equal(firstErrorUnder({ 'features.7': 'Too long.' }, 'features'), 'Too long.');
    });

    test('finds the error of the list itself', () => {
        assert.equal(firstErrorUnder({ features: 'Too many.' }, 'features'), 'Too many.');
    });

    test('puts the error of the list before the errors of its items', () => {
        assert.equal(firstErrorUnder({ 'features.0': 'Item.', features: 'List.' }, 'features'), 'List.');
    });

    test('takes the first of several items, in the order they came', () => {
        assert.equal(firstErrorUnder({ 'features.4': 'Fifth.', 'features.2': 'Third.' }, 'features'), 'Fifth.');
    });

    test('does not take item 10 for item 1, or a field whose name only starts the same way', () => {
        const errors = { 'options.10.label': 'Tenth.', optionsCount: 'Other.', 'options_extra.0': 'Other.' };

        assert.equal(firstErrorUnder(errors, 'options.1'), undefined);
        assert.equal(firstErrorUnder(errors, 'options'), 'Tenth.');
        assert.equal(firstErrorUnder(errors, 'options.10'), 'Tenth.');
    });

    test('says nothing when there is nothing, and ignores an empty message', () => {
        assert.equal(firstErrorUnder({}, 'features'), undefined);
        assert.equal(firstErrorUnder({ 'features.0': '' }, 'features'), undefined);
        assert.equal(firstErrorUnder({ 'features.0': undefined }, 'features'), undefined);
    });
});

describe('firstMessage', () => {
    test('takes the first message, whatever key it is under', () => {
        assert.equal(firstMessage({ user: 'You cannot ignore a moderator.' }), 'You cannot ignore a moderator.');
        assert.equal(firstMessage({ post_id: 'That reply is not in this thread.', other: 'Second.' }), 'That reply is not in this thread.');
    });

    test('takes the first of a list of messages', () => {
        assert.equal(firstMessage({ user: ['First.', 'Second.'] }), 'First.');
    });

    test('skips what is not words, and says nothing when there are none', () => {
        assert.equal(firstMessage({ a: '', b: undefined, c: null, d: [], e: 7, f: 'Words.' }), 'Words.');
        assert.equal(firstMessage({}), undefined);
        assert.equal(firstMessage({ a: '' }), undefined);
    });
});
