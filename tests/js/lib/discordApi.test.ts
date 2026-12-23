import { DISCORD_REQUEST_TIMEOUT_SECONDS, discordAdminApi, discordUserApi } from '@/lib/discord-api';
import { beforeEach, describe, expect, it, vi } from 'vitest';

// The Discord pages talk to the Discord package's JSON routes with fetch, outside Inertia, so the PHP tests of the pages never
// see what the browser sends or how it reads a refusal.

const fetchMock = vi.fn<typeof fetch>();

const answer = (status: number, body?: unknown, statusText = '') =>
    new Response(body === undefined ? null : JSON.stringify(body), { status, statusText, headers: { 'Content-Type': 'application/json' } });

beforeEach(() => {
    fetchMock.mockReset();
    vi.stubGlobal('fetch', fetchMock);
    document.head.innerHTML = '<meta name="csrf-token" content="token">';
});

const sent = () => {
    const [url, init] = fetchMock.mock.calls[0];

    return { url, method: init?.method ?? 'GET', headers: init?.headers as Record<string, string>, body: init?.body };
};

describe('the Discord API', () => {
    it('sends a mapping as JSON with the CSRF token and reads the answer', async () => {
        fetchMock.mockResolvedValue(answer(201, { data: { id: 3 } }));

        const created = await discordAdminApi.createRoleMapping({
            spatie_role_name: 'moderator',
            discord_role_id: '42',
            sync_to_discord: true,
            sync_from_discord: false,
        });

        expect(created).toEqual({ data: { id: 3 } });
        expect(sent()).toMatchObject({ url: '/discord/admin/role-mappings', method: 'POST' });
        expect(sent().headers).toMatchObject({ 'Content-Type': 'application/json', 'X-CSRF-TOKEN': 'token', Accept: 'application/json' });
        expect(JSON.parse(String(sent().body))).toEqual({
            spatie_role_name: 'moderator',
            discord_role_id: '42',
            sync_to_discord: true,
            sync_from_discord: false,
        });
    });

    it('reads an empty answer as nothing', async () => {
        fetchMock.mockResolvedValue(new Response(null, { status: 204 }));

        await expect(discordAdminApi.deleteRoleMapping(3)).resolves.toBeUndefined();
        expect(sent()).toMatchObject({ url: '/discord/admin/role-mappings/3', method: 'DELETE' });
    });

    it('throws the server’s own words for a refusal', async () => {
        fetchMock.mockResolvedValue(answer(422, { message: 'Set DISCORD_GUILD_ID first.' }, 'Unprocessable Content'));

        await expect(discordAdminApi.listDiscordRoles()).rejects.toThrow('Set DISCORD_GUILD_ID first.');
    });

    it('falls back to the status for a refusal without words, or one that is not JSON', async () => {
        fetchMock.mockResolvedValueOnce(answer(500, {}, 'Internal Server Error'));
        await expect(discordAdminApi.syncStatus()).rejects.toThrow('Internal Server Error');

        fetchMock.mockResolvedValueOnce(new Response('<html>', { status: 502 }));
        await expect(discordAdminApi.syncStatus()).rejects.toThrow('Request failed');
    });

    it('gives up on a request that gets no answer, and says so, so a page does not wait for ever', async () => {
        vi.useFakeTimers();
        fetchMock.mockImplementation(
            (_url, init) =>
                new Promise((_resolve, reject) => {
                    init?.signal?.addEventListener('abort', () => reject(new DOMException('The operation was aborted.', 'AbortError')));
                }),
        );

        const asked = discordAdminApi.listRoleMappings();
        const failed = expect(asked).rejects.toThrow(`The site did not answer within ${DISCORD_REQUEST_TIMEOUT_SECONDS} seconds.`);

        await vi.advanceTimersByTimeAsync(DISCORD_REQUEST_TIMEOUT_SECONDS * 1000);
        await failed;
        vi.useRealTimers();
    });

    it('says that the site could not be reached when the request never left', async () => {
        fetchMock.mockRejectedValue(new TypeError('Failed to fetch'));

        await expect(discordAdminApi.listRoleMappings()).rejects.toThrow('The site could not be reached (Failed to fetch).');
    });

    it('stops waiting once the answer is in', async () => {
        vi.useFakeTimers();
        fetchMock.mockResolvedValue(answer(200, { data: [] }));

        await expect(discordAdminApi.listRoleMappings()).resolves.toEqual({ data: [] });
        expect(vi.getTimerCount()).toBe(0);
        vi.useRealTimers();
    });

    it('asks to sync a member only with the options that were set', async () => {
        fetchMock.mockImplementation(async () => answer(200, {}));

        await discordAdminApi.syncUser(7);
        await discordAdminApi.syncUser(7, { sync: true, dryRun: true });

        expect(fetchMock.mock.calls.map(([url]) => url)).toEqual(['/discord/admin/sync/users/7', '/discord/admin/sync/users/7?sync=1&dry_run=1']);
    });

    it('pages the failures, and asks for the unresolved ones only when told', async () => {
        fetchMock.mockImplementation(async () => answer(200, { data: [] }));

        await discordAdminApi.listSyncFailures();
        await discordAdminApi.listSyncFailures({ page: 2, perPage: 50, unresolved: true });
        await discordAdminApi.listSyncFailures({ page: 0, unresolved: false });

        expect(fetchMock.mock.calls.map(([url]) => url)).toEqual([
            '/discord/admin/sync/failures?per_page=15',
            '/discord/admin/sync/failures?per_page=50&page=2&unresolved=1',
            '/discord/admin/sync/failures?per_page=15',
        ]);
    });

    it('sends a member’s notification choices under `preferences`', async () => {
        fetchMock.mockResolvedValue(answer(200, { preferences: { forum: false } }));

        await discordUserApi.updateNotificationPreferences({ forum: false });

        expect(sent()).toMatchObject({ url: '/discord/user/notification-preferences', method: 'PUT' });
        expect(JSON.parse(String(sent().body))).toEqual({ preferences: { forum: false } });
    });
});
