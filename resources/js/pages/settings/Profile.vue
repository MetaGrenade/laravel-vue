<script setup lang="ts">
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from '@/composables/useI18n';
import { useSignInProviders } from '@/composables/useSignInProviders';

import DeleteUser from '@/components/DeleteUser.vue';
import HeadingSmall from '@/components/HeadingSmall.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/settings/SettingsLayout.vue';
import { type BreadcrumbItem, type SharedData, type User } from '@/types';

interface PreferenceOption {
    value: string;
    label: string;
}

interface Props {
    mustVerifyEmail: boolean;
    emailChangeAsksForPassword: boolean;
    deletionConfirmedWith: 'password' | 'code' | 'word';
    status?: string;
    timezoneOptions: PreferenceOption[];
    localeOptions: PreferenceOption[];
}

const props = defineProps<Props>();

// The hint for members who signed up with a provider names only the ones this site offers, and is not shown when it offers none.
const { names: signInProviders } = useSignInProviders();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Profile settings',
        href: '/settings/profile',
    },
];

const page = usePage<SharedData>();
const user = page.props.auth.user as User;
const { t } = useI18n();

const fallbackTimezone = props.timezoneOptions[0]?.value ?? 'UTC';
const fallbackLocale = props.localeOptions[0]?.value ?? 'en';

const form = useForm({
    nickname: user.nickname,
    email: user.email,
    current_password: '',
    avatar_url: user.avatar_url ?? '',
    profile_bio: user.profile_bio ?? '',
    social_links: user.social_links ? user.social_links.map((link) => ({ ...link })) : [],
    forum_signature: user.forum_signature ?? '',
    timezone: user.timezone ?? fallbackTimezone,
    locale: user.locale ?? fallbackLocale,
});

// Errors for nested fields (e.g. `social_links.0.url`) are keyed by dot notation.
// Kept in script: vue-tsc mis-parses '//' inside v-for templates.
const socialLinkUrlPlaceholder = 'https://example.social/@username';

const fieldError = (key: string): string | undefined => (form.errors as Record<string, string | undefined>)[key];

// The address the account has now (it changes when a new one is saved), and whether the one typed is another: then the form asks for the
// current password, as the server does. Spaces and case do not make it another address.
const savedEmail = computed(() => page.props.auth.user?.email ?? '');
const emailIsChanging = computed(() => form.email.trim().toLowerCase() !== savedEmail.value.trim().toLowerCase());
const asksForPassword = computed(() => props.emailChangeAsksForPassword && emailIsChanging.value);

// Whatever came of a save, the password does not stay in the form. Inertia makes what was just submitted the new defaults after an accepted
// save, so reset() would put the accepted password back: the box and its default are both emptied.
const forgetPassword = () => {
    form.defaults('current_password', '');
    form.current_password = '';
};

const submit = () => {
    form
        // The password is sent only with a new address: a save that leaves it alone carries none.
        .transform((data) => {
            const { current_password, ...rest } = data;

            return asksForPassword.value ? { ...rest, current_password } : rest;
        })
        .patch(route('profile.update'), {
            preserveScroll: true,
            onFinish: forgetPassword,
        });
};

const addSocialLink = () => {
    form.social_links.push({ label: '', url: '' });
};

const removeSocialLink = (index: number) => {
    form.social_links.splice(index, 1);
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Profile settings" />

        <SettingsLayout>
            <div class="flex flex-col space-y-6">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <HeadingSmall title="Profile information" description="Update how you appear across the community." />
                    <Link :href="route('members.show', user.id)" class="text-sm font-medium text-primary hover:underline">
                        {{ t('members.profile.view_public') }}
                    </Link>
                </div>

                <form @submit.prevent="submit" class="space-y-6">
                    <div class="grid gap-2">
                        <Label for="nickname">Nickname</Label>
                        <Input
                            id="nickname"
                            class="mt-1 block w-full"
                            v-model="form.nickname"
                            required
                            autocomplete="nickname"
                            placeholder="Nickname / Display Name"
                        />
                        <InputError class="mt-2" :message="form.errors.nickname" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="email">Email address</Label>
                        <Input
                            id="email"
                            type="email"
                            class="mt-1 block w-full"
                            v-model="form.email"
                            required
                            autocomplete="username"
                            placeholder="Email address"
                        />
                        <InputError class="mt-2" :message="form.errors.email" />
                    </div>

                    <div v-if="asksForPassword" class="grid gap-2">
                        <Label for="email-current-password">Your password</Label>
                        <Input
                            id="email-current-password"
                            type="password"
                            class="mt-1 block w-full"
                            v-model="form.current_password"
                            autocomplete="current-password"
                            placeholder="Your current password"
                        />
                        <p class="text-xs text-muted-foreground">
                            A new address is where password reset links are sent, so changing it asks for your password.
                            <template v-if="signInProviders">
                                Signed up with {{ signInProviders }} and never chose one? Sign out, use "Forgot your password?" on the sign-in page to
                                set one, then come back.
                            </template>
                        </p>
                        <InputError class="mt-2" :message="form.errors.current_password" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="timezone">Timezone</Label>
                        <select
                            id="timezone"
                            v-model="form.timezone"
                            class="mt-1 block w-full rounded-md border border-input bg-background px-3 py-2 text-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background focus-visible:outline-hidden"
                            autocomplete="off"
                        >
                            <option v-for="option in props.timezoneOptions" :key="`timezone-${option.value}`" :value="option.value">
                                {{ option.label }}
                            </option>
                        </select>
                        <p class="text-xs text-muted-foreground">
                            Every date and time on the site and in your emails is shown in this zone. Until you pick one, it is the zone your browser
                            was in when you first signed in.
                        </p>
                        <InputError class="mt-2" :message="form.errors.timezone" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="locale">Locale</Label>
                        <select
                            id="locale"
                            v-model="form.locale"
                            class="mt-1 block w-full rounded-md border border-input bg-background px-3 py-2 text-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background focus-visible:outline-hidden"
                            autocomplete="off"
                        >
                            <option v-for="option in props.localeOptions" :key="`locale-${option.value}`" :value="option.value">
                                {{ option.label }}
                            </option>
                        </select>
                        <InputError class="mt-2" :message="form.errors.locale" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="avatar_url">Avatar URL</Label>
                        <Input
                            id="avatar_url"
                            v-model="form.avatar_url"
                            type="url"
                            class="mt-1 block w-full"
                            autocomplete="off"
                            placeholder="https://example.com/avatar.png"
                        />
                        <p class="text-xs text-muted-foreground">Provide a direct link to an image (PNG, JPG, or GIF) to use as your avatar.</p>
                        <InputError class="mt-2" :message="form.errors.avatar_url" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="profile_bio">Author bio</Label>
                        <Textarea
                            id="profile_bio"
                            v-model="form.profile_bio"
                            class="mt-1 block w-full"
                            rows="4"
                            placeholder="Share a few sentences about yourself for readers."
                        />
                        <p class="text-xs text-muted-foreground">This bio may appear alongside your blog posts to introduce you to readers.</p>
                        <InputError class="mt-2" :message="form.errors.profile_bio" />
                    </div>

                    <div class="space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <Label class="text-sm font-medium">Social links</Label>
                            <Button type="button" variant="outline" size="sm" @click="addSocialLink"> Add social link </Button>
                        </div>
                        <p class="text-xs text-muted-foreground">
                            Highlight where readers can continue following your work (e.g., Mastodon, personal site).
                        </p>

                        <div v-if="form.social_links.length" class="space-y-3">
                            <div
                                v-for="(link, index) in form.social_links"
                                :key="`social-link-${index}`"
                                class="space-y-3 rounded-md border border-dashed p-3"
                            >
                                <div class="grid gap-3 sm:grid-cols-2 sm:gap-4">
                                    <div class="grid gap-2">
                                        <Label :for="`social-link-label-${index}`">Label</Label>
                                        <Input
                                            :id="`social-link-label-${index}`"
                                            v-model="form.social_links[index].label"
                                            type="text"
                                            placeholder="Mastodon"
                                        />
                                        <InputError :message="fieldError('social_links.' + index + '.label')" />
                                    </div>
                                    <div class="grid gap-2">
                                        <Label :for="`social-link-url-${index}`">URL</Label>
                                        <Input
                                            :id="`social-link-url-${index}`"
                                            v-model="form.social_links[index].url"
                                            type="url"
                                            :placeholder="socialLinkUrlPlaceholder"
                                        />
                                        <InputError :message="fieldError('social_links.' + index + '.url')" />
                                    </div>
                                </div>
                                <div class="flex justify-end">
                                    <Button type="button" variant="ghost" size="sm" @click="removeSocialLink(index)"> Remove </Button>
                                </div>
                            </div>
                        </div>

                        <div v-else class="rounded-md border border-dashed p-4 text-sm text-muted-foreground">No social links added yet.</div>
                        <InputError :message="form.errors.social_links" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="forum_signature">Forum signature</Label>
                        <Textarea
                            id="forum_signature"
                            v-model="form.forum_signature"
                            class="mt-1 block w-full"
                            rows="4"
                            placeholder="Share a short sign-off, links, or pronouns."
                            maxlength="500"
                        />
                        <p class="text-xs text-muted-foreground">This message appears beneath your forum posts. Markdown is not supported.</p>
                        <InputError class="mt-2" :message="form.errors.forum_signature" />
                    </div>

                    <div v-if="mustVerifyEmail && !user.email_verified_at">
                        <p class="-mt-4 text-sm text-muted-foreground">
                            Your email address is unverified.
                            <Link
                                :href="route('verification.send')"
                                method="post"
                                as="button"
                                class="text-foreground underline decoration-neutral-300 underline-offset-4 transition-colors duration-300 ease-out hover:decoration-current! dark:decoration-neutral-500"
                            >
                                Click here to resend the verification email.
                            </Link>
                        </p>

                        <div v-if="status === 'verification-link-sent'" class="mt-2 text-sm font-medium text-success">
                            We've sent a verification email to your new address. Please check your inbox.
                        </div>
                        <div v-else-if="status === 'verification-link-not-sent'" role="alert" class="mt-2 text-sm font-medium text-destructive">
                            The verification email could not be sent. Please try again later.
                        </div>
                    </div>

                    <div class="flex items-center gap-4">
                        <Button :disabled="form.processing">Save</Button>

                        <Transition
                            enter-active-class="transition ease-in-out"
                            enter-from-class="opacity-0"
                            leave-active-class="transition ease-in-out"
                            leave-to-class="opacity-0"
                        >
                            <p v-show="form.recentlySuccessful" class="text-sm text-muted-foreground">Saved.</p>
                        </Transition>
                    </div>
                </form>
            </div>

            <DeleteUser :confirmed-with="deletionConfirmedWith" />
        </SettingsLayout>
    </AppLayout>
</template>
