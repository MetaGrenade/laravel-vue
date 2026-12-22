import { usePaymentSetupNotice } from '@/composables/usePaymentSetupNotice';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';

const page = reactive<{ props: Record<string, any> }>({ props: {} });

vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }));

const signedInAs = (roles: string[], permissions: string[] = []) => {
    page.props.auth = { user: { id: 1, roles: roles.map((name) => ({ name })) }, permissions };
};

beforeEach(() => {
    page.props = { auth: { user: null, permissions: [] } };
});

describe('usePaymentSetupNotice', () => {
    it('tells a visitor only that card payments are not open, and nothing about keys', () => {
        const { notSetUp, couldNotStart } = usePaymentSetupNotice();

        expect(notSetUp.value).toBe('Card payments are not available yet. Please check back later.');
        expect(couldNotStart.value).toBe('The payment form could not be loaded. Please try again later.');
        expect(notSetUp.value).not.toMatch(/key|Stripe|\.env/i);
        expect(couldNotStart.value).not.toMatch(/key|Stripe|\.env/i);
    });

    it('tells a member who is not staff the same', () => {
        signedInAs(['user'], ['forums.post']);

        expect(usePaymentSetupNotice().notSetUp.value).not.toMatch(/key/i);
    });

    it('tells staff who look after billing what to set', () => {
        signedInAs(['editor'], ['billing.acp.view']);
        const { notSetUp, couldNotStart } = usePaymentSetupNotice();

        expect(notSetUp.value).toContain('STRIPE_KEY');
        expect(notSetUp.value).toContain('Only staff see this');
        expect(couldNotStart.value).toContain('STRIPE_KEY');
    });

    it('tells an administrator, whose role need not list the permission', () => {
        signedInAs(['admin']);

        expect(usePaymentSetupNotice().notSetUp.value).toContain('STRIPE_KEY');
    });
});
