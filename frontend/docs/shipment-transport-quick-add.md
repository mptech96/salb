# Shipment transport quick-add — review and Frontend-only rollout

## Scope

Two compact actions beside the default car/driver fields in `/shipments`. The car and driver directory pages now reuse the same extracted fields and submit component. No Backend, API contract, database, migration, accounting, permission definitions, deployment guard or production files were changed.

The new native modal dialog keeps the shipment mounted, contains keyboard focus, isolates the background, prevents Escape from closing the parent Drawer, and returns focus on close. Read-only/unauthorized users do not receive quick-add actions. Support capabilities use the actual Laravel resource route names (`POST:cars.store`, `POST:drivers.store`); Backend authorization remains authoritative.

POST/PUT, scoped metadata, validation, normalization and ownership/affiliation choices reuse the existing endpoints. A synchronous in-flight guard rejects duplicate clicks. Confirmed creation is not repeated if refreshing shipment metadata fails: a separate retry refreshes options only. Auto-selection requires membership in fresh `/shipments/meta` and the existing branch rule; late responses cannot override an intervening user selection. Other shipment fields remain intact. Noneligible records produce an inline notice without forcing selection. No shipment is created by these actions.

## Actual local verification

- `node node_modules/typescript/bin/tsc --noEmit --incremental false`: PASS.
- `npm run test:shipment-transport`: 25/25 PASS. Real React DOM + jsdom with isolated API fixtures; covers both shipment types, both additions, cancellation/Escape, draft preservation, successful auto-selection, inactive/invisible records, POST failure/retry, duplicate clicks, post-save metadata refresh retry, late response race, permissions/revocation, shared directory create and existing edit flows.
- `npm run build` (Next 16.2.9/Turbopack, separate `.next-qa-uom` output): PASS; 62 pages generated. No local test build is intended for production copying.
- ESLint: all seven new source/test files PASS with zero warnings. Strict lint of the three legacy pages remains nonzero: 108 pre-existing errors and two pre-existing warnings remain (baseline: 122 errors/two warnings). No rule was disabled; shipment counts by rule are unchanged and directory counts decreased. This is not represented as a full strict-lint PASS.
- Interactive Chrome testing used only `127.0.0.1:3107` -> `127.0.0.1:18157/api`, never production. The fixture stores records in memory and has no database imports/configuration. Observed successful car/driver saves and auto-selection, unchanged shipment notes, Escape cancellation/focus return, sale/purchase contexts, an intentional 422 error and a noneligible other-branch vehicle. Responsive 390px view checked both nested editors, dropdown containment and separate visible save/cancel footers. Desktop uses the existing four-column shipment row. Automated tests cover the complete scenario matrix; no claim is made that these mocks are a real Laravel production integration test.
- Fixture audit at completion: two cars/one driver stored in memory, three car POST attempts (one deliberately rejected), one driver POST, zero shipment POSTs, zero production connections. Test servers were stopped afterward. Production was not deployed or modified.

To reproduce interactive testing locally, run `node tests/transport-api-fixture.mjs`, start the Frontend with `NEXT_PUBLIC_API_URL=http://127.0.0.1:18157/api` on port 3107, then log in with dummy `fixture` / `fixture`. These are local fixture values, not production credentials. The fixture intentionally returns 404 for unrelated dashboard endpoints. Never use fixture URLs/configuration in production.

## Rollout after explicit approval of the final commit

1. Pin the approved commit on VPS and verify its changed files match this Frontend-only patch. Read the live `sulb-frontend.service` WorkingDirectory/ExecStart/User and confirm the real domain path `/home/mgye-sulb/htdocs/sulb.mgye.tech`. Check for an active deployment/fence and stop if one exists. This task did not re-certify live VPS configuration.
2. Prepare a separate Frontend candidate as `mgye-sulb`, using the existing Node `/home/mgye-sulb/.nvm/versions/node/v22.23.2/bin/node` and npm from the same directory. Use the committed lockfile; `npm ci`, then a fresh production build with the actual domain's private environment and `NEXT_PUBLIC_API_URL=https://api.sulb.mgye.tech/api`. Do not copy `.next-qa-uom`, local `.next`, test servers or local environment files. The new jsdom dependency is development/test-only.
3. Inventory and preserve the live `.env*`, custom public/user files (if any), ownership/modes, service configuration and previous code/build/dependencies. Unknown persistent files or a shared/non-SULB service block the switch until mapped. Keep the previous release outside the public document root, with private configuration protected.
4. Use a same-filesystem rename/replacement while stopping only `sulb-frontend.service` for the short cutover. The candidate must already be built and its persistent files accounted for. Keep an exact previous Frontend tree for code-only rollback. No Backend copy, database write, migration, reset, Cron stop or shared PHP-FPM operation belongs in this rollout.
5. Start only the SULB Frontend service; check service status, HTTP/TLS, production API connectivity, authenticated `/shipments` and opening/cancelling both additions. Do not create test business records on production. If activation fails, restore the previous Frontend tree and service configuration and restart that service only. Never restore the database for this UI patch.

Production execution is pending the owner's separate approval of the final commit. No new deployment tool or parallel release guard was introduced by this change.
