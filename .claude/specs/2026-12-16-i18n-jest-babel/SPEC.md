# Codex job spec: packages/i18n Jest loads one Babel major

## Goal

`pnpm --filter @wcpos/i18n run test` fails on a fresh install of `next`, with:

```
packages/i18n/src/index.ts: You gave us a visitor for the node type StructDeclaration but it's not a valid type in @babel/...
Tests: 0 total
```

### Cause, observed in this worktree

- `packages/i18n/package.json` declares Babel 8: `@babel/core ^8.0.0`, the presets `^8.0.0`, and `babel-jest ^30.3.0`.
- `packages/i18n/node_modules/babel-jest` links to `babel-jest@30.5.2_@babel+core@8.1.8`.
- `packages/i18n/jest.config.js` names the transform as the bare string `'babel-jest'`. Jest resolves that from `jest-config`, whose own `babel-jest` is `babel-jest@30.5.2_@babel+core@7.29.20`.
- So `@babel/core` 7.29.20 runs the transform. It loads the Babel 8 presets from `babel.config.js`, and the 8.1.8 block-scoping plugin, published on 15 Dec, visits a node type core 7 does not know.

### Fix

Make Jest use the package's own `babel-jest`, which brings the package's own Babel 8 `@babel/core`. In `packages/i18n/jest.config.js`, change the transform value from `'babel-jest'` to `require.resolve('babel-jest')`. Add one short comment on why: the bare name resolves to jest-config's own babel-jest, which loads Babel 7.

This is dev tooling only: nothing in the shipped plugin or its build output changes. Do not introduce a lockfile, a pnpm override, or any version change.

## In scope (the only file you may edit)

- `packages/i18n/jest.config.js`

## Out of scope

Everything else, including:

- every `package.json`;
- `pnpm-workspace.yaml`, `.npmrc` and `babel.config.js`;
- any lockfile;
- all source and test files.

## Acceptance commands (run from the worktree root; all must pass)

1. Prove the failure before you edit. This run must show `StructDeclaration` and `Tests: 0 total`:
   `~/.claude/bin/test-slot-run --wait 500 pnpm --filter @wcpos/i18n run test`
2. After the edit, the same command passes, with a non-zero `Tests:` count and no failures.
3. `git diff --name-only` prints only `packages/i18n/jest.config.js`.

## Budget

At most 6 changed lines.

## Stop rule

Stop and report in either case:

- the `require.resolve` change does not make the tests pass;
- the tests then fail for another reason, such as a Babel 8 preset error under core 8.

Do not try overrides or version pins instead. Do not commit, push or open a PR.
