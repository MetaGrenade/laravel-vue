<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

// Components
import HeadingSmall from '@/components/HeadingSmall.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useSignInProviders } from '@/composables/useSignInProviders';

// The hint for members who signed up with a provider names only the ones this site offers, and is not shown when it offers none.
const { names: signInProviders } = useSignInProviders();

defineProps<{
    /** A member whose address the site made up has no password to give (docs/account-deletion.md). */
    confirmedWith: 'password' | 'code' | 'word';
}>();

const instructions = {
    password: 'Please enter your password to confirm you would like to permanently delete your account.',
    code: 'Your account has no password, so enter a code from your authenticator app, or a recovery code, to confirm you would like to permanently delete it.',
    word: 'Your account has no password, so type DELETE to confirm you would like to permanently delete it.',
};

const passwordInput = ref<HTMLInputElement | null>(null);

const form = useForm({
    password: '',
    code: '',
    confirmation: '',
});

const deleteUser = (e: Event) => {
    e.preventDefault();

    form.delete(route('profile.destroy'), {
        preserveScroll: true,
        onSuccess: () => closeModal(),
        onError: () => passwordInput.value?.focus(),
        onFinish: () => form.reset(),
    });
};

const closeModal = () => {
    form.clearErrors();
    form.reset();
};
</script>

<template>
    <div class="space-y-6">
        <HeadingSmall title="Delete account" description="Delete your account and all of its resources" />
        <div class="space-y-4 rounded-lg border border-destructive/20 bg-destructive/10 p-4">
            <div class="relative space-y-0.5 text-destructive">
                <p class="font-medium">Warning</p>
                <p class="text-sm">Please proceed with caution, this cannot be undone.</p>
            </div>
            <Dialog>
                <DialogTrigger as-child>
                    <Button variant="destructive">Delete account</Button>
                </DialogTrigger>
                <DialogContent>
                    <form class="space-y-6" @submit="deleteUser">
                        <DialogHeader class="space-y-3">
                            <DialogTitle>Are you sure you want to delete your account?</DialogTitle>
                            <DialogDescription>
                                Once your account is deleted, all of its resources and data will also be permanently deleted.
                                {{ instructions[confirmedWith] }}
                            </DialogDescription>
                        </DialogHeader>

                        <div v-if="confirmedWith === 'password'" class="grid gap-2">
                            <Label for="password" class="sr-only">Password</Label>
                            <Input id="password" type="password" name="password" ref="passwordInput" v-model="form.password" placeholder="Password" />
                            <InputError :message="form.errors.password" />
                            <p v-if="signInProviders" class="text-xs text-muted-foreground">
                                Signed up with {{ signInProviders }} and never chose one? Sign out, use "Forgot your password?" on the sign-in page to
                                set one, then come back.
                            </p>
                        </div>

                        <div v-else-if="confirmedWith === 'code'" class="grid gap-2">
                            <Label for="delete-code">Authentication or recovery code</Label>
                            <Input id="delete-code" name="code" v-model="form.code" autocomplete="one-time-code" />
                            <InputError :message="form.errors.code" />
                        </div>

                        <div v-else class="grid gap-2">
                            <Label for="delete-confirmation">Type DELETE to confirm</Label>
                            <Input id="delete-confirmation" name="confirmation" v-model="form.confirmation" autocomplete="off" />
                            <InputError :message="form.errors.confirmation" />
                        </div>

                        <DialogFooter class="gap-2">
                            <DialogClose as-child>
                                <Button variant="secondary" @click="closeModal"> Cancel </Button>
                            </DialogClose>

                            <Button type="submit" variant="destructive" :disabled="form.processing">Delete account</Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </div>
    </div>
</template>
