import * as React from 'react';

import { act, fireEvent, render, screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import TillSettings from './till-settings';

let settings: Record<string, unknown> = {};
const mutate = vi.fn();
vi.mock('../../hooks/use-settings-api', () => ({
	default: () => ({ data: settings, mutate }),
}));

const lockRows = [
	['Automatically show receipt after checkout', 'auto_show_receipt'],
	['Automatically print receipt', 'auto_print_receipt'],
	['Quick discount keys', 'quick_discounts'],
	['Default customer', 'default_customer'],
	['Currency and number formatting', 'currency_format'],
	['Tax display and price suffix', 'tax_display'],
] as const;

const populatedSettings = {
	till_auto_show_receipt: false,
	till_auto_print_receipt: true,
	till_quick_discounts: [7, 8],
	till_locks: { tax_display: true },
};

const lockedLine = 'Set by your store on every till.';
const invalidLine = 'Each discount must be more than 0 and at most 100.';

function row(label: string) {
	return screen.getByText(label).closest('tr') as HTMLElement;
}

function switchState(name: string) {
	return screen.getByRole('switch', { name }).getAttribute('aria-checked');
}

function discountInput(number: number) {
	return screen.getByRole('textbox', { name: `Quick discount key ${number}` }) as HTMLInputElement;
}

function enterDiscount(number: number, value: string) {
	const input = discountInput(number);
	fireEvent.change(input, { target: { value } });
	fireEvent.blur(input);
}

describe('Till settings', () => {
	beforeEach(() => {
		settings = {};
		mutate.mockClear();
	});

	it('reads every missing till key as its default', () => {
		render(<TillSettings />);

		expect(switchState('Automatically show receipt after checkout')).toBe('true');
		expect(switchState('Automatically print receipt')).toBe('false');
		expect([1, 2, 3].map((number) => discountInput(number).value)).toEqual(['5', '10', '15']);
		lockRows.forEach(([label]) => {
			expect(switchState(`Cashiers can change: ${label}`)).toBe('true');
		});
		expect(screen.queryByText(lockedLine)).toBeNull();
	});

	it('reads the stored receipt toggles, discounts and cashier locks', () => {
		settings = populatedSettings;
		render(<TillSettings />);

		expect(switchState('Automatically show receipt after checkout')).toBe('false');
		expect(switchState('Automatically print receipt')).toBe('true');
		expect([1, 2, 3].map((number) => discountInput(number).value)).toEqual(['7', '8', '']);
		lockRows.forEach(([label, lockKey]) => {
			expect(switchState(`Cashiers can change: ${label}`)).toBe(
				lockKey === 'tax_display' ? 'false' : 'true'
			);
		});
	});

	it.each(lockRows)('writes only the lock for %s and reads it on that row', (label, lockKey) => {
		settings =
			lockKey === 'tax_display'
				? { ...populatedSettings, till_locks: { quick_discounts: true } }
				: populatedSettings;
		const { rerender } = render(<TillSettings />);
		const name = `Cashiers can change: ${label}`;
		fireEvent.click(screen.getByRole('switch', { name }));
		expect(mutate).toHaveBeenCalledTimes(1);
		expect(mutate).toHaveBeenCalledWith({ till_locks: { [lockKey]: true } });

		settings = { ...settings, till_locks: { [lockKey]: true } };
		rerender(<TillSettings />);
		expect(within(row(label)).getByText(lockedLine)).toBeTruthy();
		expect(screen.getAllByText(lockedLine)).toHaveLength(1);
		expect(switchState(name)).toBe('false');
	});

	it('locks quick discounts when Cashiers can change is switched off', () => {
		render(<TillSettings />);

		const toggle = screen.getByRole('switch', { name: 'Cashiers can change: Quick discount keys' });
		fireEvent.click(toggle);

		expect(mutate).toHaveBeenCalledTimes(1);
		expect(mutate).toHaveBeenCalledWith({ till_locks: { quick_discounts: true } });
	});

	it('says a locked setting is set by the store, on that row only', () => {
		settings = { till_locks: { tax_display: true } };
		render(<TillSettings />);

		expect(within(row('Tax display and price suffix')).getByText(lockedLine)).toBeTruthy();
		expect(screen.getAllByText(lockedLine)).toHaveLength(1);
		expect(switchState('Cashiers can change: Tax display and price suffix')).toBe('false');
	});

	it('renders eight numbered quick discount keys', () => {
		render(<TillSettings />);

		expect(screen.getAllByRole('textbox', { name: /Quick discount key/ })).toHaveLength(8);
		expect([1, 2, 3, 4, 5, 6, 7, 8].map((number) => discountInput(number).value)).toEqual([
			'5',
			'10',
			'15',
			'',
			'',
			'',
			'',
			'',
		]);
	});

	it.each([
		['20', [5, 10, 15, 20]],
		['3', [3, 5, 10, 15]],
	] as const)('saves a fourth key of %s in ascending order', (value, expected) => {
		render(<TillSettings />);
		enterDiscount(4, value);

		expect(mutate).toHaveBeenCalledWith(
			{ till_quick_discounts: expected },
			{ onSettled: expect.any(Function) }
		);
	});

	it('clears a duplicate fourth key without saving', () => {
		render(<TillSettings />);
		enterDiscount(4, '10');

		expect(mutate).not.toHaveBeenCalled();
		expect(discountInput(4).value).toBe('');
	});

	it('saves a changed discount rounded to 2 decimals', () => {
		render(<TillSettings />);

		enterDiscount(2, '12.345');

		expect(mutate).toHaveBeenCalledTimes(1);
		expect(mutate).toHaveBeenCalledWith(
			{ till_quick_discounts: [5, 12.35, 15] },
			{ onSettled: expect.any(Function) }
		);
	});

	it('drops a cleared discount from the list', () => {
		render(<TillSettings />);

		enterDiscount(3, '');

		expect(mutate).toHaveBeenCalledTimes(1);
		expect(mutate).toHaveBeenCalledWith(
			{ till_quick_discounts: [5, 10] },
			{ onSettled: expect.any(Function) }
		);
	});

	it('keeps each slot as typed while focus moves between keys', () => {
		settings = { till_quick_discounts: [5, 10, 15] };
		render(<TillSettings />);
		const [first, second, third] = [1, 2, 3].map(discountInput);

		fireEvent.change(first, { target: { value: '20' } });
		fireEvent.blur(first, { relatedTarget: second });
		expect(second.value).toBe('10');
		expect(mutate).not.toHaveBeenCalled();

		fireEvent.change(second, { target: { value: '25' } });
		fireEvent.blur(second, { relatedTarget: third });
		fireEvent.change(third, { target: { value: '30' } });
		fireEvent.blur(third, { relatedTarget: null });
		expect(mutate).toHaveBeenCalledTimes(1);
		expect(mutate.mock.calls[0][0]).toEqual({ till_quick_discounts: [20, 25, 30] });
		expect([first.value, second.value, third.value]).toEqual(['20', '25', '30']);
	});

	it('sorts the slots only when focus leaves the group', () => {
		settings = { till_quick_discounts: [5, 10, 15] };
		render(<TillSettings />);
		const [first, second, third] = [1, 2, 3].map(discountInput);

		fireEvent.change(first, { target: { value: '40' } });
		fireEvent.blur(first, { relatedTarget: second });
		expect([first.value, second.value, third.value]).toEqual(['40', '10', '15']);

		fireEvent.blur(second, { relatedTarget: null });
		expect([first.value, second.value, third.value]).toEqual(['10', '15', '40']);
		expect(mutate).toHaveBeenCalledTimes(1);
		expect(mutate.mock.calls[0][0]).toEqual({ till_quick_discounts: [10, 15, 40] });
	});

	it('does not resync the slots from a new stored list while a key has focus', () => {
		settings = { till_quick_discounts: [5, 10, 15] };
		const { rerender } = render(<TillSettings />);
		fireEvent.focus(discountInput(2));

		settings = { till_quick_discounts: [1, 2, 3] };
		rerender(<TillSettings />);
		expect([1, 2, 3].map((number) => discountInput(number).value)).toEqual(['5', '10', '15']);
	});

	it('restores the stored list after a failed save once focus has left', () => {
		settings = { till_quick_discounts: [5, 10, 15] };
		const { rerender } = render(<TillSettings />);
		const third = discountInput(3);

		fireEvent.focus(third);
		fireEvent.change(third, { target: { value: '' } });
		fireEvent.blur(third, { relatedTarget: null });
		expect(mutate).toHaveBeenCalledTimes(1);
		expect(mutate.mock.calls[0][0]).toEqual({ till_quick_discounts: [5, 10] });

		act(() => mutate.mock.calls[0][1].onSettled(undefined, new Error('nope')));
		rerender(<TillSettings />);
		expect([1, 2, 3].map((number) => discountInput(number).value)).toEqual(['5', '10', '15']);
	});

	it('takes a new stored list after focus has left the group', () => {
		settings = { till_quick_discounts: [5, 10, 15] };
		const { rerender } = render(<TillSettings />);
		const second = discountInput(2);

		fireEvent.focus(second);
		fireEvent.blur(second, { relatedTarget: null });
		expect(mutate).not.toHaveBeenCalled();

		settings = { till_quick_discounts: [1, 2, 3] };
		rerender(<TillSettings />);
		expect([1, 2, 3].map((number) => discountInput(number).value)).toEqual(['1', '2', '3']);
	});

	it('saves when Tab leaves the last key for a control outside the group', () => {
		settings = { till_quick_discounts: [5, 10, 15] };
		render(<TillSettings />);
		const fourth = discountInput(4);
		const receiptSwitch = screen.getByRole('switch', {
			name: 'Automatically show receipt after checkout',
		});

		fireEvent.focus(fourth);
		fireEvent.change(fourth, { target: { value: '50' } });
		fireEvent.blur(fourth, { relatedTarget: receiptSwitch });
		expect(mutate).toHaveBeenCalledTimes(1);
		expect(mutate.mock.calls[0][0]).toEqual({ till_quick_discounts: [5, 10, 15, 50] });
	});

	it('keeps an edit made while a discount save is in flight', () => {
		settings = { till_quick_discounts: [5, 10, 15] };
		const { rerender } = render(<TillSettings />);
		enterDiscount(3, '');
		expect(mutate.mock.calls[0][0]).toEqual({ till_quick_discounts: [5, 10] });
		rerender(<TillSettings />);
		fireEvent.change(discountInput(1), { target: { value: '7' } });

		settings = { till_quick_discounts: [5, 10] };
		rerender(<TillSettings />);
		act(() => mutate.mock.calls[0][1].onSettled(settings, null));
		rerender(<TillSettings />);
		expect(discountInput(1).value).toBe('7');
		fireEvent.blur(discountInput(1));
		expect(mutate.mock.calls[1][0]).toEqual({ till_quick_discounts: [7, 10] });
	});

	it('does not show slots retained by the optimistic array merge', () => {
		settings = { till_quick_discounts: [5, 10, 15] };
		const { rerender } = render(<TillSettings />);
		fireEvent.change(discountInput(1), { target: { value: '20' } });
		fireEvent.change(discountInput(2), { target: { value: '' } });
		enterDiscount(3, '');
		expect(mutate).toHaveBeenCalledTimes(1);
		expect(mutate.mock.calls[0][0]).toEqual({ till_quick_discounts: [20] });

		settings = { till_quick_discounts: [20, 10, 15] };
		rerender(<TillSettings />);
		expect([1, 2, 3].map((number) => discountInput(number).value)).toEqual(['20', '', '']);
		settings = { till_quick_discounts: [20] };
		rerender(<TillSettings />);
		act(() => mutate.mock.calls[0][1].onSettled(settings, null));
		expect([1, 2, 3].map((number) => discountInput(number).value)).toEqual(['20', '', '']);
	});

	it('restores the stored list when a discount save fails', () => {
		settings = { till_quick_discounts: [5, 10, 15] };
		const { rerender } = render(<TillSettings />);
		enterDiscount(3, '');
		act(() => mutate.mock.calls[0][1].onSettled(undefined, new Error('nope')));
		rerender(<TillSettings />);
		expect([1, 2, 3].map((number) => discountInput(number).value)).toEqual(['5', '10', '15']);
	});

	it('sends nothing when a blur leaves the list unchanged', () => {
		render(<TillSettings />);

		fireEvent.blur(discountInput(1));

		expect(mutate).not.toHaveBeenCalled();
	});

	it.each(['0', '101', '-5', 'abc'])('refuses %s and marks the input invalid', (value) => {
		render(<TillSettings />);

		enterDiscount(1, value);

		expect(mutate).not.toHaveBeenCalled();
		expect(screen.getByText(invalidLine)).toBeTruthy();
		expect(discountInput(1)).toHaveAttribute('aria-invalid', 'true');
		expect(discountInput(2)).not.toHaveAttribute('aria-invalid');
	});

	it('announces the validation error and describes only the invalid input', () => {
		render(<TillSettings />);
		enterDiscount(2, '101');

		const alert = screen.getByRole('alert');
		expect(alert).toHaveTextContent(invalidLine);
		expect(alert.id).toBeTruthy();
		expect(discountInput(2)).toHaveAttribute('aria-describedby', alert.id);
		expect(discountInput(1)).not.toHaveAttribute('aria-describedby');
	});

	it('saves the show receipt toggle', () => {
		render(<TillSettings />);

		fireEvent.click(
			screen.getByRole('switch', { name: 'Automatically show receipt after checkout' })
		);

		expect(mutate).toHaveBeenCalledWith({ till_auto_show_receipt: false });
	});

	it('saves the print receipt toggle', () => {
		render(<TillSettings />);
		fireEvent.click(screen.getByRole('switch', { name: 'Automatically print receipt' }));
		expect(mutate).toHaveBeenCalledWith({ till_auto_print_receipt: true });
	});

	it('shows Lock the till at Never by default, with no cashier lock', () => {
		render(<TillSettings />);

		const select = screen.getByRole('combobox', { name: 'Lock the till' }) as HTMLSelectElement;
		expect(select.value).toBe('never');
		expect(Array.from(select.options).map((option) => [option.value, option.text])).toEqual([
			['never', 'Never'],
			['after_sale', 'After each sale'],
			['1', 'After 1 minute'],
			['5', 'After 5 minutes'],
			['15', 'After 15 minutes'],
			['30', 'After 30 minutes'],
		]);
		expect(screen.queryByRole('switch', { name: 'Cashiers can change: Cashier PINs' })).toBeNull();
		expect(screen.queryByRole('switch', { name: 'Cashiers can change: Lock the till' })).toBeNull();
	});

	it('reads the stored Lock the till', () => {
		settings = { till_lock_after: '15' };
		render(<TillSettings />);

		expect(
			(screen.getByRole('combobox', { name: 'Lock the till' }) as HTMLSelectElement).value
		).toBe('15');
	});

	it('saves Lock the till', () => {
		render(<TillSettings />);

		fireEvent.change(screen.getByRole('combobox', { name: 'Lock the till' }), {
			target: { value: 'after_sale' },
		});
		expect(mutate).toHaveBeenLastCalledWith({ till_lock_after: 'after_sale' });
		expect(mutate).toHaveBeenCalledTimes(1);
	});
});
