import * as React from 'react';

import { fireEvent, render, screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import TillSettings from './till-settings';

let settings: Record<string, unknown> = {};
const mutate = vi.fn();
vi.mock('../../hooks/use-settings-api', () => ({
	default: () => ({ data: settings, mutate }),
}));

const rowLabels = [
	'Automatically show receipt after checkout',
	'Automatically print receipt',
	'Quick discount keys',
	'Default customer',
	'Currency and number formatting',
	'Tax display and price suffix',
];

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
		rowLabels.forEach((label) => {
			expect(switchState(`Cashiers can change: ${label}`)).toBe('true');
		});
		expect(screen.queryByText(lockedLine)).toBeNull();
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

	it('saves a changed discount rounded to 2 decimals', () => {
		render(<TillSettings />);

		enterDiscount(2, '12.345');

		expect(mutate).toHaveBeenCalledTimes(1);
		expect(mutate).toHaveBeenCalledWith({ till_quick_discounts: [5, 12.35, 15] });
	});

	it('drops a cleared discount from the list', () => {
		render(<TillSettings />);

		enterDiscount(3, '');

		expect(mutate).toHaveBeenCalledTimes(1);
		expect(mutate).toHaveBeenCalledWith({ till_quick_discounts: [5, 10] });
	});

	it('sends nothing when a blur leaves the list unchanged', () => {
		render(<TillSettings />);

		fireEvent.blur(discountInput(1));

		expect(mutate).not.toHaveBeenCalled();
	});

	it.each(['0', '101'])('refuses %s and marks the input invalid', (value) => {
		render(<TillSettings />);

		enterDiscount(1, value);

		expect(mutate).not.toHaveBeenCalled();
		expect(screen.getByText(invalidLine)).toBeTruthy();
		expect(discountInput(1)).toHaveAttribute('aria-invalid', 'true');
		expect(discountInput(2)).not.toHaveAttribute('aria-invalid');
	});

	it('saves the show receipt toggle', () => {
		render(<TillSettings />);

		fireEvent.click(screen.getByRole('switch', { name: rowLabels[0] }));

		expect(mutate).toHaveBeenCalledWith({ till_auto_show_receipt: false });
	});
});
