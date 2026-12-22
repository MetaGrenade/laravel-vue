import { usePermissions } from '@/composables/usePermissions';
import { computed } from 'vue';

/**
 * What the payment pages (Pricing, Billing, Payment methods) say when the card form cannot be shown. Setting the Stripe key is the
 * operator's job, so only staff who look after billing (`billing.acp.view`) are told which setting is missing; a visitor or member is
 * told that card payments are not open, in words that are theirs.
 */
export function usePaymentSetupNotice() {
    const { hasPermission } = usePermissions();

    const isBillingStaff = computed(() => hasPermission('billing.acp.view'));

    const notSetUp = computed(() =>
        isBillingStaff.value
            ? 'Add your Stripe publishable key (STRIPE_KEY in .env) to show the payment form. Only staff see this.'
            : 'Card payments are not available yet. Please check back later.',
    );

    const couldNotStart = computed(() =>
        isBillingStaff.value
            ? 'Stripe.js could not be started. Check the publishable key (STRIPE_KEY in .env).'
            : 'The payment form could not be loaded. Please try again later.',
    );

    return { isBillingStaff, notSetUp, couldNotStart };
}
