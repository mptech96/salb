# Code-only recovery of stopped shipment deployment

Application remains pinned to `d66c9a8082408ca6b138b5cd793b2ac5a7767476`. This repair changes only the deployment helper, its acceptance tests and this note. It does not modify Backend/Frontend application code or financial behavior.

## Confirmed cause and remaining live evidence

The original helper required `ShipmentService::save` to have seven parameters. The actual approved application has **six**, while `EnterpriseInvoiceService::shipmentLines` has eight. A real local PHP autoload/reflection test demonstrates that the original seven-parameter check rejects the approved code and the corrected probe accepts it. Deliberately wrong file digests and the original seven-parameter expectation remain rejected.

The old probe also reused the same filename while changing its program from inspection-only to binding verification. It is now a unique filename with a verified nonce, qualified timestamp/OPcache settings, exact expected SHA-256 for every Backend patch file, actual reflection source paths and individual binding checks. No OPcache reset/invalidation or shared FPM/Nginx restart is used. The actual maximum site cached timestamp is read instead of reporting zero.

The historical HTTP 502 cannot be attributed to a specific upstream cause from the supplied output. It happened during the unsuccessful recovery checks and was allowed to hide the first deployment failure. Both failures are now retained separately. The recovery reads a bounded tail of the original private log, captures sanitized category counts from existing domain-specific Nginx/PHP error logs when available, and never publishes log lines, credentials or response bodies. Missing logs are recorded as unavailable, not a PASS. Current 502 remains a blocking readiness failure.

## Explicit recovery admission

`python3 shipment-code-deploy.py /home/sulb-release d66c9a8082408ca6b138b5cd793b2ac5a7767476 --recover-stopped /home/mgye-api-sulb/sulb-shipment-code-79ea8685754f4643`

The recovery acquires the existing deployment lock and verifies the canonical private attempt, READINESS stage, application SHA, previous directory, original generated helper programs and original Backend source hashes. It proves the current maintenance payload belongs to that attempt using the original private cookie MAC; an expired historical cookie is used only for ownership evidence. A new cookie is obtained from Laravel itself without altering the original payload, expiry, cookie or evidence.

Every live Backend patch file is classified as the approved target or an accepted previous file. Unknown bytes, unsafe links/parents or a noncoherent previous code set block before patching. The preserved Backend environment must still match. Per-file states and hashes are stored in new private recovery evidence; no claim that the failed rollback restored all files is made in advance.

The helper searches only the known live, previous, failed and candidate Frontend locations. It verifies Git source identities, a real build ID, compiled action/FX/invoice labels, production API URL and matching environment file sets/bytes. It reuses the already built approved artifact: no npm install/build, Composer or migration operation is performed on this recovery path. The old attempt and original code backups remain unchanged. New recovery evidence/copies use a separately named sibling recovery directory so the private FPM probe remains reachable without changing the old directory's permissions.

## Activation and fallback

The existing maintenance stays active. The helper saves the pre-recovery state and a coherent previous application fallback, copies the approved Frontend artifact into a separate candidate, and checks Backend compatibility with the live database in a read-only transaction. It then patches only the twelve approved Backend files, waits for the qualified timestamp cache interval, activates the matching Frontend and starts only `sulb-frontend.service`.

All code hashes, FPM binding checks, schema/migration-history comparison, private-bypass API checks, public Frontend HTTP and new runtime-error checks precede releasing maintenance. The final public HTTP checks follow release. If target readiness fails, the coherent preserved Backend and Frontend code are restored without restoring the database. Old code is checked without imposing the new application's method requirements. Failed fallback retains maintenance. The original readiness error and fallback error are both reported.

There are no SQL mutations, migrations, Composer operations, customer test requests, shared-service operations or old database restore commands in this path. The existing `sulbprod` identity is required. No backup or historical financial test is repeated.

## Acceptance and production limits

27 focused local tests pass: original rollout order/failure tests; stopped mixed-state classification; unknown file, changed source/stage/cookie and incoherent backup rejection; preserved original evidence; artifact reuse and environment retention; maintenance retention on failed fallback; original error preservation; HTTP 502 classification; unique probes and nonce/file bindings; private ownership/mode/link checks; live cookie renewal; actual PHP signature/hash checks and syntax checks for all three embedded PHP programs. Filesystem/control tests use temporary synthetic fixtures and mocks for POSIX metadata on Windows. The real PHP test executes local Composer autoload/reflection without Laravel database access; it is not a live PHP-FPM rehearsal.

No VPS command or production cutover was executed while preparing this repair. Actual live Backend/Frontend states and upstream readiness are determined by the single recovery command; PASS is printed only after all checks succeed. A blocked command preserves the original attempt plus the new private diagnostics and must not be replaced by a manual maintenance-file deletion.

## Permission-only admission correction

A subsequent run stopped at `WRITABLE_FILE:ShipmentMutationPolicy.php` before admission. In the original call order this name is first checked at `/home/mgye-api-sulb/sulb-shipment-code-79ea8685754f4643/source/backend/app/Services/ShipmentMutationPolicy.php`. This identifies the code location; it is not a claim that the actual VPS uid/gid/mode/hash was read locally. The single recovery command reports those actual values and records the complete review under `backend-permission-review-private.json`.

The corrected admission reviews all twelve allowlisted PHP files at all three locations: original exported source, original previous-code backup and live Backend (36 slots including an allowed absent new class). Ownership, regular single-link identity, canonical non-symlink parents, ordinary read/write modes and exact approved/base Git hashes are compulsory. A complete batch is inspected and its coherent fallback proven before any chmod or copy. Unknown bytes, owners, special/executable modes, links or a changed file stop the batch. Source/backup artifacts and the failed `sulb-shipment-recovery-4a31f3df99c64bf3` directory are not edited.

Original source/backup files are read into exclusive root-private protected copies and verified again through the unchanged `trusted_file` guard. Their contents, owners, permissions and modification times remain unchanged. Only eligible **live allowlisted PHP files** may have group/other write bits removed using an inode-checked file descriptor. No chown, recursive chmod, directory-permission repair, environment repair, content rewrite or timestamp update occurs in this admission step. Hash, owner/group, links and content mtime are verified after restriction. Permission ctime necessarily changes when chmod occurs. Source evidence remains associated with its original path/hash/metadata in the new private journal.

The existing recovery then uses the protected copies for verification and code-only fallback, reuses the already built Frontend, and retains all runtime/readiness/maintenance checks. This does not start a new full rollout or repeat backups, builds, Composer or migrations. Application code remains pinned to `d66c9a8`.

Current focused acceptance: **34 tests PASS**. Added coverage includes exact 664/666/660 restriction, unchanged bytes/owner/group/content mtime, rejection of unknown owner/hash, symbolic/hard links and special modes, file changes between qualification and chmod, chmod failure, complete-batch rejection before any change, restoration from the protected fallback without editing the originals, and an AST comparison proving the original strict file guard is unchanged. POSIX descriptor metadata/chmod are modeled for these Windows tests; no live VPS permission change is claimed before the recovery command runs.
