# Full Frontend lint review and safe cleanup

**Status: partial cleanup; full-project ESLint is FAIL. This is not a zero-lint release certificate.**

Before this batch (after c924540): 920 errors / 60 warnings. After: 890 errors / 55 warnings across 188 linted files. No file/rule/severity count increased.

The earlier 108 errors and two warnings were scoped to cars, drivers and shipments, not the entire Frontend. The published quick-add source is an ancestor of c924540; its shared quick-add components are unchanged.

## Reviewed fixes

- Type-only props for shared UI primitives; generic input/select callbacks match their existing number/text/options behavior. Formatting helper inputs and class maps use explicit types.
- Error message typing, session permission and recipe helper contracts; no runtime transformations of business data.
- Ordinary road-waybill selection handlers renamed to avoid being mistaken for Hooks. Unused imports removed. Three conditional expression statements rewritten as equivalent if/else; one non-mutating discount variable is const.
- Four local transpilation test harnesses use compiledModule instead of the reserved Next module binding. No test assertions or production rules disabled.
- Only generated .next-qa-uom compiler output added to ignores, consistent with the existing next.config.ts QA distDir and .gitignore. All app/components/lib/test source remains linted.

## Actual acceptance

- Standalone TypeScript: PASS. Production Next build: PASS, 62 pages.
- All existing Frontend tests plus added parity tests: 94/94 PASS. This includes 25 transport DOM tests, nine shipment business-handler parity checks against ac85c56, and fourteen whole-module emitted-JavaScript parity checks for this batch (comments and redundant parentheses normalized). These prove only their named scope.
- Separate repair groups passed typecheck/tests/build. Full ESLint still fails; no claim of project-wide acceptance.
- Interactive isolated browser: sale car and driver saved to memory and auto-selected; notes unchanged; nested cancellation retained the draft. Purchase modal Escape returned focus to the add button and preserved notes. RTL mobile 390x844 checked both nested forms, visible independent footers and no horizontal page overflow (document width 375, viewport 390).
- Fixture audit: one in-memory car and one driver, zero shipment POSTs, zero production connections. Test servers stopped. No production API/DB/service changes or deployment.

## Remaining work

Remaining diagnostics require further scoped type and lifecycle review; they are not marked fixed or silently waived. They are not all proven business bugs. Contract annotation and effect rewrites must be reviewed and tested in their own domains. See frontend-eslint-inventory.json for every file, rule, line and column.

- `@typescript-eslint/no-explicit-any`: Specify actual API / document / component types; do not replace with a permissive alias or invented contract.
- `react-hooks/set-state-in-effect`: Review initialization/reset timing and event vs effect ownership, with lifecycle acceptance tests. Do not defer state updates to timers just to silence the rule.
- `react-hooks/exhaustive-deps`: Review stale closures and request restart/cancellation behavior before changing dependencies.
- `react-hooks/immutability`: Review payroll loader declaration and effect lifecycle together; do not change request timing mechanically.
- `@typescript-eslint/no-unused-vars`: Review unused state/derived calculations; preserve hook ordering and intentional payload field omission (commercial-uom).
- `@typescript-eslint/no-unsafe-function-type`: Type opening-balance update/delete setters against their actual row contracts.
- `@next/next/no-img-element`: Review dynamic logo/document/print images against Next Image sizing and URL policy; preserve printed output.
- `jsx-a11y/alt-text`: Provide an appropriate label for floating document images after confirming whether each is decorative or informative.

| File | Errors | Warnings | Rules |
| --- | ---: | ---: | --- |
| app/accounting-integrity/page.tsx | 4 | 0 | @typescript-eslint/no-explicit-any: 3; react-hooks/set-state-in-effect: 1 |
| app/accounting-reports/page.tsx | 13 | 1 | @typescript-eslint/no-explicit-any: 12; react-hooks/exhaustive-deps: 1; react-hooks/set-state-in-effect: 1 |
| app/accounting/page.tsx | 3 | 0 | @typescript-eslint/no-explicit-any: 3 |
| app/accounts/AccountForm.tsx | 9 | 0 | @typescript-eslint/no-explicit-any: 9 |
| app/accounts/page.tsx | 6 | 0 | @typescript-eslint/no-explicit-any: 6 |
| app/audit-logs/page.tsx | 4 | 1 | @typescript-eslint/no-explicit-any: 3; react-hooks/exhaustive-deps: 1; react-hooks/set-state-in-effect: 1 |
| app/branches/page.tsx | 7 | 1 | @typescript-eslint/no-explicit-any: 6; react-hooks/exhaustive-deps: 1; react-hooks/set-state-in-effect: 1 |
| app/commercial-returns/page.tsx | 28 | 1 | @typescript-eslint/no-explicit-any: 27; react-hooks/exhaustive-deps: 1; react-hooks/set-state-in-effect: 1 |
| app/expenses/page.tsx | 33 | 1 | @typescript-eslint/no-explicit-any: 33; react-hooks/exhaustive-deps: 1 |
| app/financial-accounts/page.tsx | 27 | 1 | @typescript-eslint/no-explicit-any: 26; react-hooks/exhaustive-deps: 1; react-hooks/set-state-in-effect: 1 |
| app/financial-setup/page.tsx | 30 | 2 | @typescript-eslint/no-explicit-any: 29; @typescript-eslint/no-unused-vars: 1; react-hooks/exhaustive-deps: 1; react-hooks/set-state-in-effect: 1 |
| app/financial-years/page.tsx | 4 | 0 | @typescript-eslint/no-explicit-any: 3; react-hooks/set-state-in-effect: 1 |
| app/fixed-assets/assets/components/AssetTable.tsx | 2 | 0 | @typescript-eslint/no-explicit-any: 2 |
| app/fixed-assets/assets/page.tsx | 1 | 0 | react-hooks/set-state-in-effect: 1 |
| app/fixed-assets/categories/page.tsx | 11 | 1 | @typescript-eslint/no-explicit-any: 11; react-hooks/exhaustive-deps: 1 |
| app/fixed-assets/workspace/components/DepreciationDialog.tsx | 1 | 0 | react-hooks/set-state-in-effect: 1 |
| app/fixed-assets/workspace/components/DisposeDialog.tsx | 1 | 0 | react-hooks/set-state-in-effect: 1 |
| app/fixed-assets/workspace/components/MaintenanceDialog.tsx | 1 | 0 | react-hooks/set-state-in-effect: 1 |
| app/fixed-assets/workspace/components/ReportsDrawer.tsx | 2 | 0 | react-hooks/set-state-in-effect: 2 |
| app/fixed-assets/workspace/components/SellDialog.tsx | 1 | 0 | react-hooks/set-state-in-effect: 1 |
| app/fixed-assets/workspace/components/TransferDialog.tsx | 1 | 0 | react-hooks/set-state-in-effect: 1 |
| app/fixed-assets/workspace/page.tsx | 1 | 0 | react-hooks/set-state-in-effect: 1 |
| app/help/page.tsx | 1 | 0 | react-hooks/set-state-in-effect: 1 |
| app/imports/page.tsx | 15 | 1 | @typescript-eslint/no-explicit-any: 14; react-hooks/exhaustive-deps: 1; react-hooks/set-state-in-effect: 1 |
| app/inventory-operations/page.tsx | 66 | 1 | @typescript-eslint/no-explicit-any: 65; @typescript-eslint/no-unused-vars: 1; react-hooks/set-state-in-effect: 1 |
| app/inventory-operations/recipes/page.tsx | 15 | 1 | @typescript-eslint/no-explicit-any: 14; react-hooks/exhaustive-deps: 1; react-hooks/set-state-in-effect: 1 |
| app/inventory/page.tsx | 11 | 0 | @typescript-eslint/no-explicit-any: 10; react-hooks/set-state-in-effect: 1 |
| app/items/page.tsx | 29 | 1 | @typescript-eslint/no-explicit-any: 28; react-hooks/exhaustive-deps: 1; react-hooks/set-state-in-effect: 1 |
| app/journal-entries/page.tsx | 28 | 1 | @typescript-eslint/no-explicit-any: 27; react-hooks/exhaustive-deps: 1; react-hooks/set-state-in-effect: 1 |
| app/legal/page.tsx | 1 | 0 | react-hooks/set-state-in-effect: 1 |
| app/login/page.tsx | 2 | 2 | @next/next/no-img-element: 2; @typescript-eslint/no-explicit-any: 1; react-hooks/set-state-in-effect: 1 |
| app/official-documents/page.tsx | 8 | 3 | @next/next/no-img-element: 1; @typescript-eslint/no-explicit-any: 7; @typescript-eslint/no-unused-vars: 1; jsx-a11y/alt-text: 1; react-hooks/set-state-in-effect: 1 |
| app/opening-balances/page.tsx | 54 | 3 | @typescript-eslint/no-explicit-any: 51; @typescript-eslint/no-unsafe-function-type: 2; @typescript-eslint/no-unused-vars: 2; react-hooks/exhaustive-deps: 1; react-hooks/set-state-in-effect: 1 |
| app/page.tsx | 2 | 0 | @typescript-eslint/no-explicit-any: 1; react-hooks/set-state-in-effect: 1 |
| app/payroll/[runId]/salary-slip/[workerId]/page.tsx | 12 | 2 | @typescript-eslint/no-explicit-any: 11; @typescript-eslint/no-unused-vars: 1; react-hooks/exhaustive-deps: 1; react-hooks/immutability: 1 |
| app/payroll/page.tsx | 31 | 1 | @typescript-eslint/no-explicit-any: 30; react-hooks/exhaustive-deps: 1; react-hooks/immutability: 1 |
| app/permissions-center/page.tsx | 7 | 0 | @typescript-eslint/no-explicit-any: 6; react-hooks/set-state-in-effect: 1 |
| app/print/[type]/[id]/page.tsx | 42 | 1 | @typescript-eslint/no-explicit-any: 42; @typescript-eslint/no-unused-vars: 1 |
| app/profile/security/page.tsx | 2 | 0 | @typescript-eslint/no-explicit-any: 2 |
| app/register/page.tsx | 1 | 0 | @typescript-eslint/no-explicit-any: 1 |
| app/reports/page.tsx | 14 | 1 | @typescript-eslint/no-explicit-any: 12; react-hooks/exhaustive-deps: 1; react-hooks/set-state-in-effect: 2 |
| app/road-waybills/page.tsx | 14 | 1 | @typescript-eslint/no-explicit-any: 13; react-hooks/exhaustive-deps: 1; react-hooks/set-state-in-effect: 1 |
| app/settings/page.tsx | 8 | 2 | @next/next/no-img-element: 1; @typescript-eslint/no-explicit-any: 7; react-hooks/exhaustive-deps: 1; react-hooks/set-state-in-effect: 1 |
| app/settings/print-branding/preview/page.tsx | 1 | 0 | @typescript-eslint/no-explicit-any: 1 |
| app/statements/page.tsx | 11 | 1 | @typescript-eslint/no-explicit-any: 10; react-hooks/exhaustive-deps: 1; react-hooks/set-state-in-effect: 1 |
| app/system-center/companies/page.tsx | 5 | 0 | @typescript-eslint/no-explicit-any: 4; react-hooks/set-state-in-effect: 1 |
| app/system-center/page.tsx | 3 | 0 | @typescript-eslint/no-explicit-any: 2; react-hooks/set-state-in-effect: 1 |
| app/system-center/payments/page.tsx | 5 | 0 | @typescript-eslint/no-explicit-any: 4; react-hooks/set-state-in-effect: 1 |
| app/system-center/plans/page.tsx | 5 | 0 | @typescript-eslint/no-explicit-any: 4; react-hooks/set-state-in-effect: 1 |
| app/system-center/subscriptions/page.tsx | 7 | 0 | @typescript-eslint/no-explicit-any: 6; react-hooks/set-state-in-effect: 1 |
| app/tax-reports/page.tsx | 6 | 1 | @typescript-eslint/no-explicit-any: 5; react-hooks/exhaustive-deps: 1; react-hooks/set-state-in-effect: 1 |
| app/users/page.tsx | 12 | 1 | @typescript-eslint/no-explicit-any: 10; react-hooks/exhaustive-deps: 1; react-hooks/set-state-in-effect: 2 |
| app/vouchers/page.tsx | 39 | 1 | @typescript-eslint/no-explicit-any: 39; react-hooks/exhaustive-deps: 1 |
| app/weighing/page.tsx | 55 | 1 | @typescript-eslint/no-explicit-any: 54; react-hooks/exhaustive-deps: 1; react-hooks/set-state-in-effect: 1 |
| app/workers/page.tsx | 52 | 1 | @typescript-eslint/no-explicit-any: 52; react-hooks/exhaustive-deps: 1 |
| components/erp/CommercialDocumentMasterPage.tsx | 25 | 1 | @typescript-eslint/no-explicit-any: 24; react-hooks/exhaustive-deps: 1; react-hooks/set-state-in-effect: 1 |
| components/erp/InvoiceMasterPage.tsx | 56 | 1 | @typescript-eslint/no-explicit-any: 55; react-hooks/exhaustive-deps: 1; react-hooks/set-state-in-effect: 1 |
| components/erp/PartyMasterPage.tsx | 8 | 2 | @typescript-eslint/no-explicit-any: 7; react-hooks/exhaustive-deps: 2; react-hooks/set-state-in-effect: 1 |
| components/erp/tree/ERPTree.tsx | 8 | 0 | @typescript-eslint/no-explicit-any: 8 |
| components/experience/EnterpriseExperience.tsx | 1 | 1 | @typescript-eslint/no-unused-vars: 1; react-hooks/set-state-in-effect: 1 |
| components/finance/OpeningLookup.tsx | 4 | 0 | @typescript-eslint/no-explicit-any: 4 |
| components/inventory/ItemUnitManager.tsx | 1 | 0 | react-hooks/set-state-in-effect: 1 |
| components/inventory/NewBaseItem.tsx | 1 | 0 | @typescript-eslint/no-explicit-any: 1 |
| components/inventory/ProcessingCostEditor.tsx | 6 | 0 | @typescript-eslint/no-explicit-any: 6 |
| components/layout/AppShell.tsx | 5 | 3 | @typescript-eslint/no-explicit-any: 2; react-hooks/exhaustive-deps: 3; react-hooks/set-state-in-effect: 3 |
| components/layout/EnterpriseSidebar.tsx | 0 | 1 | @next/next/no-img-element: 1 |
| components/navigation/AppSaidbar.tsx | 0 | 1 | @next/next/no-img-element: 1 |
| components/print/BrandingAssetImage.tsx | 1 | 1 | @next/next/no-img-element: 1; react-hooks/set-state-in-effect: 1 |
| components/print/PrintApprovalBoxes.tsx | 1 | 0 | @typescript-eslint/no-explicit-any: 1 |
| components/print/PrintWatermark.tsx | 1 | 0 | @typescript-eslint/no-explicit-any: 1 |
| components/reports/PrintFooter.tsx | 1 | 0 | @typescript-eslint/no-explicit-any: 1 |
| components/reports/PrintHeader.tsx | 1 | 0 | @typescript-eslint/no-explicit-any: 1 |
| components/sulb/EnterpriseUI.tsx | 2 | 0 | @typescript-eslint/no-explicit-any: 2 |
| components/sulb/ListUX.tsx | 2 | 0 | react-hooks/set-state-in-effect: 2 |
| components/sulb/SearchSelect.tsx | 2 | 0 | react-hooks/set-state-in-effect: 2 |
| lib/commercial-uom.ts | 1 | 8 | @typescript-eslint/no-explicit-any: 1; @typescript-eslint/no-unused-vars: 8 |
| lib/inventory-uom.ts | 1 | 0 | @typescript-eslint/no-explicit-any: 1 |
| lib/invoice-uom.ts | 1 | 0 | @typescript-eslint/no-explicit-any: 1 |
| lib/opening-uom.ts | 1 | 0 | @typescript-eslint/no-explicit-any: 1 |
| lib/shipment-print.ts | 1 | 0 | @typescript-eslint/no-explicit-any: 1 |
| lib/shipment-uom.ts | 5 | 0 | @typescript-eslint/no-explicit-any: 5 |
