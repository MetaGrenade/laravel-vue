import AppLogoIcon from '@/components/AppLogoIcon.vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

// The mark was one 192 px file shown 20 to 64 px wide on every page. It now comes from a srcset of copies near the sizes it is shown at
// (scripts/build-brand-assets.php makes them), and `sizes` says how wide this one is, so the browser fetches the smallest sharp copy.
describe('AppLogoIcon', () => {
    it('offers the sized copies of the mark and says it is 20 px wide by default', () => {
        const img = mount(AppLogoIcon).get('img');

        expect(img.attributes('src')).toBe('/brand/mark-64.png');
        expect(img.attributes('srcset')).toBe('/brand/mark-32.png 32w, /brand/mark-64.png 64w, /brand/mark-128.png 128w');
        expect(img.attributes('sizes')).toBe('20px');
        expect(img.attributes('srcset')).not.toContain('/brand/mark.png');
    });

    it('takes the width it is shown at from whoever places it', () => {
        const img = mount(AppLogoIcon, { props: { sizes: '(min-width: 640px) 64px, 56px', class: 'size-14 sm:size-16' } }).get('img');

        expect(img.attributes('sizes')).toBe('(min-width: 640px) 64px, 56px');
        expect(img.classes()).toContain('size-14');
    });
});
