<script setup lang="ts">
import { Breadcrumb, BreadcrumbItem, BreadcrumbLink, BreadcrumbList, BreadcrumbPage, BreadcrumbSeparator } from '@/components/ui/breadcrumb';
import { Link } from '@inertiajs/vue3';

interface BreadcrumbItem {
    title: string;
    href?: string;
}

defineProps<{
    breadcrumbs: BreadcrumbItem[];
}>();
</script>

<template>
    <!--
        The current page (a thread or a post, whose title a member wrote and can be very long) is cut short with an ellipsis on the
        line it wraps to, rather than running out of the bar under the header or pushing the page wider than a phone.
    -->
    <Breadcrumb class="min-w-0">
        <BreadcrumbList>
            <template v-for="(item, index) in breadcrumbs" :key="index">
                <BreadcrumbItem :class="{ 'max-w-full min-w-0': index === breadcrumbs.length - 1 }">
                    <template v-if="index === breadcrumbs.length - 1">
                        <BreadcrumbPage class="truncate" :title="item.title">{{ item.title }}</BreadcrumbPage>
                    </template>
                    <template v-else>
                        <BreadcrumbLink as-child>
                            <Link :href="item.href ?? '#'">{{ item.title }}</Link>
                        </BreadcrumbLink>
                    </template>
                </BreadcrumbItem>
                <BreadcrumbSeparator v-if="index !== breadcrumbs.length - 1" />
            </template>
        </BreadcrumbList>
    </Breadcrumb>
</template>
