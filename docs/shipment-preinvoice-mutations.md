# Pre-invoice shipment editing and deletion

## Scope and behavior

Built on published quick-add commit `ac85c56d2f8022eb11c2ff3bd8a3e4c11d83a692` with the earlier scoped transport typing/parity cleanup. The comprehensive Frontend lint cleanup is excluded. No migration, dependency lockfile, production data or deployment-policy changes.

The shipment detail drawer offers edit/delete only with explicit server eligibility and existing user permissions. Editing reuses the shipment form and PUTs the same identity. Header-only edits omit items, preserve line identities and cost snapshots, and return the shipment to DRAFT for validation. Once operational items, costs or cards exist, branch/type/party/currency/rate/cost-basis changes are blocked; eligible date, notes and transport defaults remain editable. Existing full item preparation retains its validated cost-basis workflow.

Any actual invoice relationship, including a draft invoice or card-linked invoice, blocks mutation regardless of textual shipment status. Inventory, posted financial effects, unknown relationship aliases and ambiguous ownership fail closed. Source branch and target tenant/branch permissions are independently checked.

Deletion transactionally removes owned operational items, draft costs and allocations. It preserves scale cards, physical readings, snapshots and card-owned attachments, detaches their shipment links and records the previous links in the durable audit. Shared/inconsistent cards, independent dependent records and unknown attachments block deletion. No invoice, journal, stock record or file is deleted by this action.

Parent shipment locks serialize mutation and invoicing. Authorization relationship reads use current locking reads to avoid an earlier MySQL REPEATABLE READ snapshot admitting a stale update. Waybill/expense shipment writers participate in parent locking. Audit insertion failure rolls back mutation.

## Focused acceptance

- Frontend: 54 tests passed, changed-file ESLint zero warnings, TypeScript and Next.js production build passed (62 pages).
- Backend SQLite: 38 tests / 1047 assertions passed.
- Isolated native MySQL 8.4.8: 26 tests / 1093 assertions passed, including three real two-connection lock-wait races: delete before invoice, invoice before delete and invoice before update with a deliberately stale snapshot.
- Interactive local React fixture: populated header PUT, cancel preserving fields, nested quick-add return, draft-invoiced action hiding, delete confirmation/list refresh, RTL and 390px mobile layout passed. Browser used in-memory fixtures; real controller/service database behavior was tested separately. No production interactive writes were performed.
- Existing shipment identity delete-trigger source was reviewed: it blocks invoiced/inventory/posted-cost rows, consistent with the stronger application policy. No trigger or migration was executed or altered.

## Coordinated code-only rollout after owner approval

This feature changes both Backend and Frontend. Do not deploy it with the Frontend-only helper, or invoke the historical 18-migration executor.

1. Pin the approved feature commit and prepare both applications separately from production. Preserve the previous code for code-only rollback; preserve `.env`, storage, uploads, attachments and integration keys. Verify existing locked dependency compatibility and PHP 8.5 autoload of the new service; no dependency update is required.
2. Build Next.js using the existing domain user/runtime, locked dependencies and private production environment. Never build over the live directory. Confirm application/schema compatibility without migrations.
3. Use the approved SULB-only maintenance/write-control procedure for coordinated activation. Activate Backend before its matching Frontend. Do not change Deal, shared Cron, MySQL or reload shared PHP-FPM. Use the validated OPcache timestamp path only if its live prerequisites still hold; otherwise stop for a supported isolated activation method.
4. Check scoped authenticated read responses and mutation-policy metadata, Backend/Frontend HTTP readiness, logs, static assets and form open/cancel behavior. Do not create/delete customer shipments as production smoke tests.
5. Release maintenance only after successful readiness. If activation fails, restore both previous application code versions while preserving environment/storage and the current database. Do not restore an old database or run rollback/reset/fresh migrations.

Production deployment requires the owner to approve the final commit. Local acceptance does not assert current VPS readiness. No production deployment has been performed for this feature.

## Approved coordinated deployment helper

`ops/shipment-code-deploy.py` pins application commit `9a2f691d9d2b5941be36345326d69b48ba8cd89e`. The helper commit contains deployment tooling and this documentation only; it does not change approved application code. Its focused tests are `python3 ops/test-shipment-code-deploy.py` (11 tests, all passed locally), plus syntax checks for its three embedded PHP programs. No live VPS execution was performed while preparing the helper. These tests exercise order, injected failures, environment trust and permission restriction, exact five-file Backend patch/restoration, preserving unrelated files, and rollback maintenance retention. They are not represented as a real VPS cutover rehearsal.

The helper refuses an existing release fence/maintenance or an active historical deployment, requires the live SULB service identity/domain directories and PHP 8.5/approved Node, and checks the affected Backend files against the approved parent or target. Unexpected source/dependency/bootstrap/route/config changes stop before activation. Backend activation changes only the five approved feature files, retaining their original code privately. It does not replace storage, vendor, configuration or attachments. Frontend builds separately using the live private environment; excess permissions on proven owned regular environment files are restricted without changing bytes. Symlinked/multiply-linked/unknown-owner environment files stop deployment.

The effective site PHP-FPM/OPcache runtime is checked through the existing FastCGI helper. Shared PHP-FPM is never reloaded. A FPM-side postcheck verifies that the new shipment service signature, policy and expense reference guard are loaded. A short application file-maintenance window covers activation; only `sulb-frontend.service` is stopped/started. The helper owns this maintenance lifecycle and never removes an earlier deployment fence. It does not lock MySQL accounts or reuse historical DDL permits.

Read-only database admission checks verify `sulbprod`, policy/schema compatibility, actual invoice relationship protection where existing rows are available, route authorization bindings, and unchanged schema/migration-history fingerprints. No test business mutations are sent to production. When no invoiced shipments exist, live destructive-denial behavior is not claimed as tested: the actual read-only binding checks complement the accepted isolated API/concurrency tests. Compiled artifact checks verify all four action labels and the production API URL. HTTP/TLS, unauthenticated API JSON protection, service and new runtime-error checks precede unmaintenance.

Success prints `shipment_deploy=PASS`, individual application/HTTP statuses, `migrations_executed=0`, and the previous-code directory. On activation failure the helper restores only previous application code, checks readiness, then releases its own maintenance. If recovery cannot pass, maintenance remains and `BLOCKED` identifies the failed stage; private logs and stage receipts are retained under `/home/mgye-api-sulb/sulb-shipment-code-*`. No old database restoration, financial tests, migration execution, Composer operation or shared-service restart is used. Do not rerun an old full-deployment executor for this feature.

## Subsequent shipment/currency correction

For the later integrated FX/invoice correction, see [shipment-invoice-currency-fixes.md](shipment-invoice-currency-fixes.md). The current helper requires an explicit approved application SHA: `python3 ops/shipment-code-deploy.py /home/sulb-release APPROVED_40_HEX_SHA`. Its reviewed twelve-file allowlist replaces the historical five-file rollout described above; historical test counts are retained as historical evidence.
