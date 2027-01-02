# Verify the existing prepared update database (no activation)

Application: `bbfdacb4a1bdf2d81daa3d50bcdd23235781ec36`.
Prepared directory: `/home/sulb-release-staging/update-c2dfd9e4c50af86a`.
Preparation tool: `b51d2901893d6c5525b86d35398607484c89e196`.

Run `bash ops/sulb-update/verify-database.sh PREPARED_DIRECTORY EXACT_TOOL_SHA`
from a clean, exact official GitHub checkout at `/home/sulb-release` as root.
This entry cannot activate applications or migrate production. It never invokes
`ops/sulb-commercial --qualify`, Composer, npm, asset archives, maintenance, fences
or service commands. Existing reviewed crypto/native isolation/schema libraries
are reused; their older commercial pipeline is not run.

1. Verify the saved receipt, exact two migration hashes, Backend scope, Next build,
   lockfiles, current environment hashes and unchanged old live Backend scope.
   Recompute the protected staged vendor tree and installed lock versions. The
   original b51 receipt vendor hash was accidentally the last previous-file hash;
   retain that original receipt and bind the actual tree separately. Future prepare
   receipts use the corrected variable. Do not rebuild this prepared release.
2. Check native Percona identity, the previously reviewed mount/socket mapping,
   available memory and owned cgroup enforcement before snapshot capture.
3. Persist one private backup reference in the existing prepared directory.
   Capture all InnoDB tables in a consistent read-only encrypted stream with bounded
   page/rate/query/wall-time, host pressure and disk reserve guards. Preserve trigger
   DDL encrypted separately. Reject routines/events/unreviewed table types. Keys
   remain private outside applications and separate from the snapshot. Authenticate
   every archive before restoring. Never expose data, credentials or key material.
4. Restore into a new owned Percona instance in private mount/network/PID namespaces
   with resource limits, masked production sockets/data/app directories, and no
   production connection. Apply exactly 000028/000029 to the clone, preserve old
   column row digests, exact additive schema/FKs/indexes, zero FK orphans and balanced
   journals. Boot old code in a fresh process against the resulting clone, read-only
   and before any new feature meanings. This is compatibility testing, not a replay
   of completed historical financial/Backfill/LOT=GL suites.
5. Stop only the owned test server, remove only its owned cgroup, prove host identities
   unchanged, and publish private proof bound to application/preparation/verification
   commits, prepared receipt, compiled artifact, migrations and snapshot hashes.

A repeat command authenticates and reuses this same completed backup and proof.
A partial snapshot is preserved and blocks automatic recapture. New code/tool or
build drift blocks; no timestamps, original receipts or old backups are overwritten.
The backup directory is `sulb-release-backup.<nonce>` outside application roots.
No application attachments or settings are altered or copied by this DB-only step.

## Activation plan, pending separate owner approval

Keep production running during this rehearsal. PASS qualifies this captured snapshot
and existing build for review; it is never production GO. Live data may change after
capture. Within the subsequently approved short window: drain writers/workers and
sessions; preserve current environment/storage/attachments; verify source identity,
schema, original rows against this snapshot, exact migrations not yet applied and
all artifact bindings **before DDL**. If rows drift, stop for an explicitly reviewed
current-backup decision rather than silently reusing stale data or taking multiple
snapshots now. Execute just the two pinned migration files once, then switch both
prepared applications while retaining old code. Check API/Frontend HTTP, deployed
code/OPcache, integrity and compatibility before approved fence/maintenance release.
No shared FPM/MySQL/Cron restart. Never restore an older database automatically.

Before DDL, failure leaves the old applications live. After additive DDL, code-only
rollback is allowed only if the tested old baseline still matches and no new feature
meanings have been written (commercialNoNewMeanings plus integrity). Preserve the
new schema; do not call down/reset/rollback. Otherwise retain isolation and forward
fix. A partial DDL state is fail-closed and never replayed automatically.

Native restore PASS must come from VPS execution. Local tests/CI are not evidence
of restoring the user's actual snapshot. No final production activation is included.

## Read a stopped restore without repeating qualification

`python3 ops/sulb-update/diagnose-restore.py PREPARED_DIRECTORY RESTORE_DIRECTORY`
reads only the existing private receipt, backup reference, metadata, result JSON and
bounded log tail. It exposes whitelisted reason/stage/SQLSTATE/driver code fields,
never raw exceptions, SQL, environment, keys, customer rows or snapshot contents.
It authenticates the existing encrypted stream and schema-object cipher using the
original key, without a database connection, archive capture or native server.
Snapshot authentication is not a claim that production has not changed since capture.

In c74fe60 the stage remained AUTHENTICATED_PRIVATE_RESTORE during old-code boot.
Also, when restore.php wrote a BLOCKED result, orchestration still ran old-code boot,
which could obscure the first failure with OWNED_COMMAND_FAILED. The corrected
prepared-update path stops on that BLOCKED result and preserves its reason; old-code
boot has its own PREVIOUS_CODE_READ_COMPATIBILITY stage. New restore/boot failures
include safe phase, source basename/line, SQLSTATE and driver code without SQL text.
These are proven diagnostic defects; they are not evidence of the underlying
production snapshot failure. Do not claim its original cause until stopped evidence
has been read. This diagnostic command does not retry or qualify the failed restore.
Keep the original backup and original capture-tool binding unchanged. A future tool
revision must explicitly bind its new rehearsal proof to that original snapshot,
not rewrite metadata or invoke capture again to obtain a new tool hash.

## Resume the authenticated c74 snapshot without capturing or rebuilding

`bash ops/sulb-update/verify-database.sh PREPARED_DIRECTORY EXACT_NEW_TOOL_SHA --resume-existing`
requires the original backup reference, preparation receipt/build/lock/vendor bindings,
source identity/schema review and captured archive
`4da003bd9887d28844c2b34c19214fdb2146f64f429c5baea4c1fa932854376f`,
captured by `c74fe60c29804173925ee05810395a427e1e49b2`. Missing or changed evidence
blocks. This branch cannot call capture.php, create a backup directory, npm or Composer.
Original metadata/timestamps/signatures remain unchanged. A new private isolated
restore directory and rehearsal proof qualified by verification-tool SHA preserve
prior failed attempts; these are test evidence, not additional database snapshots.

The old mismatch compared serialized SHOW CREATE output and column metadata arrays
against a hash, without explaining differences. The new comparator first authenticates
the original archive and reconstructs its original inventory hash exactly. It then
compares all table definitions, column order/type/default/nullability/comments,
index definitions, FK definitions, checks, options and column metadata. Only table
map/metadata-key order, SQL whitespace outside quoted values/comments, independent
index/constraint declaration order and table next AUTO_INCREMENT values may normalize.
Column AUTO_INCREMENT, column order, index field order, quoted string whitespace,
collation and every unrecognized definition/option remain significant. No original
fingerprint is rewritten. Missing/extra/changed objects block; comparison evidence
exports counts/categories and hashes, never customer data or DDL. It distinguishes
original hash equality from canonical full-definition equality. The particular VPS
representation category is established by its new schema_comparison result, not
inferred from a synthetic regression test.

PRIVATE_EVIDENCE_REQUIRED from old-boot was secondary in the reported attempt:
commercial-old-boot-context.json is created only after schema comparison, migrations
and integrity succeed. The old orchestration attempted old-boot after failed restore;
the previous diagnostic fix now stops earlier and retains the original reason.
Any independent private-context failure after a successful restore still blocks.

Successful output includes isolated_restore, migration_000028_rehearsal,
migration_000029_rehearsal and database_qualification PASS, while production_activation
remains NOT_AUTHORIZED. Actual VPS results are mandatory before owner approval.
The activation/forward-fix plan above still applies: qualify this snapshot/build now,
then request final approval once, acquire the short live window, reject live drift,
apply exactly two migrations and activate both apps with code-only rollback eligibility
checks and readiness before reopening. This command performs none of those live changes.

## Column-only mismatch reproduced and fixed

The actual MySQL 8.4 DDL replay regression reproduced the reported pattern locally:
110 source/restored tables, 99 column-definition mismatches and zero index/FK/check/
option/column-metadata differences. Source example (synthetic fixture only):
`varchar(100) COLLATE utf8mb4_general_ci NOT NULL` becomes
`varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL` after CREATE.
MySQL makes the implied character-set declaration explicit. The old comparator
incorrectly treated these token lists as different definitions.

The fix adds the implied CHARACTER SET token only when an explicit column COLLATE
is present and its exact character set is confirmed from the owned server's
information_schema.COLLATIONS. It does not guess a charset prefix, strip COLLATE,
remove explicit CHARSET, or normalize type/length/precision/null/default/generated
properties. An explicit conflicting charset, changed collation, unknown mapping or
any other definition difference still blocks. No archive hash/DDL/data is edited.

Column diagnostics report property names, affected-column counts and at most five
opaque column references plus definition hashes. No identifiers, row data, default
values, comments, credentials or raw DDL are exported. TYPE_LENGTH_PRECISION,
CHARACTER_SET, COLLATION, NULLABILITY, DEFAULT, GENERATED and other attributes are
classified independently when mismatches remain. The MySQL regression first proves
the old mismatch, then requires full schema match with this narrow normalization,
and finally alters one synthetic varchar length and requires rejection. This is not
an assertion that the VPS test passed: the unchanged --resume-existing command must
prove its schema/rows and two migrations against the existing authenticated snapshot.
