// What a page reads from a form's errors when the form holds a list: `npm run bundle:test`.
// The helper is TypeScript; Node strips the types when it imports the file.

import assert from 'node:assert/strict';
import { describe, test } from 'node:test';
import { firstErrorUnder } from '../resources/js/lib/formErrors.ts';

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
