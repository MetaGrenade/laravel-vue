import { useConfirmDialog } from '@/composables/useConfirmDialog';
import { getInitials } from '@/composables/useInitials';
import { describe, expect, it, vi } from 'vitest';

describe('useConfirmDialog', () => {
    it('opens with what it was given and the defaults for the rest', () => {
        const { confirmDialogState: state, confirmDialogDescription, openConfirmDialog } = useConfirmDialog();

        openConfirmDialog({ title: 'Delete the post?', onConfirm: () => {} });

        expect(state).toMatchObject({ open: true, title: 'Delete the post?', confirmLabel: 'Confirm', cancelLabel: 'Cancel' });
        expect(state.confirmVariant).toBe('destructive');
        expect(confirmDialogDescription.value).toBeUndefined();
    });

    it('runs the action once on confirm and closes', () => {
        const onConfirm = vi.fn();
        const onCancel = vi.fn();
        const dialog = useConfirmDialog();

        dialog.openConfirmDialog({ title: 'Ban?', description: 'They are told why.', onConfirm, onCancel });
        expect(dialog.confirmDialogDescription.value).toBe('They are told why.');

        dialog.handleConfirmDialogConfirm();
        dialog.handleConfirmDialogConfirm();

        expect(onConfirm).toHaveBeenCalledOnce();
        expect(onCancel).not.toHaveBeenCalled();
        expect(dialog.confirmDialogState.open).toBe(false);
    });

    it('runs the cancel action on cancel, not the confirm one', () => {
        const onConfirm = vi.fn();
        const onCancel = vi.fn();
        const dialog = useConfirmDialog();

        dialog.openConfirmDialog({ title: 'Ban?', onConfirm, onCancel });
        dialog.handleConfirmDialogCancel();

        expect(onCancel).toHaveBeenCalledOnce();
        expect(onConfirm).not.toHaveBeenCalled();
    });

    it('does not carry what one use set into the next', () => {
        const dialog = useConfirmDialog();

        dialog.openConfirmDialog({ title: 'First', confirmLabel: 'Yes', confirmVariant: 'default', confirmDisabled: true, onConfirm: () => {} });
        dialog.closeConfirmDialog();
        dialog.openConfirmDialog({ title: 'Second', onConfirm: () => {} });

        expect(dialog.confirmDialogState).toMatchObject({ confirmLabel: 'Confirm', confirmVariant: 'destructive', confirmDisabled: false });
    });

    it('can hold the confirm button while something is checked', () => {
        const dialog = useConfirmDialog();

        dialog.openConfirmDialog({ title: 'Type the name', onConfirm: () => {} });
        dialog.setConfirmDialogConfirmDisabled(true);

        expect(dialog.confirmDialogState.confirmDisabled).toBe(true);
    });

    it('keeps each dialog to itself', () => {
        const one = useConfirmDialog();
        const two = useConfirmDialog();

        one.openConfirmDialog({ title: 'One', onConfirm: () => {} });

        expect(two.confirmDialogState.open).toBe(false);
    });
});

describe('getInitials', () => {
    it('takes the first letters of the first and last names', () => {
        expect(getInitials('ada lovelace')).toBe('AL');
        expect(getInitials('Ada King Lovelace')).toBe('AL');
        expect(getInitials('  ada  ')).toBe('A');
        expect(getInitials('')).toBe('');
        expect(getInitials(undefined)).toBe('');
    });
});
