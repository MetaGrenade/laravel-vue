import { BELL_LIMIT, notificationFromPush, withPushedNotification, type BellState } from '@/lib/notifications';
import type { NotificationItem } from '@/types';
import { describe, expect, it } from 'vitest';

// docs/notifications.md: what Laravel pushes over the websocket is the notification's own fields at the top level, not a stored row.

const now = new Date('2027-01-01T12:00:00Z');

const item = (id: string): NotificationItem => ({
    id,
    type: 'reply',
    title: `Notification ${id}`,
    excerpt: null,
    url: null,
    data: {},
    created_at: null,
    created_at_for_humans: null,
    read_at: null,
});

describe('notificationFromPush', () => {
    it('reads a flat push, without the id and the type in its data', () => {
        const line = notificationFromPush({ id: 'n1', type: 'App\\Notifications\\Reply', title: 'New reply', url: '/t/1', excerpt: 'Hi' }, now);

        expect(line).toEqual({
            id: 'n1',
            type: 'App\\Notifications\\Reply',
            title: 'New reply',
            excerpt: 'Hi',
            url: '/t/1',
            data: { title: 'New reply', url: '/t/1', excerpt: 'Hi' },
            created_at: now.toISOString(),
            created_at_for_humans: 'Just now',
            read_at: null,
        });
    });

    it('reads a stored row, with its fields under data', () => {
        const line = notificationFromPush({ id: 'n2', type: 'x', data: { title: 'Stored' }, created_at: '2026-12-31T00:00:00Z' }, now);

        expect(line?.title).toBe('Stored');
        expect(line?.created_at).toBe('2026-12-31T00:00:00Z');
    });

    it('titles it the way the server titles the page’s own list', () => {
        expect(notificationFromPush({ id: 'n3', thread_title: 'A thread' }, now)?.title).toBe('A thread');
        expect(notificationFromPush({ id: 'n4', title: '   ' }, now)?.title).toBe('Notification');
    });

    it('drops what it cannot tell apart', () => {
        expect(notificationFromPush({ title: 'No id' }, now)).toBeNull();
        expect(notificationFromPush({ id: '' }, now)).toBeNull();
        expect(notificationFromPush({ id: 5 }, now)).toBeNull();
        expect(notificationFromPush(null, now)).toBeNull();
        expect(notificationFromPush(['n5'], now)).toBeNull();
        expect(notificationFromPush('n6', now)).toBeNull();
    });
});

describe('withPushedNotification', () => {
    it('puts a new alert at the top and counts it', () => {
        const state: BellState = { items: [item('a')], unreadCount: 1, hasMore: false };

        const next = withPushedNotification(state, item('b'));

        expect(next.items.map((line) => line.id)).toEqual(['b', 'a']);
        expect(next.unreadCount).toBe(2);
        expect(next.hasMore).toBe(false);
    });

    it('does not count an alert twice when it is pushed again', () => {
        const state: BellState = { items: [item('a'), item('b')], unreadCount: 2, hasMore: false };

        const next = withPushedNotification(state, { ...item('b'), title: 'Newer words' });

        expect(next.items.map((line) => line.id)).toEqual(['b', 'a']);
        expect(next.items[0].title).toBe('Newer words');
        expect(next.unreadCount).toBe(2);
    });

    it('keeps to the limit and says there are more', () => {
        const items = Array.from({ length: BELL_LIMIT }, (_, index) => item(`old-${index}`));
        const next = withPushedNotification({ items, unreadCount: BELL_LIMIT, hasMore: false }, item('new'));

        expect(next.items).toHaveLength(BELL_LIMIT);
        expect(next.items[0].id).toBe('new');
        expect(next.items.at(-1)?.id).toBe(`old-${BELL_LIMIT - 2}`);
        expect(next.unreadCount).toBe(BELL_LIMIT + 1);
        expect(next.hasMore).toBe(true);
    });

    it('leaves the state it was given alone', () => {
        const state: BellState = { items: [item('a')], unreadCount: 1, hasMore: false };

        withPushedNotification(state, item('b'));

        expect(state.items.map((line) => line.id)).toEqual(['a']);
        expect(state.unreadCount).toBe(1);
    });
});
