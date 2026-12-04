/** Capability groups exactly as the settings API returns them. */
export type CapabilityGroups = Record<string, Record<string, boolean>>;

export interface AccessGroup {
	id: string;
	label: string;
}

export interface AccessRow {
	id: string;
	label: string;
	note: string | null;
	group: string;
	kind: string;
	tier: string;
	capabilities: string[];
	administrator_locked: boolean;
}

export interface AccessTable {
	groups: AccessGroup[];
	rows: AccessRow[];
}

/** A capability resolved against the API response. */
export interface RowMember {
	group: string;
	name: string;
}

export interface ResolvedRow {
	row: AccessRow;
	members: RowMember[];
	grantedCount: number;
	allGranted: boolean;
	partiallyGranted: boolean;
	changed: boolean;
	locked: boolean;
}

/** The boot table, or an empty one when the boot script has none. */
export function readAccessTable(): AccessTable {
	return window.wcpos?.settings?.access ?? { groups: [], rows: [] };
}

/** Map every capability name in the response to the API group it belongs to. */
export function buildCapabilityIndex(capabilities: CapabilityGroups): Record<string, string> {
	const index: Record<string, string> = {};

	Object.entries(capabilities || {}).forEach(([group, caps]) => {
		Object.keys(caps || {}).forEach((name) => {
			index[name] = group;
		});
	});

	return index;
}

/** Rows come from the registry, so no row is written into the screen. */
export function resolveRows(
	table: AccessTable,
	capabilities: CapabilityGroups,
	defaults: CapabilityGroups | undefined,
	roleId: string
): ResolvedRow[] {
	const index = buildCapabilityIndex(capabilities);
	return table.rows.flatMap((row) => {
		const members = row.capabilities
			.filter((name) => Object.prototype.hasOwnProperty.call(index, name))
			.map((name) => ({ group: index[name], name }));
		if (members.length === 0) return [];
		const grantedCount = members.filter(({ group, name }) => capabilities[group][name]).length;
		return [
			{
				row,
				members,
				grantedCount,
				allGranted: grantedCount === members.length,
				partiallyGranted: grantedCount > 0 && grantedCount < members.length,
				changed: members.some(
					({ group, name }) =>
						defaults?.[group]?.[name] !== undefined &&
						defaults[group][name] !== capabilities[group][name]
				),
				locked: roleId === 'administrator' && row.administrator_locked,
			},
		];
	});
}

export function isRestricted(row: ResolvedRow): boolean {
	return !row.allGranted;
}

/** Build the nested payload that grants or revokes every row member in a single write. */
export function buildRowPayload(members: RowMember[], granted: boolean): CapabilityGroups {
	return members.reduce<CapabilityGroups>((payload, { group, name }) => {
		if (!payload[group]) {
			payload[group] = {};
		}
		payload[group][name] = granted;

		return payload;
	}, {});
}
