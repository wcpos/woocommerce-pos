# Codex job spec: range-checksum tests stop assuming one bucket

## Goal

`Test_Sync_Read_Controllers::test_range_checksum_bucket_excludes_online_only_products_and_variations`
fails whenever the ids it creates cross a multiple of 10000. On PR #3073, CI leg `[latest]` failed twice on the
same SHA with `Failed asserting that an array contains 19999.` (line 818). The test reads one bucket, worked out
from `$visible->get_id()`, but asserts on four records. The variation is created earlier, so its id can sit in the
previous bucket. Make the test check each record against the bucket that holds that record's own id. Apply the
same fix to the sibling `test_range_checksum_aggregate_matches_digest_lane_membership`. In that test the "hidden is
excluded" assertion passes without testing anything when `$hidden` is not in `$variable`'s bucket. Issue #3080.

## Stakes

Test-only. No production code changes.

## In scope (the only file you may edit)

- `tests/includes/Sync/Test_Sync_Read_Controllers.php`

## Out of scope (do not edit)

- Everything under `includes/`
- Every other test file

## Context

- `Changes_Controller::range_checksum()` caps `bucket_size` at 10000 (`int_param( …, 1, 10000 )`). With a
  `bucket` param it returns that bucket's records in `get_data()['changes']`, each with an `id`. Without one it
  returns one aggregate row per bucket, keyed by `bucket` with `record_count`.
- `$this->request( array $params )` builds the request (line 61). `$this->hide_from_pos( $product_ids,
  $variation_ids )` hides records (line 740).
- `( new Digest_Index() )->bucket_listing( 'products', array( 'start' => …, 'end' => … ) )` lists a bucket's
  digest rows, each with an `id`.
- The ids come from auto-increment, which keeps rising across rolled-back tests, so any boundary can fall between
  two records one test creates.

## Interfaces and constraints

1. Add one private helper near `hide_from_pos()`, with a docblock:
   `private function range_checksum_bucket_ids( int $id ): array`. It calls `range_checksum()` with
   `collection` `products`, `bucket_size` 10000 and `bucket` `intdiv( $id, 10000 )`, and returns
   `array_column( $response->get_data()['changes'], 'id' )` unchanged (no casting).
2. In `test_range_checksum_bucket_excludes_online_only_products_and_variations`, keep the Arrange setup (drop the
   `$bucket_size` and `$bucket` lines). Then assert each record against its own bucket:
   - `assertNotContains( $hidden_product->get_id(), $this->range_checksum_bucket_ids( $hidden_product->get_id() ) )`
   - `assertNotContains( $variation_ids[0], $this->range_checksum_bucket_ids( $variation_ids[0] ) )`
   - `assertContains( $visible->get_id(), $this->range_checksum_bucket_ids( $visible->get_id() ) )`
   - `assertContains( $variation_ids[1], $this->range_checksum_bucket_ids( $variation_ids[1] ) )`

   Fetch the ids once per record in Act, into named variables. Keep the Arrange / Act / Assert comments.
3. In `test_range_checksum_aggregate_matches_digest_lane_membership`, keep the Arrange setup and the aggregate
   request without `bucket`. Work out `$variable_bucket = intdiv( $variable->get_id(), 10000 )` and
   `$hidden_bucket = intdiv( $hidden->get_id(), 10000 )`. For each distinct bucket in
   `array_unique( array( $variable_bucket, $hidden_bucket ) )`, list the digest ids of that bucket. Assert:
   - `assertArrayHasKey( $variable_bucket, $aggregates )` (the variable parent is visible, so its bucket has a row);
   - `assertNotContains( $hidden->get_id(), <digest ids of $hidden_bucket, mapped to int> )`;
   - for each distinct bucket, `assertSame( count( <its digest ids> ), $aggregates[ $b ]['record_count'] ?? 0 )`.
4. Change no other test, and no assertion's meaning other than moving it to the record's own bucket.

## Do not

- Edit production code, change `bucket_size` limits, or touch auto-increment or the database schema
- Refactor or reformat code outside the two tests and the new helper
- Create plan, notes or scratch files
- Commit or push

## Pre-authorised actions

- Edit the in-scope file
- Run the acceptance commands below

## Budget

- Max non-test lines changed: 0
- Max total lines changed: 70

If you are about to exceed either, STOP and report why instead of continuing.
Run every acceptance command in the foreground and wait for its exit code.

## Acceptance criteria (runnable)

wp-env is already running for this worktree. Write the binary path out literally.

```sh
test-slot-run --wait 600 /Users/claude/.claude/jobs/0ee1b0b5/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Sync/Test_Sync_Read_Controllers.php
/Users/claude/.claude/jobs/0ee1b0b5/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpcs tests/includes/Sync/Test_Sync_Read_Controllers.php
```

The first must pass with the same test count as before your change. If `test-slot-run` exits 75 (no slot), say
so under ACCEPTANCE and stop; do not retry in a loop.

## Reviewer reruns (not for Codex)

- Boundary proof: temporarily raise the posts auto-increment so the variable product's children straddle a
  multiple of 10000 at the start of the first test. The old test must fail with "contains <x>9999"; the new one
  must pass. Revert the change afterwards.

## Environment

- Network: yes (Docker socket for wp-env)
- Writable outside the worktree: `~/.wp-env`
- wp-env running for this worktree, composer deps installed; do not start, stop or destroy it.

## Output expected

End with the report format from ~/.codex/AGENTS.md (STATUS / CHANGED / ACCEPTANCE / NOT DONE / QUESTIONS /
NOTES / BEHAVIOUR CHANGES).
