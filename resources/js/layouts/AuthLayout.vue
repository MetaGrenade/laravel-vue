<script setup lang="ts">
import ImpersonationBanner from '@/components/ImpersonationBanner.vue';
import { Toaster } from '@/components/ui/sonner';
import { useAppearance } from '@/composables/useAppearance';
import AuthLayout from '@/layouts/auth/AuthSimpleLayout.vue';

defineProps<{
    title?: string;
    description?: string;
}>();

const { resolvedAppearance } = useAppearance();
</script>

<template>
    <!-- The one page of a read-only view that uses this layout is the "verify your email" notice a customer who has not verified is sent to. -->
    <ImpersonationBanner />
    <AuthLayout :title="title" :description="description">
        <slot />
    </AuthLayout>
    <!-- Without this, a refused press here (too many tries, a page left open too long) says nothing at all (lib/flashToast.ts). -->
    <Toaster :theme="resolvedAppearance" rich-colors close-button />
</template>
