# Sync write contract — CANONICAL HOME

This directory is the single canonical home of the sync write contract
(`schema.json` + `fixtures/*.json`), as of server-port increment 5
(2026-07-14). Contract changes land HERE first; the golden-route tests in
`tests/includes/Sync/` prove the live write surface against these fixtures.

## Files

- `schema.json` — JSON Schema for the push envelope and its responses.
- `fixtures/valid-envelopes.json` — envelopes the push lane accepts.
- `fixtures/invalid-envelopes.json` — envelopes the push lane refuses, with the expected error.
- `fixtures/responses.json` — push response bodies and the outcome a client reads from each.
- `fixtures/header-mirrors.json` — `Idempotency-Key` / `If-Match` headers against the envelope
  fields they mirror, and whether each pair is accepted.
- `fixtures/order-money-oracle.json` — one order's money as the app computes it (`pos`) and as
  this plugin serves it (`server6dp`; `server2dp` is the shape before woocommerce-pos#1466).
  `Test_Order_Money_Oracle.php` builds its scenario and asserts `server6dp`.

## The app's copy

These files are canonical. The app's copy in
`packages/sync-core/contracts/write-contract/` (wcpos/monorepo) is a fetched
mirror of this directory, pulled from a named commit here; edit the contract
here, never there.

History: the contract was authored in the replication lab
(`woo-rxdb-replication-lab/contracts/write-contract/`) and vendored here
during the port. That lab copy is now a frozen mirror (see its README for the
two recorded lab-source divergences fixed only in this implementation:
same-second overscan pagination; the replay-reuse guard) and is deleted when
the lab plugin retires.
