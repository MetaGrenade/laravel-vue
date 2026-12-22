import prettier from 'eslint-config-prettier';
import vue from 'eslint-plugin-vue';

import { defineConfigWithVueTs, vueTsConfigs } from '@vue/eslint-config-typescript';

// A list is checked item by item, and an error comes back under the key of the item that failed (`options.1.label`, `features.7`). A key
// written out with a number in it, read from a form's errors, reads that one item and never the others, so a refused form seems to do
// nothing. `firstErrorUnder` (resources/js/lib/formErrors.ts) reads the list and every item in it, and a key built with the item's
// index (`options.${index}.label`) is not reported.
const LIST_POSITION_IN_A_KEY = {
    selector: String.raw`MemberExpression[computed=true][property.type='Literal'][property.value=/\.[0-9]+(\.|$)/]`,
    message:
        'A key with a list position written into it (errors["features.0"]) reads that one item and never the rest. Use firstErrorUnder(errors, "features") from @/lib/formErrors, or build the key with the index (docs/development.md, "Errors under a list").',
};

// A date or a time written with the browser's clock. A signed-in member's times are written in their saved zone, on every page and in
// every email (docs/i18n.md, "Time zones"), and these use whatever zone the computer is on: the same member saw 12:06 PM on a ticket and
// 7:05 PM on a forum post. Write times with formatMoment / formatDay (resources/js/lib/dateTime.ts), and fill or read a datetime-local box
// with inputFromInstant / instantFromInput (resources/js/lib/localTime.ts). A number's toLocaleString() is not reported.
const DATES_IN_THE_BROWSER_ZONE_MESSAGE =
    'This writes the time on the browser\'s clock, not the member\'s saved zone. Use formatMoment / formatDay from @/lib/dateTime (docs/i18n.md, "Time zones").';
const DATES_IN_THE_BROWSER_ZONE = [
    String.raw`CallExpression[callee.property.name=/^toLocale(Date|Time)String$/]`,
    "CallExpression[callee.property.name='toLocaleString'][callee.object.type='NewExpression'][callee.object.callee.name='Date']",
    String.raw`CallExpression[callee.property.name='toLocaleString'][callee.object.name=/^(date|time|when|moment|day|at)$/i]`,
    "NewExpression[callee.object.name='Intl'][callee.property.name='DateTimeFormat']",
    "CallExpression[callee.object.name='Intl'][callee.property.name='DateTimeFormat']",
    String.raw`CallExpression[callee.property.name=/^(format|local)$/][callee.object.type='CallExpression'][callee.object.callee.name='dayjs']`,
].map((selector) => ({ selector, message: DATES_IN_THE_BROWSER_ZONE_MESSAGE }));

export default defineConfigWithVueTs(
    vue.configs['flat/essential'],
    vueTsConfigs.recommended,
    {
        ignores: ['vendor', 'node_modules', 'public', 'bootstrap/ssr', 'coverage', 'tailwind.config.js', 'resources/js/components/ui/*'],
    },
    {
        rules: {
            'vue/multi-word-component-names': 'off',
            '@typescript-eslint/no-explicit-any': 'off',
        },
    },
    {
        // A Checkbox or a Switch (Reka UI, wrapped in resources/js/components/ui) binds with `v-model`, or with `:model-value` and
        // `@update:model-value`. `checked` and `update:checked` are Radix Vue's, from before the move to Reka UI: Reka has neither, so
        // `v-model:checked` leaves the form field as it was, and `:checked` / `@update:checked` fall through to the page as a plain
        // attribute and a listener that never fires. Vue and the type checker accept all of them, which is how the Discord pages kept
        // them. A native `<input :checked>` is fine and is not reported.
        files: ['resources/js/**/*.vue'],
        rules: {
            'vue/no-restricted-syntax': [
                'error',
                {
                    selector: "VAttribute[directive=true][key.name.name='model'][key.argument.name='checked']",
                    message: 'Bind a Checkbox or a Switch with v-model, not v-model:checked: Reka UI has no `checked` prop (docs/upgrading.md).',
                },
                {
                    selector: "VAttribute[directive=true][key.name.name='on'][key.argument.name='update:checked']",
                    message:
                        'A Checkbox or a Switch emits update:model-value, not update:checked: Reka UI never emits the latter (docs/upgrading.md).',
                },
                {
                    selector:
                        "VElement[name=/^(switch|checkbox)$/] > VStartTag > VAttribute[directive=true][key.name.name='bind'][key.argument.name='checked']",
                    message: 'A Checkbox or a Switch takes :model-value, not :checked: Reka UI has no `checked` prop (docs/upgrading.md).',
                },
                // A link around a button is a button inside a link: two stops for the keyboard and a nesting HTML does not allow, which a
                // screen reader reads as a link that contains a button. axe does not report it. The button is the link: <Button as-child>.
                {
                    selector: 'VElement[name=/^(link|a)$/] > VElement[name=/^button$/]',
                    message:
                        'A button inside a link is interactive content inside interactive content. Make the button the link: <Button as-child><Link :href="...">Text</Link></Button> (docs/accessibility.md).',
                },
                // <Button> renders a <button>, so a button inside it is a button inside a button (axe: nested-interactive). The Button is the
                // button: <Button type="submit">Text</Button>.
                {
                    selector: 'VElement[name=/^button$/] > VElement[name=/^button$/]',
                    message:
                        'A button inside a button is interactive content inside interactive content. <Button> already renders a <button>: give it the type and the text (docs/accessibility.md).',
                },
                {
                    selector: LIST_POSITION_IN_A_KEY.selector,
                    message: LIST_POSITION_IN_A_KEY.message,
                },
                ...DATES_IN_THE_BROWSER_ZONE,
            ],
        },
    },
    {
        // The same, in a script: `errors['features.0']` is the first item and no other (docs/development.md, "Errors under a list").
        files: ['resources/js/**/*.{ts,vue}'],
        rules: {
            'no-restricted-syntax': [
                'error',
                { selector: LIST_POSITION_IN_A_KEY.selector, message: LIST_POSITION_IN_A_KEY.message },
                ...DATES_IN_THE_BROWSER_ZONE,
            ],
        },
    },
    {
        // The two places that read a clock: they give Intl.DateTimeFormat the zone (localTime.ts imports nothing, for scripts/local-time.test.mjs).
        files: ['resources/js/lib/dateTime.ts', 'resources/js/lib/localTime.ts'],
        rules: {
            'no-restricted-syntax': ['error', { selector: LIST_POSITION_IN_A_KEY.selector, message: LIST_POSITION_IN_A_KEY.message }],
        },
    },
    {
        // Text that a language file should hold. A warning, not an error, and only for what has been converted to keys so far
        // (docs/i18n.md): a file that is still in literal English is not reported until it is added here. Add a file when it is
        // converted.
        files: [
            'resources/js/pages/auth/**/*.vue',
            'resources/js/layouts/auth/AuthSimpleLayout.vue',
            'resources/js/layouts/AuthLayout.vue',
            'resources/js/layouts/app/AppHeaderLayout.vue',
            'resources/js/components/AppHeader.vue',
            'resources/js/components/UserMenuContent.vue',
            'resources/js/layouts/settings/SettingsLayout.vue',
            'resources/js/components/AppFooter.vue',
            'resources/js/components/ThemeToggle.vue',
            'resources/js/components/CookieConsentBanner.vue',
            'resources/js/components/ImpersonationBanner.vue',
            'resources/js/components/RecoveryCodesPrompt.vue',
            'resources/js/components/dashboard/OnboardingCard.vue',
        ],
        rules: {
            'vue/no-bare-strings-in-template': 'warn',
        },
    },
    prettier,
);
