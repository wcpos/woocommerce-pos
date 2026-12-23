import * as React from 'react';

import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi, beforeEach, afterEach } from 'vitest';

import Access from './index';
import { i18n } from '../../translations';
import en from '../../translations/locales/en/wp-admin-settings.json';

import type { AccessTable, CapabilityGroups } from './rows';

const mutateMock = vi.fn();
const settingsData: { current: Record<string, unknown> } = { current: {} };

vi.mock('../../hooks/use-settings-api', () => ({
	default: () => ({ data: settingsData.current, mutate: mutateMock }),
}));

const PRODUCT_EDIT_CAPS = [
	'edit_product',
	'edit_products',
	'edit_others_products',
	'edit_private_products',
	'edit_published_products',
	'publish_products',
	'read_private_products',
];

const PRODUCT_DELETE_CAPS = [
	'delete_product',
	'delete_products',
	'delete_others_products',
	'delete_private_products',
	'delete_published_products',
];

const TABLE: AccessTable = {
	groups: [
		{ id: 'pos', label: 'Using the POS' },
		{ id: 'customers', label: 'Customers' },
		{ id: 'products', label: 'Products' },
		{ id: 'pages', label: 'Pages' },
	],
	rows: [
		{
			id: 'use_pos',
			label: 'Use the POS',
			group: 'pos',
			tier: 'store',
			kind: 'action',
			capabilities: ['access_woocommerce_pos'],
			note: null,
			administrator_locked: true,
		},
		{
			id: 'manage_settings',
			label: 'Manage settings',
			group: 'pos',
			tier: 'store',
			kind: 'action',
			capabilities: ['manage_woocommerce_pos'],
			note: null,
			administrator_locked: true,
		},
		{
			id: 'add_customer',
			label: 'Add customers',
			group: 'customers',
			tier: 'store',
			kind: 'action',
			capabilities: ['create_customers'],
			note: null,
			administrator_locked: false,
		},
		{
			id: 'edit_customer',
			label: 'Edit customers',
			group: 'customers',
			tier: 'store',
			kind: 'action',
			capabilities: ['edit_users'],
			note: null,
			administrator_locked: false,
		},
		{
			id: 'orders_page',
			label: 'Orders',
			group: 'pages',
			tier: 'none',
			kind: 'page',
			capabilities: ['wcpos_test_orders_page'],
			note: 'Not enforced yet. Coming in a later update.',
			administrator_locked: false,
		},
		{
			id: 'customers_page',
			label: 'Customers page',
			group: 'pages',
			tier: 'till',
			kind: 'page',
			capabilities: ['wcpos_test_customers_page'],
			note: 'The till keeps the data.',
			administrator_locked: false,
		},
		{
			id: 'edit_products',
			label: 'Edit products',
			group: 'products',
			tier: 'store',
			kind: 'action',
			capabilities: PRODUCT_EDIT_CAPS,
			note: null,
			administrator_locked: false,
		},
		{
			id: 'view_costs',
			label: 'View costs',
			group: 'products',
			tier: 'store',
			kind: 'data',
			capabilities: ['view_woocommerce_pos_costs'],
			note: "When off: your store stops sending cost, profit and margin to this role's tills.",
			administrator_locked: false,
		},
		{
			id: 'delete_products',
			label: 'Delete products',
			group: 'products',
			tier: 'store',
			kind: 'action',
			capabilities: PRODUCT_DELETE_CAPS,
			note: null,
			administrator_locked: false,
		},
	],
};

/**
 * Capability shape mirroring the settings API response, with every capability
 * revoked unless named in `granted`.
 */
function makeCapabilities(granted: string[] = []): CapabilityGroups {
	const toMap = (names: string[]) =>
		names.reduce<Record<string, boolean>>((acc, name) => {
			acc[name] = granted.includes(name);
			return acc;
		}, {});

	return {
		wcpos: toMap([
			'access_woocommerce_pos',
			'manage_woocommerce_pos',
			'view_woocommerce_pos_costs',
			'wcpos_test_orders_page',
			'wcpos_test_customers_page',
		]),
		wc: toMap([...PRODUCT_EDIT_CAPS, ...PRODUCT_DELETE_CAPS, 'create_customers']),
		wp: toMap(['read', 'edit_users', 'list_users']),
	};
}

function seed(capabilities: CapabilityGroups, roleId = 'administrator', defaults = capabilities) {
	settingsData.current = {
		[roleId]: { name: 'Administrator', capabilities, defaults },
	};
}

function openAdvanced() {
	fireEvent.click(screen.getByTestId('access-advanced-summary'));
}

beforeEach(() => {
	window.wcpos = { settings: { access: TABLE } };
	mutateMock.mockReset();
	settingsData.current = {};
});

const swapped = new Map<string, string>();
function swapMessage(key: keyof typeof en, value: string) {
	swapped.set(key, en[key]);
	i18n.addResource('en', 'wp-admin-settings', key, value);
}

afterEach(() => {
	delete window.wcpos;
	swapped.forEach((value, key) => i18n.addResource('en', 'wp-admin-settings', key, value));
	swapped.clear();
});

describe('Access screen notice', () => {
	it('links the documentation word to the access docs page', () => {
		seed(makeCapabilities());
		render(<Access />);

		expect(screen.getByRole('link', { name: 'documentation' })).toHaveAttribute(
			'href',
			'https://docs.wcpos.com/manage-store/staff-permissions'
		);
	});

	it('a translation still using <link> shows no raw tag', () => {
		swapMessage(
			'access.visit_documentation',
			'For more information please visit the <link>documentation</link>.'
		);
		seed(makeCapabilities());
		render(<Access />);

		expect(document.body.textContent).toContain('documentation');
		expect(document.body.textContent).not.toContain('<link>');
		expect(document.body.textContent).not.toContain('</link>');
	});
});

describe('Access screen promise table', () => {
	it('renders the boot groups and their labelled rows in order', () => {
		seed(makeCapabilities());
		render(<Access />);

		expect(screen.getByTestId('access-promise')).toHaveTextContent(
			'Switch a row off and your store refuses it, unless the row says otherwise.'
		);
		const table = within(screen.getByTestId('access-task-groups'));
		expect(table.getByRole('columnheader')).toHaveTextContent('Administrator can');
		expect(table.getAllByRole('row').slice(1)).toEqual(
			TABLE.groups.flatMap(({ id, label }) => {
				const group = table.getByTestId(`access-group-${id}`);
				expect(within(group).getByText(label)).toBeInTheDocument();
				return [
					group,
					...TABLE.rows
						.filter((row) => row.group === id)
						.map((row) => {
							const element = table.getByTestId(`access-row-${row.id}`);
							expect(
								within(element).getByRole('checkbox', { name: row.label })
							).toBeInTheDocument();
							return element;
						}),
				];
			})
		);
	});

	it('keeps the notice and roles but draws no data rows without the boot table', () => {
		delete window.wcpos;
		seed(makeCapabilities());
		render(<Access />);

		expect(screen.getByRole('link', { name: 'documentation' })).toBeInTheDocument();
		expect(screen.getByTestId('access-role-administrator')).toHaveTextContent('Administrator');
		expect(within(screen.getByTestId('access-task-groups')).getAllByRole('row')).toHaveLength(1);
	});

	it('renders a task group as checked when every member capability is granted', () => {
		seed(makeCapabilities(PRODUCT_EDIT_CAPS));

		render(<Access />);

		expect(screen.getByTestId('access-task-edit_products')).toBeChecked();
	});

	it('renders a task group as indeterminate when only some members are granted', () => {
		seed(makeCapabilities(['edit_product', 'edit_products']));

		render(<Access />);

		const checkbox = screen.getByTestId('access-task-edit_products');
		expect(checkbox).not.toBeChecked();
		expect(checkbox).toBePartiallyChecked();
	});

	it('renders a task group as unchecked when no members are granted', () => {
		seed(makeCapabilities());

		render(<Access />);

		const checkbox = screen.getByTestId('access-task-edit_products');
		expect(checkbox).not.toBeChecked();
		expect(checkbox).not.toBePartiallyChecked();
	});

	it('grants every member capability in a single mutate when clicked from indeterminate', () => {
		seed(makeCapabilities(['edit_product']));

		render(<Access />);
		fireEvent.click(screen.getByTestId('access-task-edit_products'));

		expect(mutateMock).toHaveBeenCalledTimes(1);
		expect(mutateMock).toHaveBeenCalledWith({
			administrator: {
				capabilities: {
					wc: PRODUCT_EDIT_CAPS.reduce<Record<string, boolean>>((acc, name) => {
						acc[name] = true;
						return acc;
					}, {}),
				},
			},
		});
	});

	it('revokes every member capability in a single mutate when clicked from checked', () => {
		seed(makeCapabilities(PRODUCT_EDIT_CAPS));

		render(<Access />);
		fireEvent.click(screen.getByTestId('access-task-edit_products'));

		expect(mutateMock).toHaveBeenCalledTimes(1);
		const payload = mutateMock.mock.calls[0][0].administrator.capabilities.wc;
		expect(Object.keys(payload).sort()).toEqual([...PRODUCT_EDIT_CAPS].sort());
		expect(Object.values(payload).every((value) => value === false)).toBe(true);
	});

	it('writes the customer-create capability under its WooCommerce group', () => {
		seed(makeCapabilities());

		render(<Access />);
		fireEvent.click(screen.getByTestId('access-task-add_customer'));

		expect(mutateMock).toHaveBeenCalledTimes(1);
		expect(mutateMock).toHaveBeenCalledWith({
			administrator: { capabilities: { wc: { create_customers: true } } },
		});
	});

	it('writes the WCPOS group capability for the POS access task', () => {
		seed(makeCapabilities(), 'cashier');

		render(<Access />);
		fireEvent.click(screen.getByTestId('access-role-cashier'));
		fireEvent.click(screen.getByTestId('access-task-use_pos'));

		expect(mutateMock).toHaveBeenCalledTimes(1);
		expect(mutateMock).toHaveBeenCalledWith({
			cashier: {
				capabilities: { wcpos: { access_woocommerce_pos: true } },
			},
		});
	});

	it('omits rows with no available members and keeps rows with some available members', () => {
		const capabilities = makeCapabilities();
		delete capabilities.wc.create_customers;
		delete capabilities.wc.edit_product;
		seed(capabilities);

		render(<Access />);

		expect(screen.queryByTestId('access-row-add_customer')).not.toBeInTheDocument();
		expect(screen.getByTestId('access-task-edit_products')).toBeInTheDocument();
	});

	it('shows the data note and the till exception with its note and docs link', () => {
		seed(makeCapabilities());

		render(<Access />);

		expect(screen.getByTestId('access-row-line-view_costs')).toHaveTextContent(
			"When off: your store stops sending cost, profit and margin to this role's tills."
		);
		const line = screen.getByTestId('access-row-line-customers_page');
		expect(line).toHaveTextContent('Only hidden at the till. The till keeps the data.');
		expect(within(line).getByRole('link', { name: 'Learn more' })).toHaveAttribute(
			'href',
			'https://docs.wcpos.com/manage-store/staff-permissions/enforced-or-hidden'
		);
		expect(screen.queryByTestId('access-row-line-edit_products')).not.toBeInTheDocument();
	});

	it('shows a not-enforced page row as a plain note without the till lead or link', () => {
		seed(makeCapabilities());
		render(<Access />);

		const line = screen.getByTestId('access-row-line-orders_page');
		expect(line.textContent).toBe('Not enforced yet. Coming in a later update.');
		expect(line).not.toHaveTextContent('Only hidden at the till.');
		expect(within(line).queryByRole('link')).not.toBeInTheDocument();
	});

	it('marks only rows with a member differing from its default', () => {
		seed(
			makeCapabilities(['edit_product', 'access_woocommerce_pos', 'create_customers']),
			'administrator',
			{ wc: { edit_product: false, create_customers: true } }
		);

		render(<Access />);

		expect(screen.getByTestId('access-row-changed-edit_products')).toBeInTheDocument();
		expect(screen.queryByTestId('access-row-changed-add_customer')).not.toBeInTheDocument();
		expect(screen.queryByTestId('access-row-changed-use_pos')).not.toBeInTheDocument();
	});
});

describe('Access screen advanced disclosure', () => {
	it('hides the raw capabilities until the disclosure is opened', () => {
		seed(makeCapabilities());

		render(<Access />);

		expect(screen.queryByLabelText('edit_products')).not.toBeInTheDocument();

		openAdvanced();

		expect(screen.getByLabelText('edit_products')).toBeInTheDocument();
		expect(screen.getByTestId('access-capability-group-wc')).toBeInTheDocument();
		expect(screen.getByTestId('access-capability-group-wcpos')).toBeInTheDocument();
		expect(screen.getByTestId('access-capability-group-wp')).toBeInTheDocument();
	});

	it('lists capabilities that belong to no task group', () => {
		seed(makeCapabilities());

		render(<Access />);
		expect(screen.queryByLabelText('list_users')).not.toBeInTheDocument();
		openAdvanced();

		expect(
			within(screen.getByTestId('access-capability-group-wp').parentElement!).getByLabelText(
				'list_users'
			)
		).toBeInTheDocument();
	});

	it('writes a single capability when a raw checkbox is toggled', () => {
		seed(makeCapabilities());

		render(<Access />);
		openAdvanced();
		fireEvent.click(screen.getByLabelText('edit_products'));

		expect(mutateMock).toHaveBeenCalledTimes(1);
		expect(mutateMock).toHaveBeenCalledWith({
			administrator: {
				capabilities: { wc: { edit_products: true } },
			},
		});
	});

	it('locks the two POS rows and their raw capabilities plus read for administrators only', () => {
		const capabilities = makeCapabilities([
			'access_woocommerce_pos',
			'manage_woocommerce_pos',
			'read',
		]);
		seed(capabilities);
		settingsData.current.shop_manager = {
			name: 'Shop manager',
			capabilities,
			defaults: capabilities,
		};

		render(<Access />);
		openAdvanced();

		for (const id of ['use_pos', 'manage_settings']) {
			expect(screen.getByTestId(`access-task-${id}`)).toBeDisabled();
			expect(screen.getByTestId(`access-row-line-${id}`)).toHaveTextContent(
				'Always on for administrators'
			);
		}
		for (const name of ['read', 'access_woocommerce_pos', 'manage_woocommerce_pos']) {
			expect(screen.getByLabelText(name)).toBeDisabled();
		}

		fireEvent.click(screen.getByTestId('access-role-shop_manager'));
		for (const id of ['use_pos', 'manage_settings']) {
			expect(screen.getByTestId(`access-task-${id}`)).toBeEnabled();
			expect(screen.queryByTestId(`access-row-line-${id}`)).not.toBeInTheDocument();
		}
		for (const name of ['read', 'access_woocommerce_pos', 'manage_woocommerce_pos']) {
			expect(screen.getByLabelText(name)).toBeEnabled();
		}
	});

	it('lets an administrator who lost POS access grant it back', () => {
		seed(makeCapabilities(['manage_woocommerce_pos', 'read']));

		render(<Access />);
		openAdvanced();

		expect(screen.getByTestId('access-task-use_pos')).toBeEnabled();
		expect(screen.queryByTestId('access-row-line-use_pos')).not.toBeInTheDocument();
		expect(screen.getByLabelText('access_woocommerce_pos')).toBeEnabled();
		expect(screen.getByTestId('access-task-manage_settings')).toBeDisabled();
		expect(screen.getByLabelText('manage_woocommerce_pos')).toBeDisabled();

		fireEvent.click(screen.getByTestId('access-task-use_pos'));

		expect(mutateMock).toHaveBeenCalledTimes(1);
		expect(mutateMock).toHaveBeenCalledWith({
			administrator: {
				capabilities: { wcpos: { access_woocommerce_pos: true } },
			},
		});
	});
});

describe('Access screen restrictions', () => {
	it('counts the on and partial rows and filters to off and partial rows only', () => {
		const all = TABLE.rows.flatMap((row) => row.capabilities);
		const capabilities = makeCapabilities(all);
		capabilities.wc.edit_product = false;
		for (const name of PRODUCT_DELETE_CAPS) capabilities.wc[name] = false;
		seed(capabilities);
		const unrestricted = makeCapabilities(all);
		settingsData.current.shop_manager = {
			name: 'Shop manager',
			capabilities: unrestricted,
			defaults: unrestricted,
		};
		render(<Access />);

		expect(screen.getByTestId('access-group-count-pos')).toHaveTextContent('All 2 on');
		expect(screen.getByTestId('access-group-count-products')).toHaveTextContent(
			'1 of 3 on · 1 partly'
		);
		expect(screen.getByTestId('access-restricted-count')).toHaveTextContent('2 restricted');
		fireEvent.click(screen.getByRole('checkbox', { name: 'Show only restrictions' }));
		expect(screen.getByTestId('access-group-count-products')).toHaveTextContent('2 restricted');
		expect(within(screen.getByTestId('access-task-groups')).getAllByRole('row').slice(1)).toEqual([
			screen.getByTestId('access-group-products'),
			screen.getByTestId('access-row-edit_products'),
			screen.getByTestId('access-row-delete_products'),
		]);

		fireEvent.click(screen.getByTestId('access-role-shop_manager'));
		expect(screen.getByTestId('access-filter-restrictions')).toBeChecked();
		expect(screen.getByTestId('access-restricted-count')).toHaveTextContent('0 restricted');
		expect(screen.getByTestId('access-no-restrictions')).toHaveTextContent(
			'Nothing is restricted for this role.'
		);
	});

	it('counts fully granted rows in a group with an off row and no partial rows', () => {
		seed(makeCapabilities(['create_customers']));
		render(<Access />);
		expect(screen.getByTestId('access-group-count-customers')).toHaveTextContent('1 of 2 on');
	});
});

describe('Access screen defaults and mixed tasks', () => {
	it('shows the granted count and lets Review open advanced permissions', () => {
		seed(makeCapabilities(PRODUCT_EDIT_CAPS.slice(0, 3)));
		render(<Access />);

		expect(screen.getByText('3 of 7')).toHaveAttribute(
			'title',
			'3 of the 7 permissions behind this task are granted. Tick the box to grant the rest.'
		);
		expect(screen.queryByText('partly granted')).not.toBeInTheDocument();
		fireEvent.click(screen.getByRole('button', { name: 'Review' }));
		expect(screen.getByTestId('access-advanced')).toHaveAttribute('open');
		expect(screen.getByLabelText('edit_products')).toBeInTheDocument();
	});

	it('disables restore at defaults and ignores permissions WCPOS does not own', () => {
		seed(makeCapabilities(PRODUCT_EDIT_CAPS), 'administrator', {
			wcpos: { access_woocommerce_pos: false, manage_woocommerce_pos: false },
		});
		render(<Access />);

		expect(screen.getByTestId('access-restore-defaults')).toBeDisabled();
		expect(screen.getByText('Using the WCPOS defaults')).toBeInTheDocument();
		expect(
			screen.getByRole('heading', {
				name: 'What the Administrator role can do',
			})
		).toBeInTheDocument();
		expect(screen.getByTestId('access-role-administrator').querySelector('[title]')).toBeNull();
	});

	it('previews only grants and removals and restores exactly the selected defaults', () => {
		const defaults = makeCapabilities([...PRODUCT_EDIT_CAPS, 'access_woocommerce_pos']);
		seed(makeCapabilities(), 'administrator');
		settingsData.current.cashier = {
			name: 'Cashier',
			defaults,
			capabilities: makeCapabilities(['delete_products', 'access_woocommerce_pos']),
		};
		render(<Access />);
		fireEvent.click(screen.getByTestId('access-role-cashier'));

		expect(screen.getByTestId('access-restore-defaults')).toBeEnabled();
		expect(screen.getByText('Changed from the WCPOS defaults')).toBeInTheDocument();
		expect(screen.getByTestId('access-role-cashier').querySelector('[title]')).toHaveAttribute(
			'title',
			'Changed from the WCPOS defaults'
		);
		fireEvent.click(screen.getByTestId('access-restore-defaults'));
		expect(screen.getByRole('dialog')).toHaveAccessibleName(
			'Restore the default privileges for Cashier?'
		);
		expect(screen.getByText('Grant').parentElement).toHaveTextContent('Edit products');
		expect(screen.getByText('Remove').parentElement).toHaveTextContent('Delete products');
		expect(screen.getByRole('dialog')).not.toHaveTextContent('Keep');
		expect(screen.getByRole('dialog')).not.toHaveTextContent('Use the POS');
		expect(mutateMock).not.toHaveBeenCalled();

		fireEvent.click(screen.getByTestId('access-restore-confirm'));
		expect(mutateMock).toHaveBeenCalledTimes(1);
		expect(mutateMock).toHaveBeenCalledWith({
			cashier: { capabilities: defaults },
		});
		expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
	});

	it('lists capabilities outside every task that the restore will change', () => {
		const defaults = makeCapabilities([...PRODUCT_EDIT_CAPS, 'access_woocommerce_pos']);
		defaults.wcpos.manage_woocommerce_pos_cash = true;
		defaults.wcpos.view_woocommerce_pos_reports = false;
		const capabilities = makeCapabilities([...PRODUCT_EDIT_CAPS, 'access_woocommerce_pos']);
		capabilities.wcpos.manage_woocommerce_pos_cash = false;
		capabilities.wcpos.view_woocommerce_pos_reports = true;
		seed(makeCapabilities(), 'administrator');
		settingsData.current.cashier = { name: 'Cashier', defaults, capabilities };
		render(<Access />);
		fireEvent.click(screen.getByTestId('access-role-cashier'));
		fireEvent.click(screen.getByTestId('access-restore-defaults'));

		expect(screen.getByTestId('access-restore-individual-grant')).toHaveTextContent(
			'manage_woocommerce_pos_cash'
		);
		expect(screen.getByTestId('access-restore-individual-remove')).toHaveTextContent(
			'view_woocommerce_pos_reports'
		);
	});

	it('lists each changing capability when a restore leaves a row partly granted', () => {
		seed(
			makeCapabilities(['edit_products', 'publish_products']),
			'administrator',
			makeCapabilities(['edit_product', 'publish_products'])
		);
		render(<Access />);
		fireEvent.click(screen.getByTestId('access-restore-defaults'));

		expect(
			screen.getByTestId('access-restore-individual-grant').querySelector('code')
		).toHaveTextContent(/^edit_product$/);
		expect(
			screen.getByTestId('access-restore-individual-remove').querySelector('code')
		).toHaveTextContent(/^edit_products$/);
		expect(screen.getByRole('dialog')).not.toHaveTextContent('Edit products');
	});

	it('uses removal copy and lists only changing members of rows partly covered by defaults', () => {
		seed(makeCapabilities(['access_woocommerce_pos', 'edit_products']), 'administrator', {
			wcpos: { access_woocommerce_pos: false },
			wc: { edit_products: false },
		});
		render(<Access />);
		fireEvent.click(screen.getByTestId('access-restore-defaults'));

		expect(screen.getByRole('dialog')).toHaveAccessibleName(
			'Remove POS privileges from Administrator?'
		);
		expect(screen.getByRole('dialog')).not.toHaveTextContent('Edit products');
		expect(screen.getByTestId('access-restore-individual-remove')).toHaveTextContent(
			'edit_products'
		);
		expect(screen.queryByText('Grant')).not.toBeInTheDocument();
		expect(screen.queryByText('Keep')).not.toBeInTheDocument();
		fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
		expect(mutateMock).not.toHaveBeenCalled();
		expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
	});
});
