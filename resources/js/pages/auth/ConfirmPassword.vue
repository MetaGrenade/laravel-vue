<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useI18n } from '@/composables/useI18n';
import { useSignInProviders } from '@/composables/useSignInProviders';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { LoaderCircle } from '@lucide/vue';

// The hint for members who signed up with a provider names only the ones this site offers, and is not shown when it offers none.
const { names: signInProviders } = useSignInProviders();

defineProps<{
    /** 'code' for a member who has no password to give and has two-factor on. */
    confirmsWith: 'password' | 'code';
}>();

const { t } = useI18n();

const form = useForm({
    password: '',
    code: '',
});

const submit = () => {
    form.post(route('password.confirm'), {
        onFinish: () => {
            form.reset();
        },
    });
};
</script>

<template>
    <AuthLayout
        :title="confirmsWith === 'code' ? t('auth.confirm_password.code_title') : t('auth.confirm_password.title')"
        :description="confirmsWith === 'code' ? t('auth.confirm_password.code_description') : t('auth.confirm_password.description')"
    >
        <Head :title="t('auth.confirm_password.head')" />

        <form @submit.prevent="submit">
            <div class="space-y-6">
                <div v-if="confirmsWith === 'code'" class="grid gap-2">
                    <Label for="code">{{ t('auth.confirm_password.code_label') }}</Label>
                    <Input id="code" class="mt-1 block w-full" v-model="form.code" required autocomplete="one-time-code" autofocus />

                    <InputError :message="form.errors.code" />
                </div>

                <div v-else class="grid gap-2">
                    <Label for="password">{{ t('auth.common.password') }}</Label>
                    <Input
                        id="password"
                        type="password"
                        class="mt-1 block w-full"
                        v-model="form.password"
                        required
                        autocomplete="current-password"
                        autofocus
                    />

                    <InputError :message="form.errors.password" />
                </div>

                <div class="flex items-center">
                    <Button class="w-full" :disabled="form.processing">
                        <LoaderCircle v-if="form.processing" class="h-4 w-4 animate-spin" />
                        {{ confirmsWith === 'code' ? t('auth.confirm_password.code_submit') : t('auth.confirm_password.submit') }}
                    </Button>
                </div>

                <p v-if="confirmsWith === 'password' && signInProviders" class="text-center text-xs text-muted-foreground">
                    {{ t('auth.confirm_password.no_password', { providers: signInProviders }) }}
                </p>
            </div>
        </form>
    </AuthLayout>
</template>
