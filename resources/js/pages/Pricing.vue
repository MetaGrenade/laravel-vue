<script setup lang="ts">
import { stripeAppearance, useStripeAppearanceSync } from '@/lib/stripeAppearance';
import { computed, onBeforeUnmount, ref, shallowRef } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import PromotionCodeField from '@/components/PromotionCodeField.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Separator } from '@/components/ui/separator';
import { Check, ShieldCheck } from '@lucide/vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { describeGiven } from '@/lib/entitlements';
import { usePaymentSetupNotice } from '@/composables/usePaymentSetupNotice';
import type { PlanGiven } from '@/types/entitlements';

interface Plan {
    id: number;
    name: string;
    slug: string;
    price: number;
    interval: string;
    currency: string;
    features: string[];
    entitlements: PlanGiven[];
    stripe_price_id: string;
    /** Free days before the first payment, for a customer who is eligible. */
    trial_days: number | null;
}

interface Props {
    plans: Plan[];
    /** Whether the trials are for this visitor: a customer gets one, and a visitor has had none. */
    trial_eligible: boolean;
}

type StripeInstance = any;
type StripeElementsInstance = any;
type StripePaymentElementInstance = any;

const props = defineProps<Props>();

const page = usePage<{ billing?: { stripeKey?: string | null }; auth: { user: { email: string } | null } }>();
const stripeKey = computed(() => page.props.billing?.stripeKey ?? null);
const isStripeConfigured = computed(() => Boolean(stripeKey.value));
// What to say when there is no card form: which setting is missing is for billing staff, not for the visitor.
const { notSetUp: paymentsNotSetUp, couldNotStart: paymentsCouldNotStart } = usePaymentSetupNotice();

const email = ref(page.props.auth.user?.email ?? '');
/** Whether there is an account to check a code for: a visitor gets one when the payment form is loaded. */
const hasAccount = ref(page.props.auth.user !== null);
const promotionCode = ref('');
const selectedPlanId = ref<number | null>(props.plans[0]?.id ?? null);
/** The days of free trial the chosen plan gives this visitor (none if they are not eligible). */
const trialDays = computed(() => (props.trial_eligible ? (props.plans.find((plan) => plan.id === selectedPlanId.value)?.trial_days ?? null) : null));
const setupIntentSecret = ref<string | null>(null);
const paymentError = ref<string | null>(null);
const successMessage = ref<string | null>(null);
const setupLoading = ref(false);
const subscribing = ref(false);
const confirmingPayment = ref(false);

const stripe = shallowRef<StripeInstance | null>(null);
const elements = shallowRef<StripeElementsInstance | null>(null);

useStripeAppearanceSync(elements);
const paymentElement = shallowRef<StripePaymentElementInstance | null>(null);
const paymentElementReady = ref(false);
const lastStripeKey = ref<string | null>(null);

let stripeScriptPromise: Promise<void> | null = null;

const formatCurrency = (amount: number, currency: string) => {
    const formatter = new Intl.NumberFormat(undefined, {
        style: 'currency',
        currency: currency.toUpperCase(),
    });

    return formatter.format(amount / 100);
};

const ensureStripeJsLoaded = async () => {
    if (typeof window === 'undefined') {
        return;
    }

    if ((window as any).Stripe) {
        return;
    }

    if (!stripeScriptPromise) {
        stripeScriptPromise = new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = 'https://js.stripe.com/v3';
            script.async = true;
            script.onload = () => resolve();
            script.onerror = () => reject(new Error('Unable to load Stripe.js'));
            document.head.appendChild(script);
        });
    }

    await stripeScriptPromise;
};

const resolveStripe = async (): Promise<StripeInstance | null> => {
    if (!stripeKey.value) {
        return null;
    }

    await ensureStripeJsLoaded();

    const factory = (window as any).Stripe as ((key: string) => StripeInstance) | undefined;

    if (!factory) {
        return null;
    }

    if (!stripe.value || lastStripeKey.value !== stripeKey.value) {
        stripe.value = factory(stripeKey.value);
        lastStripeKey.value = stripeKey.value;
    }

    return stripe.value;
};

const teardownElements = () => {
    paymentElementReady.value = false;

    if (paymentElement.value) {
        paymentElement.value.destroy();
        paymentElement.value = null;
    }

    if (elements.value) {
        elements.value = null;
    }
};

const mountPaymentElement = async (secret: string) => {
    if (!stripeKey.value) {
        return;
    }

    let stripeInstance: StripeInstance | null = null;

    try {
        stripeInstance = await resolveStripe();
    } catch (error: unknown) {
        paymentError.value = error instanceof Error ? error.message : 'Stripe.js failed to load.';
        return;
    }

    if (!stripeInstance) {
        paymentError.value = paymentsCouldNotStart.value;
        return;
    }

    teardownElements();

    elements.value = stripeInstance.elements({
        clientSecret: secret,
        appearance: stripeAppearance(),
    });

    paymentElement.value = elements.value.create('payment');
    paymentElement.value.mount('#pricing-payment-element');
    paymentElement.value.on('ready', () => {
        paymentElementReady.value = true;
    });
};

const startCheckout = async () => {
    if (!selectedPlanId.value) {
        paymentError.value = 'Select a plan to continue.';
        return;
    }

    if (!isStripeConfigured.value) {
        paymentError.value = paymentsNotSetUp.value;
        return;
    }

    if (!page.props.auth.user && !email.value) {
        paymentError.value = 'Please provide an email to create your account.';
        return;
    }

    setupLoading.value = true;
    paymentError.value = null;
    successMessage.value = null;

    try {
        const response = await fetch(route('pricing.intent'), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content ?? '',
            },
            body: JSON.stringify({
                plan_id: selectedPlanId.value,
                email: email.value || undefined,
            }),
        });

        const payload = await response.json().catch(() => ({}));

        if (!response.ok) {
            const firstError = payload?.errors ? Object.values(payload.errors as Record<string, string[]>)[0]?.[0] : null;
            paymentError.value = payload?.message ?? firstError ?? 'Unable to start the checkout session.';
            return;
        }

        hasAccount.value = true;
        setupIntentSecret.value = payload?.client_secret ?? null;

        if (setupIntentSecret.value) {
            await mountPaymentElement(setupIntentSecret.value);
        }
    } catch (error: unknown) {
        paymentError.value = error instanceof Error ? error.message : 'Unable to start checkout right now.';
    } finally {
        setupLoading.value = false;
    }
};

const subscribe = async () => {
    if (!selectedPlanId.value) {
        paymentError.value = 'Select a plan to continue.';
        return;
    }

    if (!stripe.value || !elements.value) {
        paymentError.value = 'Start checkout to load the secure payment form.';
        return;
    }

    subscribing.value = true;
    paymentError.value = null;
    successMessage.value = null;

    try {
        const { error: submitError } = await elements.value.submit();

        if (submitError) {
            paymentError.value = submitError.message ?? 'Your payment details need attention.';
            return;
        }

        const confirmation = await stripe.value.confirmSetup({
            elements: elements.value,
            redirect: 'if_required',
        });

        if (confirmation.error) {
            paymentError.value = confirmation.error.message ?? 'Stripe rejected the payment method.';
            return;
        }

        const paymentMethodId = confirmation.setupIntent?.payment_method;

        if (!paymentMethodId) {
            paymentError.value = 'Stripe did not return a payment method identifier.';
            return;
        }

        const response = await fetch(route('pricing.subscribe'), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content ?? '',
            },
            body: JSON.stringify({
                plan_id: selectedPlanId.value,
                payment_method: paymentMethodId,
                promotion_code: promotionCode.value.trim() || null,
            }),
        });

        const payload = await response.json().catch(() => ({}));

        if (response.status === 409 && payload?.status === 'requires_action' && payload?.client_secret) {
            confirmingPayment.value = true;
            const result = await stripe.value.confirmCardPayment(payload.client_secret, { payment_method: paymentMethodId });
            confirmingPayment.value = false;

            if (result.error) {
                paymentError.value = result.error.message ?? 'Additional confirmation failed.';
                return;
            }

            successMessage.value = 'Payment confirmed! Redirecting you to billing...';
            await router.visit(route('settings.billing.index'));
            return;
        }

        if (!response.ok) {
            const firstError = payload?.errors ? Object.values(payload.errors as Record<string, string[]>)[0]?.[0] : null;
            paymentError.value = payload?.message ?? firstError ?? 'Unable to activate the subscription.';
            return;
        }

        successMessage.value = 'Subscription activated successfully. Opening billing...';
        await router.visit(route('settings.billing.index'));
    } finally {
        subscribing.value = false;
    }
};

onBeforeUnmount(() => {
    teardownElements();
});
</script>

<template>
    <AppLayout>
        <Head title="Pricing" />

        <div class="flex flex-col gap-10 px-4 py-10">
            <section class="mx-auto w-full max-w-2xl px-2 py-4 text-center">
                <p class="eyebrow">Pricing</p>
                <h1 class="mt-3 text-3xl font-semibold tracking-tight sm:text-4xl">Simple plans that scale with you</h1>
                <p class="mt-4 text-muted-foreground">
                    Pick a plan, add your payment details, and we'll create your account and start the subscription instantly.
                </p>
                <p class="mt-4 inline-flex items-center gap-2 text-sm text-muted-foreground">
                    <ShieldCheck class="size-4 text-success" />
                    Secure checkout powered by Stripe
                </p>
            </section>

            <section :class="['grid gap-6', props.plans.length && 'lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]']">
                <div class="space-y-4">
                    <div class="grid gap-4 md:grid-cols-2">
                        <Card
                            v-for="plan in props.plans"
                            :key="plan.id"
                            :class="[
                                'relative gap-4 transition-colors',
                                plan.id === selectedPlanId ? 'border-primary ring-1 ring-primary' : 'hover:border-foreground/20',
                            ]"
                        >
                            <CardHeader>
                                <CardTitle as="h2" class="text-base">{{ plan.name }}</CardTitle>
                                <p class="mt-2">
                                    <span class="text-3xl font-semibold tracking-tight tabular-nums">{{
                                        formatCurrency(plan.price, plan.currency)
                                    }}</span>
                                    <span class="text-sm text-muted-foreground"> / {{ plan.interval }}</span>
                                </p>
                                <p v-if="props.trial_eligible && plan.trial_days" class="text-sm font-medium text-primary">
                                    {{ plan.trial_days }}-day free trial
                                </p>
                                <CardDescription>
                                    {{ plan.features[0] ?? 'Built for engaged members.' }}
                                </CardDescription>
                            </CardHeader>
                            <CardContent class="flex-1">
                                <ul class="space-y-2.5 text-sm">
                                    <li v-for="given in plan.entitlements" :key="given.key" class="flex items-start gap-2">
                                        <Check class="mt-0.5 size-4 shrink-0 text-primary" />
                                        <span class="font-medium">{{ describeGiven(given) }}</span>
                                    </li>
                                    <li v-for="feature in plan.features" :key="feature" class="flex items-start gap-2">
                                        <Check class="mt-0.5 size-4 shrink-0 text-primary" />
                                        <span>{{ feature }}</span>
                                    </li>
                                    <li v-if="!plan.features.length && !plan.entitlements.length" class="text-muted-foreground">
                                        Includes the basics you need to launch.
                                    </li>
                                </ul>
                            </CardContent>
                            <CardFooter class="flex flex-col gap-2">
                                <Button
                                    :variant="plan.id === selectedPlanId ? 'default' : 'outline'"
                                    class="w-full"
                                    @click="
                                        () => {
                                            selectedPlanId = plan.id;
                                            startCheckout();
                                        }
                                    "
                                >
                                    {{ plan.id === selectedPlanId ? 'Selected' : 'Choose plan' }}
                                </Button>
                            </CardFooter>
                        </Card>
                    </div>
                    <div v-if="!props.plans.length" class="rounded-xl border border-dashed bg-card p-8 text-center text-sm text-muted-foreground">
                        No plans are available right now.
                    </div>
                </div>

                <!-- No plan, nothing to pay for: the checkout form would only ask for an email and a card for nothing. -->
                <div v-if="props.plans.length">
                    <Card class="lg:sticky lg:top-20">
                        <CardHeader>
                            <CardTitle as="h2" class="text-lg">Checkout</CardTitle>
                            <CardDescription>Enter your email and payment details to activate your subscription.</CardDescription>
                        </CardHeader>
                        <CardContent class="space-y-4">
                            <div class="space-y-2">
                                <Label for="pricing-email">Email</Label>
                                <Input id="pricing-email" v-model="email" :disabled="$page.props.auth.user !== null" placeholder="you@example.com" />
                                <p class="text-xs text-muted-foreground">We'll create or connect your account with this email.</p>
                            </div>
                            <Separator />
                            <div class="grid gap-3">
                                <div v-if="!isStripeConfigured" class="rounded-lg border border-dashed p-3 text-sm text-muted-foreground">
                                    {{ paymentsNotSetUp }}
                                </div>
                                <div v-else id="pricing-payment-element" class="min-h-10" />
                                <p v-if="isStripeConfigured && !paymentElementReady" class="text-sm text-muted-foreground">
                                    Load the payment form to continue.
                                </p>
                            </div>
                            <PromotionCodeField
                                v-if="hasAccount"
                                id="pricing-promotion-code"
                                v-model="promotionCode"
                                :plan-id="selectedPlanId"
                                :check-url="route('pricing.promotion-code')"
                            />
                            <p v-if="trialDays" class="text-sm text-muted-foreground">
                                Your card is not charged for {{ trialDays }} days. Cancel before then and you pay nothing.
                            </p>
                            <div class="flex flex-col gap-2">
                                <Button :disabled="setupLoading" variant="outline" @click="startCheckout">
                                    <span v-if="setupLoading">Preparing checkout…</span>
                                    <span v-else>Load payment form</span>
                                </Button>
                                <Button :disabled="subscribing || !paymentElementReady || confirmingPayment" @click="subscribe">
                                    <span v-if="subscribing">Activating…</span>
                                    <span v-else-if="confirmingPayment">Confirming…</span>
                                    <span v-else>{{ trialDays ? 'Start free trial' : 'Start subscription' }}</span>
                                </Button>
                            </div>
                            <p
                                v-if="paymentError"
                                class="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive"
                            >
                                {{ paymentError }}
                            </p>
                            <p v-if="successMessage" class="rounded-md border border-success/40 bg-success/10 px-3 py-2 text-sm text-success">
                                {{ successMessage }}
                            </p>
                        </CardContent>
                    </Card>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
