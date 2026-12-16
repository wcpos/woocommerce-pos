import * as React from 'react';

import classNames from 'classnames';

import {
	Table,
	TableBody,
	TableCell,
	TableHead,
	TableHeader,
	TableHeaderRow,
	TableRow,
} from '@wcpos/ui';

import { Select, TextInput, Toggle } from '../../components/ui';
import useSettingsApi from '../../hooks/use-settings-api';
import { t } from '../../translations';

export type TillLockKey =
	| 'auto_show_receipt'
	| 'auto_print_receipt'
	| 'quick_discounts'
	| 'default_customer'
	| 'currency_format'
	| 'tax_display';

/** The store values the app bundles, used while a key is missing from the settings. */
const DEFAULT_QUICK_DISCOUNTS = [5, 10, 15];

/** The Lock the till values the server accepts, in the order the merchant reads them. */
const LOCK_AFTER_VALUES = ['never', 'after_sale', '1', '5', '15', '30'] as const;

/** The server keeps at most eight quick discount keys. */
const QUICK_DISCOUNT_SLOTS = 8;

/**
 * Rounds to 2 decimals. Going through 12 significant digits first keeps 12.345 at 12.35,
 * where `12.345 * 100` alone is 1234.4999… and would round down.
 */
function roundToCents(value: number): number {
	return Math.round(Number((value * 100).toPrecision(12))) / 100;
}

/** One input per slot from a stored list joined with commas; slots past the list are empty. */
function toInputs(storedKey: string): string[] {
	const values = storedKey === '' ? [] : storedKey.split(',');
	return Array.from({ length: QUICK_DISCOUNT_SLOTS }, (_, i) => values[i] ?? '');
}

function QuickDiscounts({ stored }: { stored: number[] }) {
	// Use a separate mutation observer so a switch save cannot drop the list save's onSettled.
	const { mutate } = useSettingsApi('checkout');
	const storedKey = stored.join(',');
	const [inputs, setInputs] = React.useState<string[]>(() => toInputs(storedKey));
	const [invalid, setInvalid] = React.useState<number[]>([]);
	const invalidId = React.useId();
	const [settledSaves, setSettledSaves] = React.useState(0);
	// Don't replace a typing owner's draft or show an optimistic array merge.
	const editedSinceBlur = React.useRef(false);
	const listSaveInFlight = React.useRef(false);
	const groupRef = React.useRef<HTMLDivElement>(null);
	const groupHasFocus = React.useRef(false);

	React.useEffect(() => {
		if (groupHasFocus.current || editedSinceBlur.current || listSaveInFlight.current) return;
		setInputs(toInputs(storedKey));
		setInvalid([]);
	}, [storedKey, settledSaves]);

	const handleBlur = (event: React.FocusEvent<HTMLInputElement>) => {
		if (event.relatedTarget instanceof Node && groupRef.current?.contains(event.relatedTarget))
			return;
		groupHasFocus.current = false;
		editedSinceBlur.current = false;
		const filled = inputs
			.map((value, index) => ({ index, value: value.trim() }))
			.filter(({ value }) => value !== '');
		const bad = filled
			.filter(({ value }) => {
				const parsed = Number(value);
				return !Number.isFinite(parsed) || parsed <= 0 || parsed > 100 || roundToCents(parsed) <= 0;
			})
			.map(({ index }) => index);

		setInvalid(bad);
		if (bad.length > 0) return;

		const rounded = filled.map(({ value }) => roundToCents(Number(value)));
		const list = Array.from(new Set(rounded)).sort((left, right) => left - right);
		setInputs(toInputs(list.join(',')));
		if (list.join(',') !== storedKey) {
			listSaveInFlight.current = true;
			mutate(
				{ till_quick_discounts: list },
				{
					onSettled: () => {
						listSaveInFlight.current = false;
						setSettledSaves((count) => count + 1);
					},
				}
			);
		}
	};

	return (
		<>
			<div ref={groupRef} className="wcpos:flex wcpos:flex-wrap wcpos:items-center wcpos:gap-3">
				{inputs.map((value, index) => (
					<div key={index} className="wcpos:flex wcpos:items-center wcpos:gap-1">
						<div className="wcpos:w-14">
							<TextInput
								aria-label={t('checkout.till_quick_discount_key', { number: index + 1 })}
								aria-describedby={invalid.includes(index) ? invalidId : undefined}
								inputMode="decimal"
								value={value}
								error={invalid.includes(index)}
								onChange={(event) => {
									editedSinceBlur.current = true;
									const next = [...inputs];
									next[index] = event.target.value;
									setInputs(next);
								}}
								onFocus={() => {
									groupHasFocus.current = true;
								}}
								onBlur={handleBlur}
							/>
						</div>
						<span>%</span>
					</div>
				))}
			</div>
			{invalid.length > 0 && (
				<div id={invalidId} role="alert" className="wcpos:mt-1 wcpos:text-xs wcpos:text-gray-500">
					{t('checkout.till_quick_discounts_invalid')}
				</div>
			)}
		</>
	);
}

/**
 * Store-wide till values, and for each till setting whether cashiers can change it.
 */
function TillSettings() {
	const { data, mutate } = useSettingsApi('checkout');
	const lockAfterId = React.useId();
	const locks: Partial<Record<TillLockKey, boolean>> = data?.till_locks ?? {};
	const quickDiscounts: number[] = Array.isArray(data?.till_quick_discounts)
		? data.till_quick_discounts
		: DEFAULT_QUICK_DISCOUNTS;

	const storeToggle = (key: string, fallback: boolean, label: string) => (
		<Toggle
			aria-label={label}
			checked={data?.[key] ?? fallback}
			onChange={(checked: boolean) => mutate({ [key]: checked })}
		/>
	);
	const grey = (text: string) => <span className="wcpos:text-xs wcpos:text-gray-500">{text}</span>;
	const showLabel = t('checkout.till_auto_show_receipt');
	const printLabel = t('checkout.till_auto_print_receipt');
	const showToggle = storeToggle('till_auto_show_receipt', true, showLabel);
	const printToggle = storeToggle('till_auto_print_receipt', false, printLabel);
	const discounts = <QuickDiscounts stored={quickDiscounts} />;
	const inGeneral = grey(t('checkout.till_set_in_general'));
	const inWooCommerce = grey(t('checkout.till_set_in_woocommerce'));

	const rows: { lock: TillLockKey; label: string; setting: React.ReactNode }[] = [
		{ lock: 'auto_show_receipt', label: showLabel, setting: showToggle },
		{ lock: 'auto_print_receipt', label: printLabel, setting: printToggle },
		{ lock: 'quick_discounts', label: t('checkout.till_quick_discounts'), setting: discounts },
		{ lock: 'default_customer', label: t('checkout.till_default_customer'), setting: inGeneral },
		{ lock: 'currency_format', label: t('checkout.till_currency_format'), setting: inWooCommerce },
		{ lock: 'tax_display', label: t('checkout.till_tax_display'), setting: inWooCommerce },
	];

	return (
		<>
			<Table>
				<TableHeader>
					<TableHeaderRow>
						<TableHead scope="col">{t('checkout.till_setting')}</TableHead>
						<TableHead scope="col">{t('checkout.till_store_setting')}</TableHead>
						<TableHead scope="col" className="wcpos:text-center">
							{t('checkout.till_cashiers_can_change')}
						</TableHead>
					</TableHeaderRow>
				</TableHeader>
				<TableBody>
					{rows.map(({ lock, label, setting }, index) => {
						const locked = locks[lock] ?? false;
						return (
							<TableRow key={lock} className={classNames(index % 2 !== 0 && 'wcpos:bg-gray-50')}>
								<TableCell>
									<strong>{label}</strong>
									{locked && (
										<div className="wcpos:text-xs wcpos:text-gray-500">
											{t('checkout.till_locked')}
										</div>
									)}
								</TableCell>
								<TableCell>{setting}</TableCell>
								<TableCell className="wcpos:whitespace-nowrap wcpos:text-center">
									<Toggle
										className="wcpos:justify-center"
										aria-label={t('checkout.till_cashiers_can_change_row', { setting: label })}
										checked={!locked}
										onChange={(checked: boolean) => mutate({ till_locks: { [lock]: !checked } })}
									/>
								</TableCell>
							</TableRow>
						);
					})}
				</TableBody>
			</Table>
			{/* Store-only: a cashier never changes these, so they have no Cashiers can change switch. */}
			<div className="wcpos:mt-4 wcpos:flex wcpos:flex-col wcpos:gap-4">
				<div>
					<label
						htmlFor={lockAfterId}
						className="wcpos:block wcpos:mb-1 wcpos:text-sm wcpos:font-medium wcpos:text-gray-900"
					>
						{t('checkout.till_lock_after')}
					</label>
					<div className="wcpos:w-56">
						<Select
							id={lockAfterId}
							value={data?.till_lock_after ?? 'never'}
							options={LOCK_AFTER_VALUES.map((value) => ({
								value,
								label: t(`checkout.till_lock_after_${value}`),
							}))}
							onChange={({ value }) => mutate({ till_lock_after: String(value) })}
						/>
					</div>
				</div>
			</div>
		</>
	);
}

export default TillSettings;
