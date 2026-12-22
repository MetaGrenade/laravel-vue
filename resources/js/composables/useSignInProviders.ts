import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * Names joined the way a sentence lists alternatives: "Google", "Google or Steam", "Google, Discord or Steam".
 */
export function listWithOr(names: string[]): string {
    if (names.length <= 1) {
        return names[0] ?? '';
    }

    return `${names.slice(0, -1).join(', ')} or ${names[names.length - 1]}`;
}

/**
 * The sign-in providers a member can use on this site now (switched on and set up), for the "Signed up with … and never chose a
 * password?" hints. `names` is null when the site offers none: the hint is not shown then, since nobody can have signed up that way.
 */
export function useSignInProviders() {
    const page = usePage<SharedData>();

    const providers = computed<string[]>(() => page.props.settings?.sign_in_providers ?? []);
    const names = computed<string | null>(() => (providers.value.length > 0 ? listWithOr(providers.value) : null));

    return { providers, names };
}
