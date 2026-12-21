<script setup lang="ts">
import RecurringPayments from '@/components/commerce/RecurringPayments.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Separator } from '@/components/ui/separator';
import AppLayout from '@/layouts/AppLayout.vue';
import { addressLines } from '@/lib/address';
import { formatBytes } from '@/lib/bytes';
import { formatMoney } from '@/lib/money';
import { hasReceivedPayment, paymentStatusVariant } from '@/lib/orderStatus';
import type { AddressFormValue, OrderDownload, OrderLicenceKeys, RecurringPayment, TaxLineQuote } from '@/types/commerce';
import { Head, Link, router } from '@inertiajs/vue3';
import { Check, CircleAlert, CircleCheck, Clock, Copy, Download, ExternalLink, KeyRound, Undo2, UserPlus } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

interface OrderItem {
    id: number;
    description: string | null;
    quantity: number;
    unit_price: string;
    subtotal: string;
}

interface Order {
    number: string;
    status: 'pending' | 'processing' | 'completed' | 'cancelled';
    status_label: string;
    payment_status: 'unpaid' | 'paid' | 'failed' | 'partially_refunded' | 'refunded';
    payment_status_label: string;
    currency: string;
    subtotal: string;
    tax_total: string;
    shipping_total: string;
    discount_total: string;
    coupon_code: string | null;
    grand_total: string;
    /** What a gift card paid of it (the end of its code only), and what was left to pay by card. */
    gift_card_total: string;
    gift_card_last_four: string | null;
    amount_due: string;
    refunded_total: string;
    shipment: { carrier?: string; tracking_number?: string; tracking_url?: string } | null;
    customer_email: string | null;
    /** Who a Tebex package is delivered to (the name Tebex knows them by), when it is one. */
    game_account: string | null;
    shipping_method: string | null;
    shipping_address: Partial<AddressFormValue> | null;
    billing_address: Partial<AddressFormValue> | null;
    tax_lines: TaxLineQuote[];
    items: OrderItem[];
}

const props = defineProps<{
    order: Order;
    downloads: OrderDownload[];
    downloadsPending: boolean;
    licenceKeys: OrderLicenceKeys[];
    licenceKeysPending: boolean;
    /** The recurring payments this order started (a Tebex recurring package) and where each stands. */
    subscriptions: RecurringPayment[];
    /** Set for a guest looking at their own guest order: the address an account would need to keep it. */
    claim: { email: string } | null;
}>();

const day = (iso: string) => new Intl.DateTimeFormat(undefined, { dateStyle: 'medium' }).format(new Date(iso));

// The key that was just copied, so its button can say so for a moment.
const copied = ref<string | null>(null);
let copiedTimer: ReturnType<typeof setTimeout> | undefined;

const copyKey = async (key: string, event: MouseEvent) => {
    // Whatever happens, the button answers for a moment.
    const answer = (value: string | null) => {
        copied.value = value;
        clearTimeout(copiedTimer);
        copiedTimer = setTimeout(() => (copied.value = null), 2000);
    };

    try {
        await navigator.clipboard.writeText(key);
        answer(key);
    } catch {
        // No clipboard (the browser refused, or this is not a secure page): select the key instead, so a
        // press of Ctrl+C finishes the job, and say so.
        const code = (event.currentTarget as HTMLElement | null)?.closest('li')?.querySelector('code');
        const selection = window.getSelection();

        if (code && selection) {
            const range = document.createRange();
            range.selectNodeContents(code);
            selection.removeAllRanges();
            selection.addRange(range);
        }

        answer(`select:${key}`);
    }
};

const fileNote = (file: OrderDownload['files'][number]) => {
    switch (file.state) {
        case 'used_up':
            return 'No downloads left. Contact us if you need it again.';
        case 'unavailable':
            return 'Not available right now.';
        default:
            return file.remaining === null ? null : `${file.remaining} ${file.remaining === 1 ? 'download' : 'downloads'} left`;
    }
};

const state = computed<'paid' | 'refunded' | 'waiting' | 'closed'>(() => {
    if (props.order.payment_status === 'refunded') {
        return 'refunded';
    }

    if (hasReceivedPayment(props.order.payment_status)) {
        return 'paid';
    }

    return props.order.status === 'pending' ? 'waiting' : 'closed';
});

// The payment provider tells us a moment after the customer returns. Check a
// handful of times, slowing down as we go (about seven checks over a little more
// than a minute, well inside the status page's own rate limit), then stop: the
// receipt email carries on from there. Each check waits for the last to finish.
const CHECK_DELAYS_MS = [3000, 5000, 8000, 12000, 15000, 15000, 15000];

let timer: ReturnType<typeof setTimeout> | undefined;
let stopped = false;

const scheduleCheck = (attempt: number) => {
    if (stopped || attempt >= CHECK_DELAYS_MS.length || state.value !== 'waiting') {
        return;
    }

    timer = setTimeout(() => {
        router.reload({
            only: ['order', 'downloads', 'downloadsPending', 'licenceKeys', 'licenceKeysPending', 'subscriptions'],
            onFinish: () => scheduleCheck(attempt + 1),
        });
    }, CHECK_DELAYS_MS[attempt]);
};

onMounted(() => scheduleCheck(0));

onBeforeUnmount(() => {
    stopped = true;
    clearTimeout(timer);
    clearTimeout(copiedTimer);
});
</script>

<template>
    <AppLayout>
        <Head :title="`Order ${props.order.number}`" />

        <div class="mx-auto max-w-2xl space-y-6">
            <Card>
                <CardContent class="flex items-start gap-4 pt-6">
                    <CircleCheck v-if="state === 'paid'" class="mt-1 size-8 shrink-0 text-success" />
                    <Undo2 v-else-if="state === 'refunded'" class="mt-1 size-8 shrink-0 text-muted-foreground" />
                    <Clock v-else-if="state === 'waiting'" class="mt-1 size-8 shrink-0 text-muted-foreground" />
                    <CircleAlert v-else class="mt-1 size-8 shrink-0 text-destructive" />

                    <div class="space-y-1">
                        <h1 class="text-2xl font-semibold tracking-tight">
                            <template v-if="state === 'paid'">Thank you for your order</template>
                            <template v-else-if="state === 'refunded'">This order was refunded</template>
                            <template v-else-if="state === 'waiting'">Confirming your payment…</template>
                            <template v-else>This order was not completed</template>
                        </h1>
                        <p class="text-muted-foreground">
                            <template v-if="state === 'paid'">
                                Order {{ props.order.number }} is confirmed<template v-if="props.order.customer_email"
                                    >. A receipt is on its way to {{ props.order.customer_email }}</template
                                >.
                            </template>
                            <template v-else-if="state === 'refunded'">
                                Order {{ props.order.number }} was refunded in full. Depending on your bank, it can take several days for the money to
                                show on your statement.
                            </template>
                            <template v-else-if="state === 'waiting'">
                                We're waiting for the payment provider to confirm order {{ props.order.number }}. This usually takes a few seconds;
                                you can leave this page open.
                            </template>
                            <template v-else>
                                Order {{ props.order.number }} was cancelled and you haven't been charged. Your cart is still waiting if you'd like to
                                try again.
                            </template>
                        </p>
                    </div>
                </CardContent>
            </Card>

            <Card v-if="props.licenceKeys.length || props.licenceKeysPending">
                <CardHeader>
                    <CardTitle class="flex items-center gap-2"><KeyRound class="size-5" /> Your licence keys</CardTitle>
                </CardHeader>
                <CardContent class="space-y-6">
                    <p v-if="!props.licenceKeys.length" class="text-sm text-muted-foreground">
                        Your licence keys will appear here as soon as the payment is confirmed.
                    </p>

                    <section v-for="line in props.licenceKeys" :key="line.item_id" class="space-y-3">
                        <h3 class="font-medium">{{ line.description }}</h3>

                        <ul v-if="line.keys.length" class="divide-y rounded-md border">
                            <li v-for="key in line.keys" :key="key" class="flex flex-wrap items-center justify-between gap-3 p-3">
                                <code class="min-w-0 text-sm break-all select-all">{{ key }}</code>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    :aria-label="`Copy the key for ${line.description}`"
                                    @click="copyKey(key, $event)"
                                >
                                    <Check v-if="copied === key" class="size-4" />
                                    <Copy v-else class="size-4" />
                                    {{ copied === key ? 'Copied' : copied === `select:${key}` ? 'Now press Ctrl+C' : 'Copy' }}
                                </Button>
                            </li>
                        </ul>

                        <p v-if="line.waiting > 0" class="rounded-md border border-dashed p-3 text-sm text-muted-foreground" role="status">
                            <template v-if="line.waiting === line.quantity"
                                >Your {{ line.quantity === 1 ? 'key is' : 'keys are' }} not ready yet.</template
                            >
                            <template v-else
                                >{{ line.waiting }} of your {{ line.quantity }} keys {{ line.waiting === 1 ? 'is' : 'are' }} not ready yet.</template
                            >
                            Your order is paid and safe: the key appears here as soon as it is ready, so open this page again a little later.
                        </p>
                    </section>

                    <p v-if="props.licenceKeys.some((line) => line.keys.length)" class="text-xs text-muted-foreground">
                        Keep your keys private: anyone who has one can use it. This page is only shown to you, so open it again whenever you need
                        them.
                    </p>
                </CardContent>
            </Card>

            <Card v-if="props.subscriptions.length">
                <CardHeader>
                    <CardTitle>Recurring payment</CardTitle>
                </CardHeader>
                <CardContent>
                    <RecurringPayments :payments="props.subscriptions" :show-order="false" />
                </CardContent>
            </Card>

            <Card v-if="props.downloads.length || props.downloadsPending">
                <CardHeader>
                    <CardTitle class="flex items-center gap-2"><Download class="size-5" /> Your downloads</CardTitle>
                </CardHeader>
                <CardContent class="space-y-6">
                    <p v-if="!props.downloads.length" class="text-sm text-muted-foreground">
                        Your downloads will appear here as soon as the payment is confirmed.
                    </p>

                    <section v-for="download in props.downloads" :key="download.item_id" class="space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="font-medium">{{ download.description }}</h3>
                            <Badge v-if="download.status === 'expired'" variant="destructive">Expired</Badge>
                            <Badge v-else-if="download.status === 'revoked'" variant="secondary">No longer available</Badge>
                        </div>

                        <p v-if="download.status === 'active' && download.expires_at" class="text-xs text-muted-foreground">
                            Available until {{ day(download.expires_at) }}.
                        </p>

                        <ul class="divide-y rounded-md border">
                            <li v-for="file in download.files" :key="file.id" class="flex flex-wrap items-center justify-between gap-3 p-3">
                                <div class="min-w-0">
                                    <p class="font-medium break-words">{{ file.name }}</p>
                                    <p class="text-xs text-muted-foreground">
                                        {{ formatBytes(file.size) }}
                                        <template v-if="fileNote(file)"> · {{ fileNote(file) }}</template>
                                    </p>
                                    <details class="mt-1 text-xs text-muted-foreground">
                                        <summary class="cursor-pointer">Check the file arrived intact</summary>
                                        <p class="mt-1">
                                            SHA-256: <code class="break-all">{{ file.sha256 }}</code>
                                        </p>
                                    </details>
                                </div>
                                <Button v-if="file.url" as-child size="sm">
                                    <a :href="file.url" download><Download class="size-4" /> Download</a>
                                </Button>
                                <Button v-else size="sm" variant="outline" disabled>Unavailable</Button>
                            </li>
                        </ul>
                    </section>

                    <p v-if="props.downloads.some((download) => download.status === 'active')" class="text-xs text-muted-foreground">
                        These links work for a short while. Open this page again whenever you need a new one.
                    </p>
                </CardContent>
            </Card>

            <Card v-if="props.claim && (state === 'paid' || state === 'waiting')">
                <CardHeader>
                    <CardTitle class="flex items-center gap-2"><UserPlus class="size-5" /> Keep this order in your account</CardTitle>
                </CardHeader>
                <CardContent class="space-y-3 text-sm">
                    <p class="text-muted-foreground">
                        Make an account with <span class="font-medium text-foreground">{{ props.claim.email }}</span> (or sign in to one that uses it)
                        and confirm the address. This order, with its keys and downloads, is then kept in your account, so you can find it again
                        without this link.
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <Button size="sm" as-child>
                            <Link :href="route('register')">Create an account</Link>
                        </Button>
                        <Button size="sm" variant="outline" as-child>
                            <Link :href="route('login')">Sign in</Link>
                        </Button>
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <CardTitle>Order {{ props.order.number }}</CardTitle>
                        <div class="flex gap-2">
                            <Badge variant="secondary">{{ props.order.status_label }}</Badge>
                            <Badge :variant="paymentStatusVariant(props.order.payment_status)">{{ props.order.payment_status_label }}</Badge>
                        </div>
                    </div>
                </CardHeader>
                <CardContent class="space-y-4">
                    <ul class="space-y-3 text-sm">
                        <li v-for="item in props.order.items" :key="item.id" class="flex justify-between gap-3">
                            <span>
                                {{ item.description || 'Item' }}
                                <span class="text-muted-foreground">× {{ item.quantity }}</span>
                            </span>
                            <span class="tabular-nums">{{ formatMoney(item.subtotal, props.order.currency) }}</span>
                        </li>
                    </ul>
                    <Separator />
                    <dl class="space-y-1 text-sm">
                        <div v-if="Number(props.order.shipping_total) > 0" class="flex justify-between">
                            <dt class="text-muted-foreground">
                                Shipping<template v-if="props.order.shipping_method"> ({{ props.order.shipping_method }})</template>
                            </dt>
                            <dd class="tabular-nums">{{ formatMoney(props.order.shipping_total, props.order.currency) }}</dd>
                        </div>
                        <template v-if="props.order.tax_lines.length">
                            <div v-for="line in props.order.tax_lines" :key="line.name" class="flex justify-between">
                                <dt class="text-muted-foreground">{{ line.name }} ({{ line.rate }}%)</dt>
                                <dd class="tabular-nums">{{ formatMoney(line.amount, props.order.currency) }}</dd>
                            </div>
                        </template>
                        <div v-else-if="Number(props.order.tax_total) > 0" class="flex justify-between">
                            <dt class="text-muted-foreground">Tax</dt>
                            <dd class="tabular-nums">{{ formatMoney(props.order.tax_total, props.order.currency) }}</dd>
                        </div>
                        <div v-if="Number(props.order.discount_total) > 0" class="flex justify-between">
                            <dt class="text-muted-foreground">
                                Discount<template v-if="props.order.coupon_code"> ({{ props.order.coupon_code }})</template>
                            </dt>
                            <dd class="tabular-nums">−{{ formatMoney(props.order.discount_total, props.order.currency) }}</dd>
                        </div>
                        <div class="flex justify-between text-base font-semibold">
                            <dt>Total</dt>
                            <dd class="tabular-nums">{{ formatMoney(props.order.grand_total, props.order.currency) }}</dd>
                        </div>
                        <template v-if="Number(props.order.gift_card_total) > 0">
                            <div class="flex justify-between">
                                <dt class="text-muted-foreground">
                                    Gift card<template v-if="props.order.gift_card_last_four">
                                        (ending {{ props.order.gift_card_last_four }})</template
                                    >
                                </dt>
                                <dd class="tabular-nums">−{{ formatMoney(props.order.gift_card_total, props.order.currency) }}</dd>
                            </div>
                            <div class="flex justify-between">
                                <dt class="text-muted-foreground">Paid by card</dt>
                                <dd class="tabular-nums">{{ formatMoney(props.order.amount_due, props.order.currency) }}</dd>
                            </div>
                        </template>
                        <div v-if="props.order.game_account" class="flex justify-between">
                            <dt class="text-muted-foreground">Delivered to</dt>
                            <dd class="font-medium">{{ props.order.game_account }}</dd>
                        </div>
                        <div v-if="Number(props.order.refunded_total) > 0" class="flex justify-between">
                            <dt class="text-muted-foreground">Refunded</dt>
                            <dd class="tabular-nums">−{{ formatMoney(props.order.refunded_total, props.order.currency) }}</dd>
                        </div>
                    </dl>
                </CardContent>
            </Card>

            <Card v-if="props.order.shipment">
                <CardHeader>
                    <CardTitle class="text-base">Tracking</CardTitle>
                </CardHeader>
                <CardContent class="space-y-1 text-sm">
                    <p v-if="props.order.shipment.carrier">{{ props.order.shipment.carrier }}</p>
                    <p v-if="props.order.shipment.tracking_number" class="font-mono">{{ props.order.shipment.tracking_number }}</p>
                    <a
                        v-if="props.order.shipment.tracking_url"
                        :href="props.order.shipment.tracking_url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="inline-flex items-center gap-1 text-primary hover:underline"
                    >
                        Track your parcel <ExternalLink class="size-3.5" />
                    </a>
                </CardContent>
            </Card>

            <div v-if="props.order.shipping_address || props.order.billing_address" class="grid gap-4 sm:grid-cols-2">
                <Card v-if="props.order.shipping_address">
                    <CardHeader>
                        <CardTitle class="text-base">Shipping to</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <address class="text-sm text-muted-foreground not-italic">
                            <span v-for="(line, index) in addressLines(props.order.shipping_address)" :key="index" class="block">{{ line }}</span>
                        </address>
                    </CardContent>
                </Card>
                <Card v-if="props.order.billing_address">
                    <CardHeader>
                        <CardTitle class="text-base">Billing address</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <address class="text-sm text-muted-foreground not-italic">
                            <span v-for="(line, index) in addressLines(props.order.billing_address)" :key="index" class="block">{{ line }}</span>
                        </address>
                    </CardContent>
                </Card>
            </div>

            <div class="flex justify-center gap-3">
                <Button variant="outline" as-child>
                    <Link :href="route('shop.index')">Continue shopping</Link>
                </Button>
                <Button v-if="state === 'closed'" as-child>
                    <Link :href="route('shop.cart')">Back to your cart</Link>
                </Button>
            </div>
        </div>
    </AppLayout>
</template>
