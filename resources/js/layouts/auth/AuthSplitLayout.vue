<script setup lang="ts">
import ForgeHorizon from '@/components/ForgeHorizon.vue';
import { Link, usePage } from '@inertiajs/vue3';

const page = usePage();
const name = page.props.name;
const quote = page.props.quote;

defineProps<{
    title?: string;
    description?: string;
}>();
</script>

<template>
    <div class="relative grid h-dvh flex-col items-center justify-center bg-background px-8 sm:px-0 lg:max-w-none lg:grid-cols-2 lg:px-0">
        <div class="relative hidden h-full flex-col overflow-hidden bg-[#070b16] p-10 text-white lg:flex">
            <ForgeHorizon tone="dark" class="absolute inset-x-0 bottom-0 h-64" />
            <Link :href="route('home')" class="relative z-20 flex items-center text-lg font-medium">
                <img
                    src="/brand/logo-dark-200.png"
                    srcset="/brand/logo-dark-200.png 200w, /brand/logo-dark-400.png 400w, /brand/logo-dark-600.png 600w"
                    sizes="96px"
                    :alt="String(name ?? '')"
                    width="600"
                    height="200"
                    decoding="async"
                    class="h-8 w-auto"
                />
            </Link>
            <div v-if="quote" class="relative z-20 mt-auto">
                <blockquote class="space-y-2">
                    <p class="text-lg">&ldquo;{{ quote.message }}&rdquo;</p>
                    <footer class="text-sm text-neutral-300">{{ quote.author }}</footer>
                </blockquote>
            </div>
        </div>
        <div class="lg:p-8">
            <div class="mx-auto flex w-full flex-col justify-center space-y-6 sm:w-[350px]">
                <div class="flex flex-col space-y-2 text-center">
                    <h1 class="text-xl font-medium tracking-tight" v-if="title">{{ title }}</h1>
                    <p class="text-sm text-muted-foreground" v-if="description">{{ description }}</p>
                </div>
                <slot />
            </div>
        </div>
    </div>
</template>
