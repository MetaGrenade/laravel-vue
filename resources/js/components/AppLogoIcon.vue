<script setup lang="ts">
import { cn } from '@/lib/utils';
import type { HTMLAttributes } from 'vue';

const props = withDefaults(
    defineProps<{
        class?: HTMLAttributes['class'];
        /** How wide the mark is shown, for the browser to pick a copy: match it to the size class (size-5 = 20px). */
        sizes?: string;
    }>(),
    { sizes: '20px' },
);

// Copies of the mark near the sizes it is shown at (scripts/build-brand-assets.php makes them). The 192 px mark.png is for the manifest.
const srcset = [32, 64, 128].map((size) => `/brand/mark-${size}.png ${size}w`).join(', ');
</script>

<template>
    <img
        src="/brand/mark-64.png"
        :srcset="srcset"
        :sizes="props.sizes"
        alt=""
        width="32"
        height="32"
        decoding="async"
        :class="cn('size-5 object-contain', props.class)"
        aria-hidden="true"
    />
</template>
