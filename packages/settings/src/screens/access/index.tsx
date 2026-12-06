import * as React from 'react';

import classNames from 'classnames';
import { map, get } from 'lodash';

import {
	Table,
	TableBody,
	TableCell,
	TableHead,
	TableHeader,
	TableHeaderRow,
	TableRow,
} from '@wcpos/ui';

import {
	buildRowPayload,
	isRestricted,
	readAccessTable,
	resolveRows,
	type CapabilityGroups,
	type RowMember,
} from './rows';
import Notice from '../../components/notice';
import { Button, Checkbox, Modal } from '../../components/ui';
import useSettingsApi from '../../hooks/use-settings-api';
import { t, Trans } from '../../translations';

const GROUP_LABELS: Record<string, string> = {
	wcpos: 'WCPOS',
	wc: 'WooCommerce',
	wp: 'WordPress',
};

interface AccessRole {
	name?: string;
	capabilities: CapabilityGroups;
	defaults: CapabilityGroups;
}

function isAtDefaults({ capabilities, defaults }: AccessRole) {
	return Object.entries(defaults ?? {}).every(([group, caps]) =>
		Object.entries(caps).every(([name, granted]) => capabilities[group]?.[name] === granted)
	);
}

const changedDotClass =
	'wcpos:inline-block wcpos:size-2 wcpos:rounded-full wcpos:bg-amber-500 wcpos:ml-2';

function Access() {
	const { data, mutate } = useSettingsApi('access');
	const [selected, setSelected] = React.useState('administrator');
	const [advancedOpen, setAdvancedOpen] = React.useState(false);
	const [restoreOpen, setRestoreOpen] = React.useState(false);
	const [onlyRestrictions, setOnlyRestrictions] = React.useState(false);
	const role = get(data, [selected]) as AccessRole | undefined;
	const defaults = role?.defaults;
	const atDefaults = role ? isAtDefaults(role) : true;
	const removeOnly =
		defaults && !Object.values(defaults).some((caps) => Object.values(caps).some(Boolean));
	const capabilities = get(data, [selected, 'capabilities'], null) as CapabilityGroups | null;

	const table = readAccessTable();
	const rows = React.useMemo(
		() => (capabilities ? resolveRows(table, capabilities, defaults, selected) : []),
		[table, capabilities, defaults, selected]
	);
	const count = rows.filter(isRestricted).length;

	const changes: Record<'grant' | 'remove', string[]> = {
		grant: [],
		remove: [],
	};
	const covered = new Set<string>();
	rows.forEach(({ row, members, allGranted, grantedCount }) => {
		if (!defaults || !members.every(({ group, name }) => defaults[group]?.[name] !== undefined))
			return;
		const nextCount = members.filter(({ group, name }) => defaults[group][name]).length;
		if (nextCount === members.length && !allGranted) {
			changes.grant.push(row.label);
		} else if (nextCount === 0 && grantedCount > 0) {
			changes.remove.push(row.label);
		} else return;
		members.forEach(({ name }) => covered.add(name));
	});
	const individual: Record<'grant' | 'remove', string[]> = {
		grant: [],
		remove: [],
	};
	Object.entries(defaults ?? {}).forEach(([group, caps]) => {
		Object.entries(caps).forEach(([name, granted]) => {
			if (covered.has(name) || capabilities?.[group]?.[name] === granted) return;
			individual[granted ? 'grant' : 'remove'].push(name);
		});
	});

	/**
	 * Grant or revoke every capability behind a task in a single write, so the
	 * group never lands in a half-applied state.
	 */
	const toggleTaskGroup = React.useCallback(
		(members: RowMember[], granted: boolean) => {
			mutate({
				[selected]: {
					capabilities: buildRowPayload(members, granted),
				},
			});
		},
		[mutate, selected]
	);

	const documentationLink = (
		<a href="https://docs.wcpos.com/manage-store/staff-permissions" target="_blank" rel="noreferrer" />
	);

	return (
		<>
			<div className="wcpos:p-4">
				<Notice status="info" isDismissible={false}>
					<Trans i18nKey="access.default_roles_warning" components={{ strong: <strong /> }} />
					&nbsp;
					<Trans
						i18nKey="access.visit_documentation"
						components={{
							a: documentationLink,
							// Translations made before 2.0.1 still use <link>; drop once wcpos/translations has none.
							link: documentationLink,
						}}
					/>
				</Notice>
			</div>
			<div className="wcpos:sm:grid wcpos:sm:grid-cols-[12rem_1fr] wcpos:sm:gap-4 wcpos:p-4 wcpos:pt-0">
				<div className="">
					<ul className="wcpos:grid wcpos:grid-cols-2 wcpos:gap-1 wcpos:mb-4 wcpos:sm:block wcpos:sm:mb-0">
						{map(data, (role: AccessRole, id) => (
							<li
								key={id}
								data-testid={`access-role-${id}`}
								className={classNames(
									'wcpos:px-3 wcpos:py-2 wcpos:mb-0 wcpos:sm:p-4 wcpos:sm:mb-1 wcpos:rounded wcpos:font-medium wcpos:text-sm wcpos:hover:bg-gray-100 wcpos:cursor-pointer',
									id === selected &&
										'wcpos:bg-wp-admin-theme-color-lightest wcpos:hover:bg-wp-admin-theme-color-lightest'
								)}
								onClick={() => {
									setSelected(id);
								}}
							>
								{role.name}
								{!isAtDefaults(role) && (
									<span
										aria-hidden="true"
										title={t('access.defaults_changed')}
										className={changedDotClass}
									/>
								)}
							</li>
						))}
					</ul>
				</div>
				{capabilities && (
					<div>
						<div className="wcpos:flex wcpos:items-start wcpos:justify-between wcpos:gap-4 wcpos:mb-2">
							<div>
								<h2 className="wcpos:text-base wcpos:font-semibold">
									{role?.name
										? t('access.tasks_title_role', { role: role.name })
										: t('access.tasks_title')}
								</h2>
								<p className="wcpos:text-xs wcpos:text-gray-500">
									{!atDefaults && <span aria-hidden="true" className={changedDotClass} />}{' '}
									{t(atDefaults ? 'access.defaults_in_use' : 'access.defaults_changed')}
								</p>
							</div>
							<Button
								variant="secondary"
								data-testid="access-restore-defaults"
								disabled={atDefaults}
								onClick={() => setRestoreOpen(true)}
							>
								{t('access.restore_defaults')}
							</Button>
						</div>
						<p
							data-testid="access-promise"
							className="wcpos:mt-3 wcpos:text-sm wcpos:text-gray-600"
						>
							{t('access.promise')}
						</p>
						<div className="wcpos:mt-3 wcpos:mb-2 wcpos:flex wcpos:items-center wcpos:justify-between wcpos:gap-4">
							<Checkbox
								data-testid="access-filter-restrictions"
								label={t('access.show_only_restrictions')}
								checked={onlyRestrictions}
								onChange={(event) => setOnlyRestrictions(event.target.checked)}
							/>
							<span
								data-testid="access-restricted-count"
								className="wcpos:text-xs wcpos:text-gray-500"
							>
								{t('access.restricted_count', { count })}
							</span>
						</div>
						<Table data-testid="access-task-groups">
							<TableHeader>
								<TableHeaderRow>
									<TableHead colSpan={2}>
										{role?.name
											? t('access.table_heading', { role: role.name })
											: t('access.tasks_title')}
									</TableHead>
								</TableHeaderRow>
							</TableHeader>
							<TableBody>
								{table.groups.map(({ id, label }) => {
									const groupRows = rows.filter(({ row }) => row.group === id);
									const visible = onlyRestrictions ? groupRows.filter(isRestricted) : groupRows;
									if (!visible.length) return null;
									const total = groupRows.length;
									const on = groupRows.filter(({ allGranted }) => allGranted).length;
									const partly = groupRows.filter(
										({ partiallyGranted }) => partiallyGranted
									).length;
									const countKey = partly
										? 'access.group_some_on_partly'
										: on === total
											? 'access.group_all_on'
											: 'access.group_some_on';
									return (
										<React.Fragment key={id}>
											<tr
												data-testid={`access-group-${id}`}
												className="wcpos:border-t wcpos:border-gray-200"
											>
												<td colSpan={2} className="wcpos:px-3 wcpos:pt-3.5 wcpos:pb-1">
													<span className="wcpos:font-semibold wcpos:text-gray-900">{label}</span>
													<span
														data-testid={`access-group-count-${id}`}
														className="wcpos:ml-2 wcpos:text-xs wcpos:text-gray-500"
													>
														{onlyRestrictions
															? t('access.restricted_count', {
																	count: visible.length,
																})
															: t(countKey, { total, on, partly })}
													</span>
												</td>
											</tr>
											{visible.map(
												({
													row,
													members,
													allGranted,
													partiallyGranted,
													grantedCount,
													changed,
													locked,
												}) => {
													const inputId = `access-row-${row.id}-input`;
													const partial = {
														granted: grantedCount,
														total: members.length,
													};
													const lockedOn = locked && allGranted;
													const till = !lockedOn && row.tier === 'till';
													const note = lockedOn ? t('access.always_on_admin') : row.note;
													return (
														<TableRow key={row.id} data-testid={`access-row-${row.id}`}>
															<TableCell className="wcpos:w-8 wcpos:align-top">
																<Checkbox
																	id={inputId}
																	data-testid={`access-task-${row.id}`}
																	checked={allGranted}
																	indeterminate={partiallyGranted}
																	disabled={lockedOn}
																	onChange={() => toggleTaskGroup(members, !allGranted)}
																/>
															</TableCell>
															<TableCell className="wcpos:align-top">
																<div className="wcpos:flex wcpos:items-center wcpos:gap-2">
																	<label
																		htmlFor={inputId}
																		className="wcpos:text-sm wcpos:text-gray-700"
																	>
																		{row.label}
																	</label>
																	{changed && (
																		<span
																			aria-hidden="true"
																			title={t('access.defaults_changed')}
																			className={changedDotClass}
																			data-testid={`access-row-changed-${row.id}`}
																		/>
																	)}
																	{partiallyGranted && (
																		<>
																			<span
																				className="wcpos:bg-amber-50 wcpos:text-amber-800 wcpos:border wcpos:border-amber-200 wcpos:rounded-full wcpos:px-2 wcpos:text-xs wcpos:font-semibold"
																				title={t('access.task_partial_tooltip', partial)}
																			>
																				{t('access.task_partial_count', partial)}
																			</span>
																			<Button variant="text" onClick={() => setAdvancedOpen(true)}>
																				{t('access.task_review')}
																			</Button>
																		</>
																	)}
																</div>
																{till ? (
																	<p
																		className="wcpos:text-xs"
																		data-testid={`access-row-line-${row.id}`}
																	>
																		<span className="wcpos:font-medium wcpos:text-gray-900">
																			{t('access.till_lead')}
																		</span>{' '}
																		{row.note && (
																			<span className="wcpos:text-gray-500">{row.note} </span>
																		)}
																		<a
																			href="https://docs.wcpos.com/manage-store/staff-permissions/enforced-or-hidden"
																			target="_blank"
																			rel="noreferrer"
																			className="wcpos:whitespace-nowrap wcpos:text-wp-admin-theme-color wcpos:hover:underline"
																		>
																			{t('access.learn_more')}
																		</a>
																	</p>
																) : (
																	note && (
																		<p
																			className="wcpos:text-xs wcpos:text-gray-500"
																			data-testid={`access-row-line-${row.id}`}
																		>
																			{note}
																		</p>
																	)
																)}
															</TableCell>
														</TableRow>
													);
												}
											)}
										</React.Fragment>
									);
								})}
								{onlyRestrictions && !count && (
									<tr>
										<td
											colSpan={2}
											className="wcpos:px-3 wcpos:py-2 wcpos:text-sm wcpos:text-gray-500"
											data-testid="access-no-restrictions"
										>
											{t('access.no_restrictions')}
										</td>
									</tr>
								)}
							</TableBody>
						</Table>

						<Modal
							open={restoreOpen}
							onClose={setRestoreOpen}
							title={t(removeOnly ? 'access.remove_title' : 'access.restore_title', {
								role: role?.name,
							})}
							description={t(removeOnly ? 'access.remove_body' : 'access.restore_body', {
								role: role?.name,
							})}
						>
							<strong>{t('access.restore_changes')}</strong>
							{(['grant', 'remove'] as const).map(
								(action) =>
									changes[action].length > 0 && (
										<p key={action} className="wcpos:my-2 wcpos:text-sm">
											<span
												className={classNames(
													'wcpos:text-xs wcpos:uppercase wcpos:font-semibold wcpos:mr-2',
													{
														'wcpos:text-green-700': action === 'grant',
														'wcpos:text-red-700': action === 'remove',
													}
												)}
											>
												{t(`access.change_${action}`)}
											</span>
											{changes[action].join(', ')}
										</p>
									)
							)}
							{(['grant', 'remove'] as const).map(
								(action) =>
									individual[action].length > 0 && (
										<p
											key={`individual-${action}`}
											className="wcpos:my-2 wcpos:text-sm"
											data-testid={`access-restore-individual-${action}`}
										>
											<span
												className={classNames(
													'wcpos:text-xs wcpos:uppercase wcpos:font-semibold wcpos:mr-2',
													action === 'grant' ? 'wcpos:text-green-700' : 'wcpos:text-red-700'
												)}
											>
												{t(`access.change_${action}`)}
											</span>
											{t('access.restore_individual')} <code>{individual[action].join(', ')}</code>
										</p>
									)
							)}
							<div className="wcpos:flex wcpos:justify-end wcpos:gap-2 wcpos:mt-4">
								<Button onClick={() => setRestoreOpen(false)}>{t('common.cancel')}</Button>
								<Button
									variant="primary"
									data-testid="access-restore-confirm"
									onClick={() => {
										mutate({ [selected]: { capabilities: defaults } });
										setRestoreOpen(false);
									}}
								>
									{t('access.restore_defaults')}
								</Button>
							</div>
						</Modal>

						<details
							open={advancedOpen}
							data-testid="access-advanced"
							className="wcpos:mt-4 wcpos:border wcpos:border-gray-200 wcpos:rounded"
						>
							<summary
								data-testid="access-advanced-summary"
								className={classNames(
									'wcpos:px-3 wcpos:py-2 wcpos:text-sm wcpos:cursor-pointer wcpos:list-none',
									'wcpos:flex wcpos:justify-between wcpos:items-center',
									'wcpos:hover:bg-gray-50'
								)}
								onClick={(event) => {
									// Drive the disclosure from React so the raw capabilities are
									// only mounted while the section is open.
									event.preventDefault();
									setAdvancedOpen((open) => !open);
								}}
							>
								<span>
									<strong>{t('access.advanced_title')}</strong>{' '}
									<span className="wcpos:text-xs wcpos:text-gray-500">
										{t('access.advanced_subtitle')}
									</span>
								</span>
							</summary>
							{advancedOpen && (
								<div className="wcpos:border-t wcpos:border-gray-200 wcpos:px-3 wcpos:py-3">
									<p className="wcpos:text-xs wcpos:text-gray-500 wcpos:mb-3">
										{t('access.advanced_intro')}
									</p>
									{map(capabilities, (caps, group) => (
										<div key={group} className="wcpos:mb-3 wcpos:last:mb-0">
											<h3
												className="wcpos:text-sm wcpos:font-medium"
												data-testid={`access-capability-group-${group}`}
											>
												{GROUP_LABELS[group] || group}
											</h3>
											<div>
												{map(caps, (checked, label) => {
													const disabled =
														(selected === 'administrator' && label === 'read') ||
														(checked &&
															rows.some(
																({ locked, row }) => locked && row.capabilities.includes(label)
															));
													return (
														<Checkbox
															key={label}
															label={label}
															checked={checked}
															disabled={disabled}
															onChange={(e) => {
																mutate({
																	[selected]: {
																		capabilities: {
																			[group]: {
																				[label]: e.target.checked,
																			},
																		},
																	},
																});
															}}
														/>
													);
												})}
											</div>
										</div>
									))}
								</div>
							)}
						</details>
					</div>
				)}
			</div>
		</>
	);
}

export default Access;
