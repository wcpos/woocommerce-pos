import * as React from 'react';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import TillSettings from './till-settings';

const { apiFetch } = vi.hoisted(() => ({ apiFetch: vi.fn() }));
vi.mock('@wordpress/api-fetch', () => ({ default: apiFetch }));
vi.mock('@wcpos/ui', async (importOriginal) => ({
	...(await importOriginal<typeof import('@wcpos/ui')>()),
	useSnackbar: () => ({ addSnackbar: vi.fn(), removeSnackbar: vi.fn() }),
}));

type Settings = Record<string, unknown>;
type Post = {
	data: Settings;
	resolve: (settings: Settings) => void;
	reject: (error: Error) => void;
};

const key = ['checkout'];
let server: Settings;
let pending: Post[];

function discountInput(number: number) {
	return screen.getByRole('textbox', { name: `Quick discount key ${number}` }) as HTMLInputElement;
}

function inputValues() {
	return [1, 2, 3].map((number) => discountInput(number).value);
}

async function clearThirdKeyThenClick(switchName: string) {
	const client = new QueryClient({
		defaultOptions: {
			queries: { retry: false, gcTime: Infinity },
			mutations: { retry: false, gcTime: Infinity },
		},
	});
	client.setQueryData(key, server);
	render(
		<QueryClientProvider client={client}>
			<React.Suspense fallback={null}>
				<TillSettings />
			</React.Suspense>
		</QueryClientProvider>
	);
	const third = discountInput(3);
	fireEvent.change(third, { target: { value: '' } });
	fireEvent.blur(third);
	await waitFor(() => expect(pending).toHaveLength(1));
	expect(pending[0].data).toEqual({ till_quick_discounts: [5, 10] });
	fireEvent.click(screen.getByRole('switch', { name: switchName }));
	await waitFor(() => expect(pending).toHaveLength(2));
	return client;
}

async function resolvePost(post: Post) {
	server = { ...server, ...post.data };
	await act(async () => post.resolve(server));
}

describe('Quick discount list saves', () => {
	beforeEach(() => {
		server = { till_quick_discounts: [5, 10, 15], till_locks: {} };
		pending = [];
		apiFetch.mockImplementation(({ method, data }) => {
			if (method === 'POST' || data !== undefined) {
				return new Promise<Settings>((resolve, reject) => {
					pending.push({ data, resolve, reject });
				});
			}
			return Promise.resolve(server);
		});
	});

	it('shows a newer stored list after a lock switch click without posting it on blur', async () => {
		const client = await clearThirdKeyThenClick('Cashiers can change: Default customer');
		expect(pending[1].data).toEqual({ till_locks: { default_customer: true } });
		await resolvePost(pending[1]);
		await resolvePost(pending[0]);
		act(() => {
			client.setQueryData(key, { ...server, till_quick_discounts: [1, 2, 3] });
		});
		await waitFor(() => expect(inputValues()).toEqual(['1', '2', '3']));

		const first = discountInput(1);
		await act(async () => {
			fireEvent.focus(first);
			fireEvent.blur(first);
		});
		expect(pending).toHaveLength(2);
	});

	it('restores a failed list save after a receipt toggle click', async () => {
		await clearThirdKeyThenClick('Automatically print receipt');
		expect(pending[1].data).toEqual({ till_auto_print_receipt: true });
		await resolvePost(pending[1]);
		await act(async () => pending[0].reject(new Error('List save failed')));
		await waitFor(() => expect(inputValues()).toEqual(['5', '10', '15']));
	});
});
