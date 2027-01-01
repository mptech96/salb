# Commercial shipment release — production qualification

Application: `bbfdacb4a1bdf2d81daa3d50bcdd23235781ec36`.
Previous deployed application: `d66c9a8082408ca6b138b5cd793b2ac5a7767476`.
Scope: the exact two migrations below, all 28 changed Backend application/route files,
and the complete Frontend tree exported from the application commit. The reviewed hashes
and previous hashes are in `ops/sulb-commercial/release-plan.json`.

**Status: NOT authorized to execute on production.** Existing historical release.json GO
belongs to its recorded older deployment; it is not an approval of these migrations.
The new narrow entry requires an actual current isolated-restore qualification and a new
explicit owner approval binding both the application and deployment-tool commits.
Original signed Writer Signoff and financial-history evidence are not rewritten.

## Exact schema impact

| Migration | Table | Additions |
| --- | --- | --- |
| 000028 | company_settings | shipment_pricing_mode VARCHAR(20) NULL |
| 000028 | shipment_items | preliminary_price_state VARCHAR(12) NOT NULL DEFAULT LEGACY; preliminary_price_snapshot JSON NULL |
| 000028 | shipment_costs | cost_bearer VARCHAR(20) DEFAULT COMPANY; billing_treatment VARCHAR(20) DEFAULT INTERNAL; billing_item_id BIGINT UNSIGNED NULL |
| 000028 | purchase_invoice_lines, sales_invoice_lines (each) | final_price_state VARCHAR(12) DEFAULT LEGACY; source_pricing_snapshot JSON NULL; shipment_cost_id BIGINT UNSIGNED NULL; billing_cost_snapshot JSON NULL |
| 000029 | shipment_costs | financial_treatment VARCHAR(20) DEFAULT COMPANY; payer_type/claim_party_type VARCHAR(20) NULL; payer_id/claim_party_id/claim_account_id/claim_journal_id/settlement_journal_id/billing_tax_code_id BIGINT UNSIGNED NULL; financial_policy_snapshot JSON NULL |

Total: 24 columns on five existing tables, seven foreign keys and seven implicit
nonunique BTREE supporting indexes. New FKs are billing_item_id → items.id,
invoice-line shipment_cost_id → shipment_costs.id (two), claim_account_id → accounts.id,
claim_journal_id/settlement_journal_id → journal_entries.id, billing_tax_code_id → tax_codes.id.
All are nullable and RESTRICT on delete. Payer/claim party polymorphic IDs have no new FK.
No table creation, deletion, truncation or historical UPDATE is in either up(). Existing
rows receive only the declared defaults/NULL. MySQL DDL is implicitly committed: a partial
migration must remain isolated and be repaired forward; never rerun blindly or invoke down().

## Actual tests completed locally

- Owned, disposable MySQL 8.4.8: CommercialDeploymentSchemaTest, **3 tests / 14 assertions PASS**.
  Exact two migration files ran through Laravel Migrator; previous migration history remained;
  original columns/rows, indexes, FKs and CHECK constraints were preserved. A partial-state retry
  and unrelated schema change were rejected. An injected failure while recording migration 029
  demonstrated committed additive DDL with only 028 recorded; retry was blocked, not rolled back.
- The same owned-DB suite executed synthetic claim approval, idempotent approval, full
  original-currency supplier netting and third-party payable service invoice through existing
  services. Journals balanced and FKs remained valid. New meanings prohibit old-code rollback.
- Orchestration: **8 tests PASS**, failure injection at every phase, code-only rollback refusal,
  failed rollback, finalization failure and emergency isolation. These are local injected tests,
  not evidence of a production rollout.
- Locked vendor copy: **9 tests PASS**, content preservation, lock/installed mismatch, writable
  source, wrong root owner, hardlinks, FD identity race and destination collision. Windows fixture
  normalizes only POSIX directory-mode/ctime representation; production checks remain strict Linux.
- Approval/readiness: **24 assertions PASS**, no database connection. Exact app/tool/time/migration
  scope, wrong entry, old eighteen-adapter modes and premature unlock are rejected.
- Existing code-only deployment tests **34 PASS**; isolated history-stage contracts **13 PASS**;
  native rehearsal contracts **19 PASS**. Existing account-fence **12 checks PASS** and write-fence **14 checks PASS** (no SQL). No historical Backfill/LOT=GL rerun.
- Prior app acceptance is reused from `shipment-flexible-commercial-cycle.md`: Frontend 295 tests,
  lint/TypeScript/build and interactive RTL/mobile acceptance; prior Backend financial/permission
  integration runs. They were not rerun as deployment-tool tests.

## Pending real production-clone evidence

No successful live production-schema inspection, fresh encrypted production backup, native
clone restore or old-code boot on that clone has been collected by this tool yet. Local
MySQL fixtures are not a production copy. Consequently **qualification and GO remain BLOCKED**.
Hostinger console opened, but reliable command entry was unavailable; direct SSH strict host-key
verification also refused an unknown host key. Do not disable host-key checking to work around it.

Read-only inspection records actual schema/identity privately and rejects partial migration,
external FKs, non-InnoDB objects or unbalanced/orphaned existing records. Qualification then takes
a consistent encrypted current snapshot outside the apps; it never changes production rows,
accounts, services or schema. A root-0600 key is retained separately under sulb-history-keys.
Environment, storage and application assets are captured in authenticated encrypted archives.
Only counts/hashes/status are public; no subscriber rows, tokens or credentials enter Git.

The native restore uses the existing reviewed mount/network/PID isolation and owned Percona,
with host data/sockets masked, resource limits, before/after host identity checks and owned-server
shutdown. It verifies source schema and row proofs before migrating the clone. Trigger DDL is
separately authenticated; DEFINER/schema relocation happens only inside the offline clone.
Stored routines/events currently block qualification rather than being silently omitted.
No Composer runs: existing locked vendor is validated and copied read-only; unsafe source
ownership/modes/links or package mismatch stop qualification without chmod on production.

A fresh isolated rehearsal includes old d66 code boot in a separate child process before new
synthetic meanings are written, then the new financial smoke tests. This proves only the tested
legacy boot/read behavior; it is not blanket old-version business compatibility.

## Execution after final owner approval only

Entry: `bash ops/sulb-commercial/deploy.sh --execute TOOL_COMMIT` from the exact clean official
Git checkout, with `SULB_COMMERCIAL_OWNER_APPROVAL=APPLICATION_COMMIT:TOOL_COMMIT` explicitly set
after approval. Official origin accepts https://github.com/mptech96/salb with or without .git.
For qualification only use `bash ops/sulb-commercial/deploy.sh --qualify TOOL_COMMIT`; it stops
without production activation and without creating owner execution approval.

Order: qualify current source/clone → build Frontend separately with npm ci + existing env →
check complete Backend source/dependency compatibility → acquire existing account/session/process
fence and maintenance → fresh encrypted fenced backup + isolated restore → recheck actual full
schema and original rows → exact 000028 then 000029 → activate Backend and Frontend → file-cache
clears and timestamp-based site OPcache validation, no shared PHP-FPM reload → FPM nonce/file/class
bindings + Frontend HTTP + fenced JSON API + logs/service/data checks → formal readiness receipt →
final guarded maintenance/fence/account restoration → public API/Frontend HTTP200.

The qualification snapshot and the later fenced pre-DDL snapshot serve different purposes;
the latter must be fresh (one hour) at DDL. No old timestamps are edited. No old18 path, general
artisan migrate/fresh/reset/rollback, Composer, production DB restore or shared-service restart
is exposed. Process/permit expiry, source drift or unavailable checks fail closed.

## Failure and rollback policy

Before DDL: stop and retain any acquired isolation. Preserve the previous code and all evidence.
After any possible DDL: never automatically restore a DB or run a down migration. A code-only
rollback is permitted only after exact additive schema, original-row preservation, integrity and
absence of all new financial/pricing meanings are proven. Otherwise retain isolation and repair
forward. Both applications roll back together; env/storage/subscriber data are not replaced.

After new feature data exists, d66 cannot safely interpret claims/new pricing semantics and is
not an automatic rollback target. Finalization/public HTTP failures re-establish application
isolation immediately and request the same scoped reviewed account lock; failed recovery remains
BLOCKED. Never claim successful reopening from a partial receipt.

Full settlement in the original currency only remains enforced. Partial/cross-currency settlements
and unsupported capitalization stay explicit errors; the tool does not change business logic.

## Runtime bootstrap repair following attempt 73185ee1b2a241a8

Owner-reported attempt at tool 69e3041 created schema-private.json (1,944,184 bytes)
then returned COMMERCIAL_PRIVATE_RUNTIME_FAILURE with maintenance OFF/fence CLEAR.
Code inspection and an executable no-connection regression reproduce the deterministic
next failure: `Error: Call to undefined function releaseBackupPath()` at the first
unfenced commercialBackup call. runtime.php had never loaded release-backup.php, the
only definition's former home. The old catch suppressed the exception type/location.
This is a proven code defect and matches the reported boundary; the historical catch
retained no exception evidence, so no hidden historical exception is invented.

Repair: extract unchanged releaseBackupPath and releaseBackupSourceBytes guards into a
side-effect-free shared dependency required explicitly by both backup entry points.
No historical CLI/approval logic is imported into qualification. Account/Writer guards,
backup ownership/path/permission rules, app code and both migration hashes are unchanged.
Disk headroom now includes code/assets and is checked before creating the private key.

Qualification checkpoints distinguish context, DB identity/schema, private directory,
backup inventory/headroom/key, encrypted capture/verify, schema objects, each assets
capture/verify, isolated clone and proof publication. Failed work receives a new immutable
root-private sanitized failure record: exception class, source basename/line, safe policy
code, SQLSTATE/driver number only. No raw SQL, exception messages, stack arguments, keys,
environment or subscriber rows are recorded. Error reports include stage and evidence
directory rather than hiding every unexpected exception under one generic result.

New runtime regression: **7 tests PASS**, including original-code reproduction without a
DB connection, all backup dependencies, strict path rejection, redaction and stage checks.
Focused orchestration 8, vendor 9, approval 24 assertions, fence policy 12, application-fence
14, history-stage 13 and native-rehearsal 19 remain PASS. Prior accepted financial/UI results
are reused because application code is unchanged. New GitHub workflow tests the repair on
PHP 8.4 and 8.5; its actual run status must be checked, not inferred from local success.

No successful new production backup/clone proof is asserted by this repair. Prior attempt
files and dates remain untouched. The next VPS action is qualification only, using the
exact repaired tool commit. Production activation and migrations still need a separate
explicit final approval after actual qualification succeeds.

## Narrow asset-link qualification repair

Attempt b6637bc90cf24de5 reported RELEASE_EXTERNAL_BACKUP_SYMLINK_REQUIRES_REVIEW
at BACKUP_DISK_HEADROOM. That old predicate combined an unresolved/dangling link and
an actual external destination under the same reason and retained neither path. Its
result alone does not identify a concrete link; no live target/owner is invented here.

Commercial qualification now inventories assets before taking a DB snapshot. The root-only
private asset-scope record contains each source link, raw and canonical destination,
UID/GID/mode/inode/device and parent-chain facts. A refused link carries these facts into
the existing immutable sanitized failure file. File contents and env values are not logged.
The original failed attempt, timestamps, links and targets are never changed.

The only external allowance is the Backend Laravel storage alias: `storage` resolving to
a canonical directory named storage inside the same site's home, and `public/storage`
resolving exactly to that application's canonical storage/app/public. Root/site ownership,
trusted site groups, no world-writable path, no symlink in the resolved chain and no unexpected
mount are required. Frontend external links, unrelated Backend links, missing targets,
wrong owners, directory cycles, external hardlinks and special files remain blocked.
Nested symlinks are inspected without following them; destination roots are deduplicated.
An unresolved or nonmatching real production link still requires its actual evidence review.

External persistent storage contents are not silently omitted: encrypted tar receives the
explicit minimal roots relative to that site's home, with no --dereference. Link objects
remain links. Archive members now use documented SITE_HOME_RELATIVE_EXPLICIT_ROOTS layout;
the private scope is the location map. No production attachment is copied to a loose folder
or restored. Excluded runtime logs/cache do not force a live site into maintenance.
Scope identity is rechecked before capture and after verification. Both archive hashes and
the scope hash are bound into the existing qualification proof and reverified inside the
offline clone. Historical backup callers retain their old default tar behavior.

The new Linux-only fixture suite covers internal links, legitimate external Laravel storage
with encrypted round-trip of a synthetic attachment, unrelated/out-of-home destinations,
self and multi-directory cycles, missing paths, wrong ownership, writable parents, target
replacement, special files, log exclusion and Frontend external links. These fixtures use
no production database or actual customer files. Actual VPS identification/qualification
must still be obtained; CI fixture success is not a claim about the live link.
