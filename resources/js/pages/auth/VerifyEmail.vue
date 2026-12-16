<script setup lang="ts">
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { useI18n } from '@/composables/useI18n';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { LoaderCircle } from '@lucide/vue';

defineProps<{
    status?: string;
    /** The address is one the site made up (a provider gave none), so no link can reach it. */
    madeUpAddress: boolean;
}>();

const { t } = useI18n();

const form = useForm({});

const submit = () => {
    form.post(route('verification.send'));
};
</script>

<template>
    <AuthLayout
        :title="t('auth.verify_email.title')"
        :description="madeUpAddress ? t('auth.verify_email.description_no_address') : t('auth.verify_email.description')"
    >
        <Head :title="t('auth.verify_email.head')" />

        <div
            v-if="status === 'verification-link-sent'"
            class="mb-4 rounded-md border border-success/30 bg-success/10 px-3 py-2 text-center text-sm font-medium text-success"
        >
            {{ t('auth.verify_email.link_sent') }}
        </div>
        <div
            v-else-if="status === 'verification-link-expired'"
            role="alert"
            class="mb-4 rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-center text-sm font-medium text-destructive"
        >
            {{ t('auth.verify_email.link_expired') }}
        </div>
        <div
            v-else-if="status === 'verification-link-not-sent'"
            role="alert"
            class="mb-4 rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-center text-sm font-medium text-destructive"
        >
            {{ t('auth.verify_email.link_not_sent') }}
        </div>

        <form @submit.prevent="submit" class="space-y-6 text-center">
            <Button v-if="madeUpAddress" as-child variant="secondary">
                <Link :href="route('profile.edit')">{{ t('auth.verify_email.add_address') }}</Link>
            </Button>
            <template v-else>
                <Button :disabled="form.processing" variant="secondary">
                    <LoaderCircle v-if="form.processing" class="h-4 w-4 animate-spin" />
                    {{ t('auth.verify_email.resend') }}
                </Button>

                <TextLink :href="route('profile.edit')" class="mx-auto block text-sm">{{ t('auth.verify_email.change_address') }}</TextLink>
            </template>

            <TextLink :href="route('logout')" method="post" as="button" class="mx-auto block text-sm">{{ t('auth.verify_email.log_out') }}</TextLink>
        </form>
    </AuthLayout>
</template>
