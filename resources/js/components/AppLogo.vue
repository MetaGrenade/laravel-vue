<script setup lang="ts">
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import { cn } from '@/lib/utils';
import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = withDefaults(
    defineProps<{
        /** Hide the wordmark and show only the brand mark. */
        iconOnly?: boolean;
        /** Wordmark height. */
        size?: 'sm' | 'md' | 'lg' | 'xl';
    }>(),
    { iconOnly: false, size: 'sm' },
);

const page = usePage<SharedData>();

const wordmarkClass = computed(() =>
    cn(
        'w-auto',
        props.size === 'xl' && 'h-14 sm:h-16',
        props.size === 'lg' && 'h-12 sm:h-14',
        props.size === 'md' && 'h-10',
        props.size === 'sm' && 'h-8',
    ),
);

/**
 * The wordmark is about three times as wide as it is tall, so its height class above decides its width (h-8 = 96 px wide, sm:h-16 =
 * 192 px). The browser picks the smallest copy that is sharp at that width (scripts/build-brand-assets.php makes them).
 */
const wordmarkSizes = computed(
    () =>
        ({
            xl: '(min-width: 640px) 192px, 168px',
            lg: '(min-width: 640px) 168px, 144px',
            md: '120px',
            sm: '96px',
        })[props.size],
);

const srcset = (scheme: 'light' | 'dark') => [200, 400, 600].map((width) => `/brand/logo-${scheme}-${width}.png ${width}w`).join(', ');

/** The mark is as wide as its size class says (size-8 = 32 px). */
const markSizes = computed(
    () =>
        ({
            xl: '(min-width: 640px) 64px, 56px',
            lg: '(min-width: 640px) 56px, 48px',
            md: '40px',
            sm: '32px',
        })[props.size],
);

const markClass = computed(() =>
    cn(
        props.size === 'xl' && 'size-14 sm:size-16',
        props.size === 'lg' && 'size-12 sm:size-14',
        props.size === 'md' && 'size-10',
        props.size === 'sm' && 'size-8',
    ),
);
</script>

<template>
    <span class="flex items-center">
        <template v-if="iconOnly">
            <AppLogoIcon :class="markClass" :sizes="markSizes" />
            <span class="sr-only">{{ page.props.name }}</span>
        </template>
        <template v-else>
            <img
                src="/brand/logo-light-400.png"
                :srcset="srcset('light')"
                :sizes="wordmarkSizes"
                :alt="page.props.name"
                width="600"
                height="200"
                decoding="async"
                :class="cn(wordmarkClass, 'dark:hidden')"
            />
            <img
                src="/brand/logo-dark-400.png"
                :srcset="srcset('dark')"
                :sizes="wordmarkSizes"
                :alt="page.props.name"
                width="600"
                height="200"
                decoding="async"
                :class="cn(wordmarkClass, 'hidden dark:block')"
            />
        </template>
    </span>
</template>
