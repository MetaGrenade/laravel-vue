import { useInertiaPagination, type PaginationMeta } from '@/composables/useInertiaPagination';
import { describe, expect, it, vi } from 'vitest';
import { nextTick, ref } from 'vue';

const meta = (overrides: Partial<PaginationMeta> = {}): PaginationMeta => ({
    current_page: 1,
    last_page: 4,
    per_page: 10,
    total: 35,
    from: 1,
    to: 10,
    ...overrides,
});

describe('useInertiaPagination', () => {
    it('says which rows are shown, in the words of the list', () => {
        const { rangeLabel } = useInertiaPagination({ meta: meta({ current_page: 4, from: 31, to: 35 }), itemLabel: 'thread' });

        expect(rangeLabel.value).toBe('Showing 31-35 of 35 threads');
    });

    it('takes an irregular plural and the singular for one row', () => {
        expect(useInertiaPagination({ meta: meta(), itemLabel: 'reply', itemLabelPlural: 'replies' }).rangeLabel.value).toBe(
            'Showing 1-10 of 35 replies',
        );
        expect(useInertiaPagination({ meta: meta({ total: 1, last_page: 1, to: 1 }), itemLabel: 'reply' }).rangeLabel.value).toBe(
            'Showing 1-1 of 1 reply',
        );
    });

    it('says the list is empty, in its own words when given some', () => {
        expect(useInertiaPagination({ meta: meta({ total: 0, from: null, to: null }), itemLabel: 'order' }).rangeLabel.value).toBe(
            'No orders to display',
        );
        expect(useInertiaPagination({ meta: { total: 0 }, emptyLabel: 'Nothing yet' }).rangeLabel.value).toBe('Nothing yet');
    });

    it('works out what the server left out from the rows it has', () => {
        // A list the server sent without a pager (the admin lists that had no `meta`): every row on one page.
        const { meta: derived, pageCount, rangeLabel } = useInertiaPagination({ meta: null, itemsLength: 7 });

        expect(derived.value).toEqual({ current_page: 1, last_page: 1, per_page: 7, total: 7, from: 1, to: 7 });
        expect(pageCount.value).toBe(1);
        expect(rangeLabel.value).toBe('Showing 1-7 of 7 items');
    });

    it('works out the range of a later page and the number of pages', () => {
        const { meta: derived, pageCount } = useInertiaPagination({ meta: { current_page: 3, per_page: 10, total: 25 } });

        expect(derived.value).toMatchObject({ from: 21, to: 25, last_page: 3 });
        expect(pageCount.value).toBe(3);
    });

    it('does not fall over on values that are not numbers', () => {
        const { meta: derived } = useInertiaPagination({
            meta: { current_page: 'x' as unknown as number, per_page: 0, total: Number.NaN },
            itemsLength: 4,
            defaultPerPage: 15,
        });

        expect(derived.value.current_page).toBe(1);
        expect(derived.value.per_page).toBe(4);
        expect(derived.value.total).toBe(4);
    });

    it('asks to go to the page that was picked', async () => {
        const onNavigate = vi.fn();
        const { page } = useInertiaPagination({ meta: meta(), onNavigate });

        page.value = 3;
        await nextTick();

        expect(onNavigate).toHaveBeenCalledExactlyOnceWith(3);
    });

    it('keeps a picked page inside the list, and goes there instead', async () => {
        const onNavigate = vi.fn();
        const { page } = useInertiaPagination({ meta: meta(), onNavigate });

        page.value = 99;
        await nextTick();
        await nextTick();

        expect(page.value).toBe(4);
        expect(onNavigate).toHaveBeenCalledExactlyOnceWith(4);

        page.value = 0;
        await nextTick();
        await nextTick();

        // The server still says page 1, so going back to it is not a visit.
        expect(page.value).toBe(1);
        expect(onNavigate).toHaveBeenCalledOnce();
    });

    it('follows the page the server says it is on, without asking to go there again', async () => {
        const onNavigate = vi.fn();
        const source = ref(meta());
        const { page } = useInertiaPagination({ meta: source, onNavigate });

        source.value = meta({ current_page: 2, from: 11, to: 20 });
        await nextTick();
        await nextTick();

        expect(page.value).toBe(2);
        expect(onNavigate).not.toHaveBeenCalled();
    });

    it('moves the page without asking to go there when told not to', async () => {
        const onNavigate = vi.fn();
        const { page, setPage } = useInertiaPagination({ meta: meta(), onNavigate });

        setPage(2, { emitNavigate: false });
        await nextTick();

        expect(page.value).toBe(2);
        expect(onNavigate).not.toHaveBeenCalled();

        setPage(3);
        await nextTick();

        expect(onNavigate).toHaveBeenCalledExactlyOnceWith(3);
    });
});
