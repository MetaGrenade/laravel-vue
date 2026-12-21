import { fixedHeightSizes, POST_COVER_BOX, ratioBoxSizes, THREE_ACROSS } from '@/lib/coverSizes';
import { appendRichText, hasRichTextContent, richTextToPlainText } from '@/lib/richText';
import { describe, expect, it } from 'vitest';

describe('rich text', () => {
    it('reads the words out of the editor HTML', () => {
        expect(richTextToPlainText('<p>Hello&nbsp;<strong>there</strong></p><p>again</p>')).toBe('Hello there again');
    });

    it('sees no text in what the editor leaves after everything was deleted', () => {
        expect(hasRichTextContent('<p></p>')).toBe(false);
        expect(hasRichTextContent('<p>&nbsp; </p><p><br></p>')).toBe(false);
        expect(hasRichTextContent('<p>x</p>')).toBe(true);
    });

    it('puts a quote after what was written, with an empty paragraph to type in between', () => {
        expect(appendRichText('<p>Mine</p>', '<blockquote>Theirs</blockquote>')).toBe('<p>Mine</p><p></p><blockquote>Theirs</blockquote>');
    });

    it('adds no second empty paragraph when one is already there', () => {
        expect(appendRichText('<p>Mine</p><p></p>\n', '<blockquote>Theirs</blockquote>')).toBe('<p>Mine</p><p></p><blockquote>Theirs</blockquote>');
    });

    it('gives the quote alone when nothing was written yet', () => {
        expect(appendRichText('<p></p>', '<blockquote>Theirs</blockquote>')).toBe('<blockquote>Theirs</blockquote>');
    });
});

// docs/images.md: a cover drawn with object-cover in a box that is short for its width needs more pixels across than the box has.
describe('cover sizes', () => {
    it('asks for the width that fills the height of a fixed box', () => {
        // A 3:1 cover in a box 256 px tall is 768 px wide when it fills the height.
        expect(fixedHeightSizes(3, POST_COVER_BOX)).toBe('(min-width: 1280px) max(1200px, 768px), max(100vw, 768px)');
        expect(fixedHeightSizes(1.333, POST_COVER_BOX)).toBe('(min-width: 1280px) max(1200px, 342px), max(100vw, 342px)');
    });

    it('goes by the width of the box when the shape of the cover is not known', () => {
        for (const aspect of [null, undefined, 0, -1, Number.NaN, Number.POSITIVE_INFINITY]) {
            expect(fixedHeightSizes(aspect, POST_COVER_BOX)).toBe('(min-width: 1280px) 1200px, 100vw');
        }
    });

    it('widens a ratio box by how much wider the cover is than the box', () => {
        // A 32:9 cover in a 16:9 box is twice as wide as the box.
        expect(ratioBoxSizes(32 / 9, 16 / 9, THREE_ACROSS)).toBe('(min-width: 1024px) 66vw, (min-width: 640px) 100vw, 200vw');
    });

    it('leaves a ratio box alone for a cover that is narrower than it, or of no known shape', () => {
        expect(ratioBoxSizes(1, 16 / 9, THREE_ACROSS)).toBe('(min-width: 1024px) 33vw, (min-width: 640px) 50vw, 100vw');
        expect(ratioBoxSizes(null, 16 / 9, THREE_ACROSS)).toBe('(min-width: 1024px) 33vw, (min-width: 640px) 50vw, 100vw');
    });

    it('rounds a share of the screen to two decimals', () => {
        expect(ratioBoxSizes(2, 1.5, [{ vw: 33 }])).toBe('44vw');
        expect(ratioBoxSizes(2.1, 1.5, [{ vw: 33 }])).toBe('46.2vw');
        expect(ratioBoxSizes(16 / 9, 1.5, [{ vw: 33 }])).toBe('39.11vw');
    });
});
