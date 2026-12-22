<script setup lang="ts">
import { router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

import InputError from '@/components/InputError.vue';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useInitials } from '@/composables/useInitials';
import { type SharedData } from '@/types';

// The member's picture (docs/members.md#pictures): an upload, drawn again on the server as a square WebP. It has a form of its own, apart
// from the profile's, because it is sent as a file and saved at once.
const props = defineProps<{
    maxKilobytes: number;
}>();

const page = usePage<SharedData>();
const { getInitials } = useInitials();

const current = computed(() => page.props.auth.user?.avatar_url ?? null);
const nickname = computed(() => page.props.auth.user?.nickname ?? '');
const maxMegabytes = computed(() => Math.round((props.maxKilobytes / 1024) * 10) / 10);

// Changing the key gives a new, empty file box after an upload.
const inputKey = ref(0);
const form = useForm<{ avatar: File | null }>({ avatar: null });
const removing = ref(false);

const choose = (event: Event) => {
    const file = (event.target as HTMLInputElement).files?.[0] ?? null;

    form.clearErrors();
    form.avatar = file;

    // Said before the file is sent; the server checks again whatever the browser says.
    if (file && file.size > props.maxKilobytes * 1024) {
        form.setError('avatar', `That file is larger than ${maxMegabytes.value} MB. Choose a smaller picture.`);
        form.avatar = null;
    }
};

const forgetFile = () => {
    form.avatar = null;
    inputKey.value += 1;
};

const upload = () => {
    if (!form.avatar) {
        form.setError('avatar', 'Choose a picture to upload.');

        return;
    }

    form.post(route('profile.avatar.update'), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: forgetFile,
    });
};

const remove = () => {
    router.delete(route('profile.avatar.destroy'), {
        preserveScroll: true,
        onStart: () => (removing.value = true),
        onFinish: () => (removing.value = false),
    });
};
</script>

<template>
    <section class="grid gap-3" aria-labelledby="profile-picture-heading">
        <h3 id="profile-picture-heading" class="text-sm font-medium">Picture</h3>

        <div class="flex flex-col gap-4 sm:flex-row sm:items-center">
            <Avatar class="size-20 shrink-0">
                <AvatarImage v-if="current" :src="current" alt="Your picture" />
                <AvatarFallback class="text-lg font-semibold uppercase">{{ getInitials(nickname) }}</AvatarFallback>
            </Avatar>

            <form class="grid flex-1 gap-2" @submit.prevent="upload">
                <Label for="avatar">Upload a picture</Label>
                <Input
                    id="avatar"
                    :key="inputKey"
                    type="file"
                    accept="image/jpeg,image/png,image/webp,image/gif"
                    aria-describedby="avatar-help"
                    @change="choose"
                />
                <p id="avatar-help" class="text-xs text-muted-foreground">
                    A JPEG, PNG, WebP or GIF of up to {{ maxMegabytes }} MB. It is cut square from the middle and kept on this site. Without one, your
                    initials are shown.
                </p>
                <InputError :message="form.errors.avatar" />

                <div class="flex flex-wrap gap-2">
                    <Button type="submit" size="sm" :disabled="form.processing || !form.avatar">
                        {{ form.processing ? 'Uploading…' : 'Upload' }}
                    </Button>
                    <Button v-if="current" type="button" size="sm" variant="outline" :disabled="removing" @click="remove">Remove picture</Button>
                </div>

                <p v-if="form.recentlySuccessful" class="text-sm text-muted-foreground" role="status">Your picture is saved.</p>
            </form>
        </div>
    </section>
</template>
