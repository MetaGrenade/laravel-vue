<script setup lang="ts">
import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { TriangleAlert } from '@lucide/vue';
import { computed } from 'vue';

/**
 * Across the admin area while a live site (APP_ENV=production) runs with APP_DEBUG=true. The server only sends the flag to staff, so a
 * visitor never learns the site is open. It cannot be closed: it goes away when the setting does (docs/security.md).
 */
const page = usePage<SharedData>();

const shown = computed(() => page.props.debugModeExposed === true);
</script>

<template>
    <div
        v-if="shown"
        role="alert"
        class="mb-6 flex gap-3 rounded-lg border border-destructive/50 bg-destructive/10 p-4 text-sm"
        data-test="debug-mode-banner"
    >
        <TriangleAlert class="mt-0.5 size-5 shrink-0 text-destructive" aria-hidden="true" />
        <div class="min-w-0 space-y-1">
            <p class="font-semibold text-destructive">Debug mode is on for this live site</p>
            <p>
                <code>APP_DEBUG=true</code> with <code>APP_ENV=production</code> shows anyone who makes a page fail the code, the stack trace and the
                site's settings, passwords and keys included. API errors carry the trace too.
            </p>
            <p>
                To turn it off, set <code>APP_DEBUG=false</code> in <code>.env</code>, then run <code>php artisan optimize</code> and
                <code>php artisan queue:restart</code>.
            </p>
        </div>
    </div>
</template>
