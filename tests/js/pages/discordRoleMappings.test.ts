import DiscordRoleMappings from '@/pages/acp/DiscordRoleMappings.vue';
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

// The role mappings page asks the Discord package for the mappings and Discord for its roles with fetch, after it has loaded. A site
// without Discord set up showed an empty list of Discord roles and nothing to say why (docs/discord-companion.md).

const api = vi.hoisted(() => ({
    listRoleMappings: vi.fn(),
    listDiscordRoles: vi.fn(),
    createRoleMapping: vi.fn(),
    updateRoleMapping: vi.fn(),
    deleteRoleMapping: vi.fn(),
}));

vi.mock('@/lib/discord-api', () => ({ discordAdminApi: api }));

// The layouts read the signed-in person from Inertia; the page's own part is what is tested here. (A vi.mock factory runs before this
// file's imports, so it imports Vue itself.)
const passThrough = vi.hoisted(() => async () => {
    const { defineComponent, h } = await import('vue');

    return {
        default: defineComponent({
            setup:
                (_props, { slots }) =>
                () =>
                    h('div', slots.default?.()),
        }),
    };
});
vi.mock('@/layouts/AppLayout.vue', passThrough);
vi.mock('@/layouts/acp/AdminLayout.vue', passThrough);
vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent } = await import('vue');

    return { Head: defineComponent({ render: () => null }) };
});

const open = (props: Partial<{ canEdit: boolean; discordConfigured: boolean }> = {}) =>
    mount(DiscordRoleMappings, {
        props: { canEdit: true, spatieRoles: ['moderator'], lockedRoles: [], discordConfigured: true, ...props },
    });

beforeEach(() => {
    api.listRoleMappings.mockResolvedValue({ data: [] });
    api.listDiscordRoles.mockResolvedValue({ data: [{ id: '42', name: 'Moderators' }] });
});

describe('the Discord role mappings page', () => {
    it('says what to set when Discord is not set up, and does not ask Discord', async () => {
        const page = open({ discordConfigured: false });
        await flushPromises();

        expect(page.text()).toContain('Discord is not set up on this site');
        expect(page.text()).toContain('DISCORD_BOT_TOKEN');
        expect(page.text()).toContain('DISCORD_GUILD_ID');
        expect(page.text()).toContain('docs/discord-companion.md');
        expect(page.get('#discord-role').attributes('disabled')).toBeDefined();
        expect(page.get('#discord-role').text()).toContain('Discord is not set up');
        expect(
            page
                .findAll('button')
                .find((button) => button.text() === 'Add mapping')
                ?.attributes('disabled'),
        ).toBeDefined();
        expect(api.listDiscordRoles).not.toHaveBeenCalled();
        // The mappings are the site's own, and are listed whether or not Discord is there.
        expect(page.text()).toContain('No mappings yet.');
        expect(page.text()).not.toContain('Loading');
    });

    it('lists the Discord roles when Discord is set up', async () => {
        const page = open();
        await flushPromises();

        expect(page.text()).not.toContain('Discord is not set up');
        expect(page.get('#discord-role').attributes('disabled')).toBeUndefined();
        expect(page.get('#discord-role').text()).toContain('Moderators');
    });

    it('says why the mappings did not load instead of loading for ever', async () => {
        api.listRoleMappings.mockRejectedValue(new Error('The site did not answer within 15 seconds.'));

        const page = open();
        await flushPromises();

        expect(page.text()).toContain('The mappings could not be loaded');
        expect(page.text()).toContain('The site did not answer within 15 seconds.');
        expect(page.text()).not.toContain('Loading');
    });
});
