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
