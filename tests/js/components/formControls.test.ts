import ProductPrice from '@/components/commerce/ProductPrice.vue';
import StarRatingInput from '@/components/commerce/StarRatingInput.vue';
import { Switch } from '@/components/ui/switch';
import { formatMoney } from '@/lib/money';
import type { StorefrontPrice } from '@/types/commerce';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { defineComponent, nextTick, ref } from 'vue';

// A Switch binds with v-model (Reka UI's modelValue), not with `checked`, which Reka does not have: the Discord pages bound `checked`
// and their switches showed off and changed nothing (docs/upgrading.md; ESLint now refuses it).
describe('Switch', () => {
    const form = (initial: boolean) =>
        mount(
            defineComponent({
                components: { UiSwitch: Switch },
                setup: () => ({ on: ref(initial) }),
                template: '<UiSwitch v-model="on" />',
            }),
        );

    it('shows the value the form holds', () => {
        expect(form(true).get('[data-slot="switch"]').attributes('data-state')).toBe('checked');
        expect(form(false).get('[data-slot="switch"]').attributes('data-state')).toBe('unchecked');
    });

    it('changes the form when it is flipped', async () => {
        const wrapper = form(false);

        await wrapper.get('[data-slot="switch"]').trigger('click');
        expect((wrapper.vm as unknown as { on: boolean }).on).toBe(true);
        expect(wrapper.get('[data-slot="switch"]').attributes('aria-checked')).toBe('true');

        await wrapper.get('[data-slot="switch"]').trigger('click');
        expect((wrapper.vm as unknown as { on: boolean }).on).toBe(false);
    });

    it('follows the form when the form changes it', async () => {
        const wrapper = form(false);

        (wrapper.vm as unknown as { on: boolean }).on = true;
        await nextTick();

        expect(wrapper.get('[data-slot="switch"]').attributes('data-state')).toBe('checked');
    });

    it('emits update:modelValue with :model-value, the other way to bind it', async () => {
        const wrapper = mount(Switch, { props: { modelValue: false } });

        await wrapper.get('[data-slot="switch"]').trigger('click');

        expect(wrapper.emitted('update:modelValue')).toEqual([[true]]);
    });
});

describe('StarRatingInput', () => {
    it('sets the rating of the star that was picked', async () => {
        const wrapper = mount(StarRatingInput, { props: { modelValue: 0 } });

        await wrapper.findAll('input[type="radio"]')[3].setValue();

        expect(wrapper.emitted('update:modelValue')).toEqual([[4]]);
    });

    it('names the rating it holds, and the one the pointer is over', async () => {
        const wrapper = mount(StarRatingInput, { props: { modelValue: 2 } });

        expect(wrapper.text()).toContain('Poor');
        expect((wrapper.findAll('input')[1].element as HTMLInputElement).checked).toBe(true);

        await wrapper.findAll('label')[4].trigger('mouseenter');
        expect(wrapper.get('[aria-hidden="true"].ml-2').text()).toBe('Excellent');
    });

    it('gives its radios one group of their own', () => {
        // Two on one page (a review form beside another): each must be a group of five, or picking in one clears the other.
        const page = mount(defineComponent({ components: { StarRatingInput }, template: '<StarRatingInput /><StarRatingInput />' }));
        const names = page.findAll('fieldset').map((fieldset) => new Set(fieldset.findAll('input').map((input) => input.attributes('name'))));

        expect(names.map((set) => set.size)).toEqual([1, 1]);
        expect([...names[0]][0]).not.toBe([...names[1]][0]);
    });
});

describe('ProductPrice', () => {
    const price = (amount: string, compare: string | null = null): StorefrontPrice => ({
        id: 1,
        currency: 'usd',
        amount,
        compare_at_amount: compare,
    });

    it('shows how much is saved against the old price, to the whole percent', () => {
        const wrapper = mount(ProductPrice, { props: { price: price('19.99', '29.99') } });

        expect(wrapper.text()).toContain(formatMoney('19.99', 'USD'));
        expect(wrapper.text()).toContain(formatMoney('29.99', 'USD'));
        expect(wrapper.text()).toContain('Save 33%');
    });

    it('claims no saving when the old price is not higher', () => {
        expect(mount(ProductPrice, { props: { price: price('20.00', '20.00') } }).text()).not.toContain('Save');
        expect(mount(ProductPrice, { props: { price: price('25.00', '20.00') } }).text()).not.toContain('Save');
    });

    it('calls a price of nothing free, and says when there is no price', () => {
        expect(mount(ProductPrice, { props: { price: price('0.00') } }).text()).toBe('Free');
        expect(mount(ProductPrice, { props: { price: null } }).text()).toBe('Currently unavailable');
    });

    it('says "From" for a product whose price depends on what is chosen', () => {
        expect(mount(ProductPrice, { props: { price: price('5.00'), from: true } }).text()).toMatch(/^From/);
    });
});
