/**
 * The first message among a visit's errors, whatever key it is under: what a button, which has no field to show an error under, says when
 * the server refuses it (`user`, `post_id`). Nothing when there is none.
 */
export function firstMessage(errors: object): string | undefined {
    for (const held of Object.values(errors as Record<string, unknown>)) {
        const message = Array.isArray(held) ? held[0] : held;

        if (typeof message === 'string' && message !== '') {
            return message;
        }
    }

    return undefined;
}

/**
 * The error a form holds for a list, or for one item in it.
 *
 * A form that is a list (the options of a poll, the features of a plan) is checked item by item, and an error comes back under the key of
 * the item that failed: `options.1.label`, `features.7`. The key of the list itself (`options`, `features`) holds only what is wrong with
 * the list as a whole, such as too few items. A page that reads `errors.features` alone, or `errors['features.0']` for the first item, never
 * shows the error of any other item, and the form seems to do nothing when it is saved (docs/development.md, "Errors under a list").
 *
 * `prefix` is the key of the list (`features`) or of one item (`options.1`). The error of the list comes first, then the first item to
 * have one, in the order the server gave them. `options.1` does not match `options.10`.
 */
export function firstErrorUnder(errors: object, prefix: string): string | undefined {
    const held = errors as Record<string, string | undefined>;

    if (held[prefix]) {
        return held[prefix];
    }

    for (const [key, message] of Object.entries(held)) {
        if (message && key.startsWith(`${prefix}.`)) {
            return message;
        }
    }

    return undefined;
}
