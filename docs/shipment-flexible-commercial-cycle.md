# Flexible shipment commercial cycle — local qualification

Status: local implementation; production unchanged; deployment and both new migrations require separate owner approval. Branch: `codex/sulb-flexible-pricing-weighbridge`. Published application remains `d66c9a8082408ca6b138b5cd793b2ac5a7767476`.

## Root causes and corrections

1. The cost editor retained a shipment-derived exchange rate when its currency changed, and displayed the base `amount` under the original currency label. The API also accepted inherited rates. `foreign_amount` is now the original amount and `amount` is the base amount, converted exactly once. Currency change requires explicit REENTER or an exactly representable PRESERVE_BASE operation; the UI clears the amount and resolves the dated quote. It never silently treats base money as foreign money.
2. Default zero source prices conflated missing and explicit zero. New `MISSING`, `SET`, and historical `LEGACY` states distinguish them. Existing historical zero remains unknown; it is not retrospectively declared an approved zero price. New documents preserve the original entered KG/TON/UNIT price, currency and quote. READY is operational; AT_SHIPMENT remains an explicit stricter company policy. Existing company policy is not silently changed; newly provisioned companies default FLEXIBLE.
3. Invoice preparation inherited preliminary prices and rejected differently denominated sources. Final financial-only overrides now belong to the invoice, while source quantities, UOM factors, source IDs and physical snapshots remain immutable. Different source currencies are converted through their stored base quotes into the selected invoice currency. Missing final prices block POST; explicitly entered zero is distinct. Changing invoice currency requires price review. The draft appears in the existing invoice list immediately after save.
4. TON-to-KG rounding at six decimals discarded significant price precision before multiplication. Gross now uses the original entered price and quantity in its actual pricing basis. Invoice components, tax and header allocations use BCMath; header base totals sum the same rounded components consumed by GL/inventory. Existing JournalService persists and balances exact three-decimal money. VAT still uses TaxEngineService and actual configured tax/account mappings.
5. Independent approved costs correctly froze source edits but also hid the invoice navigation link. Invoice eligibility is now separate from source mutation eligibility; no posted-cost or invoice mutation protection was removed.
6. Card deletion was absent as a guarded physical operation. The new transaction locks shipment, card and children, checks actual invoice/stock/journal/unknown references, audits before/after snapshots, deletes owned readings/allocations/card, recalculates source weights and returns it to DRAFT. It retains line identities and price snapshots. Existing accepted deductions exceeding the remaining weight reject the entire deletion rather than silently changing them. Audit/delete/recalculation failures roll back. Card writers use the same parent-before-card lock order.

The earlier literal message «السجلات غير مطابقة» was not captured. Its original production cause is **not proven**. The locally reproduced failures, missing-price behavior, scope/source mismatch guards and transactional no-partial-effect tests are evidence for the corrections above, not a fabricated attribution of that historical message.

## المعالجة المالية لتكلفة الشحن

Payer, economic treatment, actual creditor and claim target are separate stored roles. Multiple independent cost rows retain original amount/currency/quote/base value. No account, tax code, invoice or claim is guessed or automatically created.

| Explicit choice | Existing accounting path | Invoice behavior |
| --- | --- | --- |
| COMPANY / INTERNAL | Actual expense mapping, or existing approved purchase-inventory capitalization path; credit actual payer/payee/accrual | Never automatically charged to customer |
| RECOVERABLE / CLAIM | Explicit approved claim: actual claim asset debit and actual payer/payee credit using JournalService, plus audit | Independent of goods invoice; no automatic revenue or duplicate invoice line |
| RECOVERABLE / INVOICE | Explicit operating-cost approval first, then explicitly selected actual service item/tax through existing sales invoice | Customer only; original expense cannot be reversed/unapproved when recharged |
| RECOVERABLE / INCLUDED | Existing approved cost path | Never added as an extra line |
| PAYABLE / INVOICE | Explicit purchase/service invoice to actual registered supplier creditor | May share goods invoice only for the same actual creditor; third-party carrier uses its own supplier invoice |

A carrier is an existing registered service supplier, not a synthetic creditor. Purchase supplier reimbursement is a separate approved claim; it is never a negative ad-hoc goods invoice line. Supplier netting requires explicit reference/reason/date, an approved unreversed claim and sufficient current payable **for that supplier, branch and currency**. Foreign netting uses the proportional current currency book value of locked party ledger lines, records their IDs/basis in audit and uses actual configured FX gain/loss mappings. A debt to a different carrier cannot satisfy this check.

Cash claim collection extends the existing voucher engine/form with SHIPMENT_CLAIM. It settles the claim asset, not new revenue; source and voucher processing are idempotent. The actual dated quote determines cash base value; realized FX uses existing account mappings. Source claim/cost IDs cannot be invoiced twice, claimed twice, altered or deleted after approval. Reversing a goods invoice does not silently reverse an independent operating expense or claim. Voiding an actual supplier service invoice retains its original VOID cost and journal identity and creates one auditable unposted replacement cost.

### Deliberate fail-closed limits

- Independent claims currently require an actual exempt/out-of-scope tax code. A taxable recharge goes through the existing taxable service invoice path; the software does not invent a tax opinion.
- Claim receipt/netting currently settles the full original-currency amount. Partial and cross-currency claim settlements are rejected, not silently approximated.
- Sale costs and PAYABLE service-invoice costs are not automatically capitalized. Actual purchase inventory capitalization remains available for eligible COMPANY costs. A separate creditor-invoice capitalization/clearing adapter needs its own approved policy before enabling that combination; no universal freight-expense or freight-capitalization rule is assumed.
- Missing GL/tax/FX mappings, insufficient supplier payable, mixed/partial schema, stale source proof or unknown card relationships block the operation.

## Local evidence

All writes and test deletions used disposable databases on owned MySQL 8.4.8 at loopback port 3339. Fixtures verify APP_ENV, database name and actual data-directory identity before any schema/data preparation. No VPS or customer database was used. Tests cover original/base money, pricing, true two-connection InnoDB waits, source/UOM tampering, independent claims, FX receipts/netting, billing duplication, actual creditor isolation, rollback failures, and existing invoice currency cycles.

Frontend final acceptance: full ESLint **0 errors / 0 warnings**, TypeScript PASS, Next.js production build PASS, **295 / 295 tests PASS**. Existing quick-add, invoice currency, permissions, printing and mutation protections remain covered. No ESLint rule was disabled.

Actual browser, using production-built Next.js and real local Laravel/MySQL (not mocked HTTP):

- Purchase source remained USD/unpriced; READY succeeded, missing-price POST was rejected; explicit final 5 SAR/KG posted a 50 SAR purchase.
- Sale source remained unpriced; independent claim 10 USD at 3.77 posted 37.700 SAR without creating an invoice. A separate sale invoice posted 100 SAR, without adding that claim again.
- Existing voucher screen collected the 10 USD claim once; claim balance became zero. Readback: 5 journals, **0 unbalanced journals**, 1 voucher, source preliminary states both still MISSING.
- Open unassigned card cancellation left it unchanged; confirmed actual deletion removed it. Invoice-linked card deletion was rejected and preserved the card.
- Closed actual scale card produced 10 KG and enabled operational readiness.
- Quick-add cancellation retained shipment notes. At 390×844, RTL was active and document width 375 did not exceed viewport width 390. Latest browser error log was empty. No production UI writes were made.

A missing current-year LOT sequence in the synthetic fixture initially blocked purchase POST correctly; only the synthetic fixture was supplemented. The application guard was not bypassed. New tests also encountered the stricter existing L3 source-change guard; assertions verify that exact guard instead of expecting a later UOM error.

Backend acceptance covers **75 distinct integration/permission cases**, plus **2 DocumentMoney unit cases**. Actual executions, retained without concealing corrected test failures:

| Run | Result | Interpretation |
| --- | --- | --- |
| Broad related Backend suite | 73 cases, 72 passed, 1 error; 389 assertions | Repeated-void test expected a second successful reversal, but existing service correctly rejected it. Test changed to require that rejection and unchanged replacement count. |
| Final billing/deletion follow-up | 17 cases, 16 passed, 1 assertion failure; 73 assertions | Billing including unreversed-source guard passed. New TON snapshot test incorrectly compared raw JSON formatting against MySQL canonical JSON. Changed to semantic content comparison, without altering a guard. |
| Final TON/deletion regression | 1 case, 5 assertions, PASS | Original price content, exact 0.555 base gross, rejected excess discount, retained card and transactional audit all verified. |
| DocumentMoney | 2 cases, 16 assertions, PASS | Exact conversion/rounding and invalid values. |

The 17-case follow-up covers the previously failing reversal plus the two newly added cases; 75 is a **distinct-case total across runs**, not a claim of a single 75-test green invocation. All final changed paths are covered by passing runs. The broader earlier 64-case run was also green (358 assertions). PHP syntax checks passed for 39 changed/new PHP files. Three actual InnoDB lock-wait tests cover invoice-versus-delete in both orders and pending weight versus card deletion. Earlier accepted financial-history/Backfill/LOT=GL rehearsals and the historical eighteen migrations were not re-executed.

## Schema, deployment and rollback

New additive migrations, in order:

1. `2026_12_31_000028_add_flexible_shipment_commercial_fields.php`: company pricing policy, missing/explicit/legacy preliminary and final price snapshots, explicit invoice-cost binding.
2. `2026_12_31_000029_add_shipment_cost_financial_treatment.php`: explicit roles, tax and approved claim/settlement journal references.

No new tables, scheduler jobs, permissions, dependencies or lockfile updates. No historical reclassification, source-price rewrite, account provisioning or financial backfill. Both migrations reject partial/reapplication; down refuses meaningful new data rather than dropping financial proof. Only isolated test migrations were executed.

**Do not use the old twelve-file code-only shipment deployer for this release.** It omits the new services/routes and prohibits schema changes. Its old rollback promise does not apply after these new financial documents exist. Do not invoke the historical eighteen-migration executor.

After separate migration and final-commit approval: pin GitHub source; verify actual production schema prerequisites; stage matching Backend/Frontend with existing locked dependencies and preserved private environment/storage; build outside live paths; acquire the existing SULB-only write fence and drain writers; execute only these two approved migrations through the reviewed deployment mechanism; activate both compatible applications; verify FPM/OPcache via the existing isolated timestamp path (no shared reload), authenticated read-only API and Frontend readiness; release maintenance/fence only through approved finalization. No Composer update, old migration replay or production test records.

Before any new feature data exists, restore compatible previous code only while fenced and with schema compatibility verified. After a claim/settlement/new price snapshot is written, **do not restore old d66 code blindly**: it does not understand independent-cost reversal semantics. Keep data/schema, retain fence on failure, and use a compatible forward fix. Never restore an old customer database or automatically down these migrations.

Production deployment is intentionally BLOCKED pending separate approval of both migrations and a reviewed coordinated activation procedure covering the expanded file set. No executable production Bash or GO is represented as qualified under the old code-only mechanism. This is the concrete remaining deployment requirement; local acceptance is not production authorization.

## Implementation commits and files

- Original/base cost correction: `eebcfd5a1781507b6090672898a9331fca7b8bd4`.
- Backend financial policy, pricing, card deletion and isolated tests: `9c8c882ccfbedfda9e1f13b8020755d2c81f1fdf`.
- Matching Frontend forms and regression tests: `9e50c011938c4271526dcddc9079ebca78e4fff2`.

Changed task files (no private runtime/seed/environment files are included):

- `backend/app/Domain/Accounting/Services/JournalService.php`
- `backend/app/Http/Controllers/Api/FinancialSetupController.php`
- `backend/app/Http/Controllers/Api/PurchaseInvoiceController.php`
- `backend/app/Http/Controllers/Api/SalesInvoiceController.php`
- `backend/app/Http/Controllers/Api/ShipmentController.php`
- `backend/app/Http/Controllers/Api/ShipmentCostController.php`
- `backend/app/Http/Controllers/Api/VoucherController.php`
- `backend/app/Http/Controllers/Api/WeighbridgeController.php`
- `backend/app/Http/Middleware/EnsureRoutePermission.php`
- `backend/app/Services/Accounting/VoucherPosting.php`
- `backend/app/Services/DocumentMoney.php`
- `backend/app/Services/EnterpriseInvoiceService.php`
- `backend/app/Services/FinancialAccountService.php`
- `backend/app/Services/Provisioning/CompanyProvisioningService.php`
- `backend/app/Services/ShipmentClaimReceipt.php`
- `backend/app/Services/ShipmentCommercialPolicy.php`
- `backend/app/Services/ShipmentCostBilling.php`
- `backend/app/Services/ShipmentCostClaimService.php`
- `backend/app/Services/ShipmentCostFinancialPolicy.php`
- `backend/app/Services/ShipmentCostService.php`
- `backend/app/Services/ShipmentInvoicePricing.php`
- `backend/app/Services/ShipmentService.php`
- `backend/app/Services/TaxEngineService.php`
- `backend/app/Services/Uom/ShipmentBaseLine.php`
- `backend/app/Services/WeighbridgeMutationService.php`
- `backend/app/Services/WeighbridgeService.php`
- `backend/app/Services/WeighbridgeShipmentRefresh.php`
- `backend/database/migrations/2026_12_31_000028_add_flexible_shipment_commercial_fields.php`
- `backend/database/migrations/2026_12_31_000029_add_shipment_cost_financial_treatment.php`
- `backend/routes/api.php`
- `backend/scripts/shipment_commercial_race_worker.php`
- `backend/tests/Feature/Shipments/ShipmentCommercialPermissionTest.php`
- `backend/tests/Integration/Shipments/FlexibleBaseShipmentPricingTest.php`
- `backend/tests/Integration/Shipments/FlexibleShipmentPricingTest.php`
- `backend/tests/Integration/Shipments/ShipmentCommercialMigrationTest.php`
- `backend/tests/Integration/Shipments/ShipmentCostBillingTest.php`
- `backend/tests/Integration/Shipments/ShipmentCostClaimTest.php`
- `backend/tests/Integration/Shipments/ShipmentCostCurrencyTest.php`
- `backend/tests/Integration/Shipments/WeighbridgeDeletionRaceTest.php`
- `backend/tests/Integration/Shipments/WeighbridgeDeletionTest.php`
- `backend/tests/Support/SyntheticShipmentCommercialFixture.php`
- `backend/tests/Unit/DocumentMoneyTest.php`
- `frontend/app/financial-setup/page.tsx`
- `frontend/app/shipments/page.tsx`
- `frontend/app/vouchers/page.tsx`
- `frontend/app/weighing/page.tsx`
- `frontend/components/erp/InvoiceMasterPage.tsx`
- `frontend/components/print/TaxInvoicePrint.tsx`
- `frontend/lib/financial-setup-types.ts`
- `frontend/lib/invoice-page-types.ts`
- `frontend/lib/invoice-uom.ts`
- `frontend/lib/shipment-mutations.ts`
- `frontend/lib/shipment-page-types.ts`
- `frontend/lib/shipment-uom.ts`
- `frontend/lib/voucher-page-types.ts`
- `frontend/lib/weighing-page-types.ts`
- `frontend/tests/finance-selection-pages.test.mjs`
- `frontend/tests/frontend-type-parity.test.mjs`
- `frontend/tests/invoice-price-print.test.mjs`
- `frontend/tests/invoice-uom.test.mjs`
- `frontend/tests/shipment-invoice-currency.test.mjs`
- `frontend/tests/shipment-lint-parity.test.mjs`
- `frontend/tests/shipment-transport.test.mjs`
- `frontend/tests/shipment-uom.test.mjs`
- `frontend/tests/weighing-page.test.mjs`

Zero is an explicit price state, not permission to bypass existing zero-value journal or inventory-posting rules. The complete invoice still must satisfy the existing accounting engine.
