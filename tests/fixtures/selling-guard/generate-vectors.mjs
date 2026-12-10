/**
 * Generates compute-line-item-vectors.json: the ex-tax subtotal and total the WCPOS app
 * writes for one product line, computed by the app's own exported caller
 * `calculateCartLine` (packages/order-math/src/cart-line.ts → computeLineItem) at
 * wcpos/monorepo 2eab27d5. Selling_Guard's port of that maths must match every vector
 * (Test_Selling_Guard_Two_Phase::test_port_matches_app_vectors).
 *
 * Grid: incl/excl × dp 0, 2, 3, 4 × quantities 1, 3, 7, -1, -3, -7, 0.125, 0.015, 0.001, 1.005,
 * -0.125, -0.015, -2.5 (return lines and decimal quantities) × prices 9.99, 1.00, 13.90, 0.01,
 * 9.70, 2.48, 26.12, 8.85, 19.40, 1.0049 × every rate set, plus a tax-none and an exempt case.
 *
 * Steps (no monorepo checkout is modified; it is read with git archive only):
 *   1. git -C <monorepo> archive 2eab27d5 packages/order-math packages/utils | tar -x -C <src>
 *   2. mkdir <deps> && cd <deps> && npm init -y && npm install esbuild lodash
 *   3. node tests/fixtures/selling-guard/generate-vectors.mjs <src> <deps> <out.json>
 *
 * `@wcpos/sync-core` is aliased to a stub exporting only POS_META_KEYS (the only symbol
 * cart-line.ts and internal/lines/pos-data.ts import from it; values copied from
 * packages/sync-core/src/pos-carrier/carrier.ts at the same sha).
 */
import { createRequire } from 'node:module';
import { mkdirSync, writeFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

const SHA = '2eab27d5';
const [srcArg, depsArg, outArg] = process.argv.slice(2);
if (!srcArg || !depsArg || !outArg) {
	console.error('usage: node generate-vectors.mjs <archive-src> <deps-dir> <out.json>');
	process.exit(2);
}
const src = resolve(srcArg);
const deps = resolve(depsArg);
const require = createRequire(join(deps, 'package.json'));
const esbuild = require('esbuild');

const SYNC_CORE_STUB = `export const POS_META_KEYS = Object.freeze({
	paymentMethod: '_wcpos_payment_method',
	saleDay: '_wcpos_sale_day',
	saleDayRequest: '_wcpos_sale_day_request',
	user: '_pos_user',
	store: '_pos_store',
	register: '_wcpos_register',
	session: '_wcpos_session',
	reducedStock: '_reduced_stock',
	till: '_wcpos_till',
	taxBasedOn: '_woocommerce_pos_tax_based_on',
	vatExempt: 'is_vat_exempt',
	lineUuid: '_woocommerce_pos_uuid',
	posData: '_woocommerce_pos_data',
});`;

const orderMath = join(src, 'packages/order-math/src');
const buildDir = join(deps, 'build');
mkdirSync(buildDir, { recursive: true });
const bundle = join(buildDir, 'cart-line.bundle.mjs');

await esbuild.build({
	stdin: {
		contents: `export { calculateCartLine } from ${JSON.stringify(join(orderMath, 'cart-line.ts'))};
export { createCartConfig } from ${JSON.stringify(join(orderMath, 'config.ts'))};`,
		resolveDir: orderMath,
		loader: 'ts',
	},
	bundle: true,
	format: 'esm',
	platform: 'node',
	outfile: bundle,
	nodePaths: [join(deps, 'node_modules')],
	logLevel: 'error',
	plugins: [
		{
			name: 'sync-core-stub',
			setup(build) {
				build.onResolve({ filter: /^@wcpos\/sync-core$/ }, () => ({ path: 'sync-core-stub', namespace: 'stub' }));
				build.onLoad({ filter: /.*/, namespace: 'stub' }, () => ({ contents: SYNC_CORE_STUB, loader: 'js' }));
			},
		},
	],
});

const { calculateCartLine, createCartConfig } = await import(pathToFileURL(bundle).href);

const RATE_SETS = {
	'0%': [{ id: 1, rate: '0.0000', compound: false, priority: 1 }],
	'7%': [{ id: 1, rate: '7.0000', compound: false, priority: 1 }],
	'19%': [{ id: 1, rate: '19.0000', compound: false, priority: 1 }],
	'20%': [{ id: 1, rate: '20.0000', compound: false, priority: 1 }],
	'5%+8% compound': [
		{ id: 1, rate: '5.0000', compound: false, priority: 1 },
		{ id: 2, rate: '8.0000', compound: true, priority: 2 },
	],
};

function run({ incl, dp, quantity, price, rateSet, taxStatus, exempt }) {
	const rates = RATE_SETS[rateSet].map((r) => ({ ...r, order: 0, class: 'standard', shipping: true }));
	const config = createCartConfig({
		rates,
		allRates: rates,
		calcTaxes: true,
		vatExempt: exempt,
		pricesIncludeTax: incl,
		taxRoundAtSubtotal: false,
		dp,
		shippingTaxClass: '',
		taxClassSlugs: [''],
		calcDiscountsSequentially: false,
	});
	const line = {
		product_id: 1,
		quantity,
		tax_class: '',
		subtotal: '0',
		total: '0',
		meta_data: [
			{
				key: '_woocommerce_pos_data',
				value: JSON.stringify({ price, regular_price: price, tax_status: taxStatus }),
			},
		],
	};
	const { line: out } = calculateCartLine({ kind: 'line_item', line }, config);
	return {
		incl,
		dp,
		quantity,
		price,
		rate_set: rateSet,
		rates: RATE_SETS[rateSet],
		tax_status: taxStatus,
		exempt,
		subtotal: out.subtotal,
		total: out.total,
	};
}

const vectors = [];
for (const incl of [true, false]) {
	for (const dp of [0, 2, 3, 4]) {
		for (const quantity of [1, 3, 7, -1, -3, -7, 0.125, 0.015, 0.001, 1.005, -0.125, -0.015, -2.5]) {
			for (const price of ['9.99', '1.00', '13.90', '0.01', '9.70', '2.48', '26.12', '8.85', '19.40', '1.0049']) {
				for (const rateSet of Object.keys(RATE_SETS)) {
					vectors.push(run({ incl, dp, quantity, price, rateSet, taxStatus: 'taxable', exempt: false }));
				}
				vectors.push(run({ incl, dp, quantity, price, rateSet: '19%', taxStatus: 'none', exempt: false }));
				if (!incl) {
					vectors.push(run({ incl, dp, quantity, price, rateSet: '19%', taxStatus: 'taxable', exempt: true }));
				}
			}
		}
	}
}

writeFileSync(
	outArg,
	JSON.stringify(
		{
			source: `wcpos/monorepo@${SHA} packages/order-math/src/cart-line.ts calculateCartLine (computeLineItem)`,
			sha: SHA,
			generator:
				'node tests/fixtures/selling-guard/generate-vectors.mjs <git archive of packages/order-math + packages/utils> <dir with esbuild + lodash> tests/fixtures/selling-guard/compute-line-item-vectors.json',
			notes: [
				'The line path has no discount input: computeLineItem sets total = subtotal = price * quantity, so there are no discounted-line vectors. Coupon-discounted stored lines are covered by the PHP sequence tests.',
				'The adjust flag is not read by computeLineItem (only pos_data price, quantity, tax_class and tax_status are).',
				'Exempt vectors are exclusive-price only: the app sets vatExempt = !pricesIncludeTax && ... (cart-config-for-order.ts:73), so an inclusive exempt sale cannot occur in the app; computeLineItem would still take the tax out of an inclusive price, while the port uses no rates when exempt.',
				'Rates are passed with class "standard" (normalizeTaxClass of the empty class) and priority as WooCommerce tax_rate_priority.',
			],
			vectors,
		},
		null,
		'\t'
	) + '\n'
);
console.log(`${vectors.length} vectors written to ${outArg}`);
