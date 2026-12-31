# Frontend cleanup — production base 9a2f691

Status: LOCAL ACCEPTANCE COMPLETE — 0 lint errors / 0 warnings; TypeScript/build and all 275 tests PASS. Not deployed; final owner approval is required.

The branch starts at 3db0b57 (published application 9a2f691 plus its deployment tooling). Backend, migrations, private environment and production data are unchanged.

Baseline: **920 errors / 60 warnings** from the exact Git contents of 9a2f691. The earlier 890/55 figure included the previous partial cleanup. The reproducible inventory script uses ESLint with all current rules; only the existing generated QA compiler output is excluded alongside normal Next output. It does not ignore source or disable rules. JSON inventories contain every file/rule/severity and a review priority/risk classification.

## Batch 1 — reviewed shared UI and prior safe fixes

Reapplied the reviewed non-shipment changes from 62f8beb, rather than merging its branch. Typed shared primitive props, formatting inputs, manual journal permissions and recipe inputs; removed unused imports; renamed ordinary waybill handlers misidentified as Hooks; preserved conditional behavior and test assertions. ERPTable now constrains directly rendered values instead of asserting arbitrary objects to ReactNode. All three shipment mutation files remain byte-identical to the published version.

- Whole-project ESLint after batch: **888 errors / 55 warnings**. Remaining diagnostics are work still to do, not waived acceptance.
- TypeScript: PASS.
- All current Frontend tests: **102/102 PASS**, including accepted shipment edit/delete/quick-add tests and emitted-runtime parity checks.
- Build and isolated interactive acceptance are required again after the complete cleanup. Production remains unchanged.

Each subsequent batch will record its focused acceptance here. No final Frontend deploy command will point at an unqualified intermediate batch.

## Batch 2 — numeric and UOM helper contracts

Replaced helper `any` inputs with explicit entered/stored quantity, price, identity and snapshot contracts. Decimal strings, null handling, six-place precision, KG/TON behavior, optional physical weight and shipment payload whitelists are unchanged. Five additional whole-module emitted-JavaScript parity checks bind to the published 9a2f691 source. Commercial snapshot stripping now uses explicit deletion from a shallow copy instead of unused destructured bindings; focused tests cover every excluded field, unrelated-field retention and input immutability.

- Strict ESLint on all six changed helpers and the changed acceptance test: 0 errors / 0 warnings.
- TypeScript: PASS. Related tests: **38/38 PASS**, including 19 published-runtime parity checks.
- No Backend, API routes, precision algorithms or production changes. Whole-project zero-lint acceptance is still pending.

## Batch 3 — identity/platform error contracts

Login, registration, password change, platform companies/plans/subscriptions/payments and shell errors now enter UI through an explicit `unknown` boundary. Documented message/status/validation fields are preserved for valid failures. Malformed values do not become React messages and headers/config/tokens are not exposed. Registration retains named string-array validation messages. Permission-matrix state is typed from PermissionMatrixController without changing inherited/explicit ALLOW/DENY behavior or its requests.

- TypeScript: PASS. Focused error-boundary and financial permission tests: **5/5 PASS**.
- ESLint was run for identity/platform source; legacy lifecycle diagnostics remain pending, not suppressed. No role/capability, token persistence, API endpoint or successful response path was changed.

## Batch 4 — shared list/dropdown lifecycle

Removed four synchronous state-setting Effects from paged search and SearchSelect. Filter/row-count changes use guarded same-component render adjustment; close/reset belongs to the existing click/outside-selection events. Pagination retains the previous clamp-over-reset precedence and same-length refresh behavior. No request payload, permissions or layout classes changed.

- Strict ESLint for the shared controls and new lifecycle tests: **0/0**. TypeScript: PASS.
- **46/46 related DOM tests PASS**, including new page/filter/close cases and all quick-add, edit/delete and financial identity-selection cases.

## Batch 5 — financial document error boundaries

Applied the same reviewed failure contract to ten financial document screens. A syntax-tree-scoped tool converts catch declarations to `unknown` and routes only `.message`/`.response` display reads through the helper. Original objects used for rethrow/diagnostics remain unchanged; strings and nested catch scopes are tested. Successful requests, amounts, identifiers and payloads are unchanged. Unknown failures provide an empty display message so existing fallback chains continue to work without an unsafe assertion.

- TypeScript: PASS. **22/22 focused tests PASS**, including real expense-page permission failure, financial selection IDs, invoice payloads and boundary-transform scope tests.
- Strict lint passes for the helper/transformer/tests; remaining existing screen type/lifecycle diagnostics are still tracked for subsequent batches. No source rule was waived.

## Batch 6 — weighing station contracts and lifecycle

Typed cards, physical readings, available shipments, vehicles, metadata, dialog actions and form state against WeighbridgeController/WeighbridgeService. Removed redundant callback `any` annotations through real collection inference. Initial loading subscribes to Promise completion with a stable callback and aborts on unmount; manual reload requests remain unchanged. Material/close handlers now explicitly reject missing detail before making a request.

- Entire weighing page/model/test strict ESLint: **0 errors / 0 warnings** (previously 55/1). TypeScript: PASS.
- **42/42 related tests PASS**: actual weighing-page loading, kilogram/target/card-ID payload, compatible branch/type linking and server rejection, plus shipment quick-add/edit/delete and UOM regressions. Browser-style tests use isolated in-memory API fixtures only.

## Batch 7 — inventory operation contracts

Typed operation headers, entered lines/costs, stock-balance metadata, read detail and form setters from the existing controller/service. Initial loading no longer invokes a synchronous loading setter from an Effect; its existing loading default is retained and network completion applies the same allSettled results. Manual refresh still sets loading before requesting. Unmounted initial requests cannot update state.

- Complete operation page/model strict ESLint: **0/0** (previously 66/1). TypeScript: PASS.
- **29/29 focused tests PASS**, including financial selector identity, UOM, weighing DOM and 15 published validation/success-path snapshots. Catch/display paths are intentionally tested separately, not claimed identical by those snapshots. Existing selection tests retain every assertion; their lightweight hook adapter now models useCallback.
- Latest whole-project measurement: **684 errors / 45 warnings**. Remaining work is not accepted as a production release.

## Batch 8 — worker form and read models

Typed worker fields (including nullable legacy columns), loans, attendance, commissions, salary read lines and summaries from WorkerController and the committed schema. Local input callbacks retain their existing string behavior; salary serialization still uses the same Number conversion. Stable network loading handles cancellation without changing successful requests. Commission actions additionally require an active worker before opening confirmation.

- Worker page/model/harness strict ESLint: **0/0** (previously 52/1). TypeScript: PASS.
- **34/34 focused tests PASS**, combining 31 locked validation/success snapshots with actual worker form read/update/required-name/API-rejection DOM tests. Error-boundary tests additionally passed. The original object remains available to diagnostics/rethrow; no payroll posting rule or tenant scope was changed.

## Batch 9 — print-profile read contracts

Typed the shared report header/footer, watermark and approval-box profile fields. Existing JSON option/locale/translation resolvers remain authoritative; nullable profile inputs are explicit. The header's already-guarded localized-text read is additionally null-safe for TypeScript. No print layout class, amount, language fallback or asset request changed in this batch.

- Strict lint on all changed print modules/test helpers: **0/0**. TypeScript: PASS.
- **30/30 focused tests PASS**: 23 whole-module published-runtime checks, five published HTML render snapshots (absent/null/localized/invoice/road profiles), and two shipment print cases. The standalone renderer models Next styled-jsx attributes; it does not claim a production browser image-download test. Asset/lifecycle warnings elsewhere remain pending.

## Batch 10 — payroll workspace

Typed generation/payment confirmation state, active operational-account metadata, dialog/drawer callbacks and read summaries. Initial loading now starts in its actual loading state and completes through a cancellable external request; the declaration-order/stale dependency diagnostics are resolved without a timer or waived rule. Manual refresh and every financial mutation remain separate and retain their existing validators/payloads.

- Whole payroll page strict ESLint: **0/0** (previously 31/1). TypeScript: PASS.
- **57/57 focused tests PASS**: 51 published validation/success snapshots plus worker/payroll DOM flows. Payroll tests prove read-only inspection, explicit approval confirmation, and bank payment using operational account ID 32 (not GL ID 72 or an inactive/foreign-branch default). All API mutations in these tests are in-memory fixtures.

## Batch 11 — salary-slip route isolation

Typed read-only salary/print contracts. Resource-keyed state and abort handling prevent a previous employee response or cached render from appearing after route changes; monetary formatting and endpoint payloads are unchanged. Standalone test rendering models Next styled-jsx markers without filtering arbitrary attributes.

- Salary-slip and test helpers strict lint: **0/0**. TypeScript: PASS.
- **13/13 focused tests PASS**, including the first committed frame on employee change, delayed-response isolation, payroll approval/payment, published print-header output and framework adapter assertions. No production/API writes occurred.

## Batch 12 — account tree and draft contracts

Replaced account/tree/form `any` declarations with the existing account schema and explicit draft setters. No tree ordering, selected identity, filter, flags or save payload changed.

- Changed modules strict lint **0/0**; TypeScript PASS. **35/35 focused tests PASS**, including byte-equivalent emitted JavaScript for the entire account form and tree against published 9a2f691, all existing financial selector regressions and failure-boundary tests.

## Batch 13 — operational financial accounts

Typed the financial-account form, account/meta rows, paginated ledger and summary. Initial requests now use stable cancellable Promise completion; manual search/page/save/delete still use their existing request parameters. Currency initialization reads the current draft, avoiding a stale load overwriting a user selection. GL IDs remain distinct from operational IDs. Error display uses the checked unknown boundary and arbitrary account-type labels retain their fallback.

- Whole page strict lint **0/0**; TypeScript PASS. **13/13 affected tests PASS**, including existing GL/operational ID save regressions, account selector failures and error parsing.
- Intermediate full-project inventory after batch 12: **564 errors / 41 warnings**; this is an intermediate measurement, not final qualification.

## Batch 14 — item catalogue and unit editor

Typed item drafts, six inherited GL references, metadata and server quantity/flag fields. Readonly tuples identify real account keys; no forced unknown assertions were added. Stable loading preserves include_accounts:false. Unit selection/revision clears dependent state during the render transition instead of a synchronous Effect; the existing network subscription remains cancellable. New-base-item failures use the shared unknown boundary.

- Entire item page, unit editor, new-item form and adjusted test strict lint **0/0**; TypeScript PASS. **12/12 affected tests PASS**, retaining item GL identity, exact conversion/price decimals, schema gating, new-item payload, and financial selector regressions.

## Batch 15 — accounting read reports and financial-year failure boundaries

Added explicit read contracts for overview, integrity, trial balance/income/balance-sheet and VAT endpoints. Numeric formatting remains server-value based. Initial/subsequent request handling now has explicit cancellation and user-triggered refresh boundaries; editing filters still does not issue requests. Tab changes retain current filter parameters. Financial-year permissions/explicit close confirmation and payloads are unchanged; only failure typing and network completion lifecycle changed.

- All five pages/new model/test strict lint **0/0**, TypeScript PASS. **11/11 related tests PASS**: four actual report DOM flows plus manual journal permission tests and published print-header snapshots. Fixtures are isolated; no financial history or production tests were repeated.

## Batch 16 — inventory read dashboard

Typed balance/lot/movement reads from the existing quantity helpers and endpoint fields. Initial Promise subscription is cancellable; lot inspection remains a read-only request using the selected item ID. No quantity conversion, FIFO, valuation or filtering algorithm changed.

- Inventory page strict lint **0/0**, TypeScript PASS. **5/5 related tests PASS** covering exact tiny/negative/large decimal reads, stored BASE invoice/return units, transfer payload and dimensional dashboard display. Standalone legacy renderers emit styled-jsx attribute notices; these are test-adapter notices, not hidden lint findings.

## Batch 17 — sales/purchase invoice workspace

Typed stored invoice/meta/detail/draft contracts and dynamic party-key payload construction. The existing BASE discriminator now has an accurate TypeScript type predicate; emitted helper JavaScript remains identical. Closed-editor callbacks explicitly retain null rather than constructing an invalid draft. Initial list/meta loading is a cancellable Promise subscription; save/post/void guards, numeric conversion and existing endpoints remain unchanged.

- Entire shared invoice page/model/helper/test strict lint **0/0**; TypeScript PASS. **34 focused assertions PASS** across 31 published runtime/UOM/read tests and three real invoice DOM flows. Sale/purchase draft edits preserve branch/party/item/quantity/price; posted documents expose no edit/delete, and blank reversal reasons produce no POST. Initial DOM test expected an incorrect button caption; corrected to the existing «فتح» caption before acceptance.

## Batch 18 — receipt/payment vouchers

Typed voucher rows, draft amounts, filter pages, scoped party lists and operational payment accounts. Debounced search now calls a stable loader with explicit filters; no timer was introduced to conceal a diagnostic. Existing date/reference/positive-amount guards, branch filtering, currency conversion and posting endpoint are retained. Optional missing branch metadata cannot be treated as an available branch list.

- Full voucher page/model/test strict lint **0/0**, TypeScript PASS. **2/2 actual voucher DOM tests PASS**: invalid form sends no POST; foreign/inactive accounts are excluded and a converted payment posts operational bank ID32 (not GL72), branch7 and customer17 with the original 20.25/10.125 base/foreign amounts.

## Batch 19 — expense contracts and checked metadata

Typed the expense draft/list/filter/summary and presentation controls. Strengthened the existing metadata validator with real scalar guards for IDs, labels and active flags instead of asserting unknown records into UI types. Valid direct and paginated responses retain their values; malformed objects are visible errors. Debounced loading remains the same 300ms interaction with stable explicit filter dependencies. No posting amount, scope or account selection rule changed.

- Expense page/helper/tests strict lint **0/0**; TypeScript PASS. **9/9 expense tests PASS** plus seven previously passing financial selection regressions. Tests prove the unchanged expense payload and permission-failure mutation block. The lightweight historical test hook adapter now models useCallback and loads the real error helper; no assertion was removed.

## Batch 20 — fixed-asset action-dialog lifecycle

Moved prop-derived reset transitions in depreciation/disposal/maintenance/sale/transfer dialogs from synchronous Effects to guarded render transitions. The original open/asset-reference/default-branch dependency semantics and reset values are retained. No validation, service call or asset mutation handler changed.

- All five dialogs/test strict lint **0/0**; TypeScript PASS. **5/5 real DOM lifecycle tests PASS**: local edits reset on reopening, no API request is made, and source asset remains unchanged. An invalid number input in the initial test was corrected to a numeric fixture before acceptance.

## Batch 21 — platform administration request lifecycle

Separated initial request subscriptions from user-triggered loading/error reset in platform dashboard, companies, plans, payments and subscriptions. Existing Promise.all groups, response checks, summary defaults, notification messages and action callbacks are retained. No plan/subscription writes or permission decisions changed.

- Entire system-center strict lint **0/0**; TypeScript PASS. **5/5 actual page DOM tests PASS**, asserting exact existing GET endpoint lists and forbidding all mutation methods during loading.

## Batch 22 — financial setup metadata and drafts

Typed company financial settings, currencies, FX pagination, tax editors and hierarchical cost centers from the existing controller. Removed the unused alternate FX-row expression; the actual renderer still consumes the controller's array. Tax GL references remain explicit string inputs converted by the same save payload. Stable cancellable initial loading preserves manual exchange search/pagination and company-wide role rules.

- Whole setup page/model strict lint **0/0**; TypeScript PASS. **10/10 focused tests PASS**, including saved/raw GL identity for tax editing, operational-account identity elsewhere and failed/malformed remote selector responses.

## Batch 23 — quotation/purchase-order contracts

Typed commercial documents, editors, lines and metadata. Reused the existing support-action capability checks unchanged. Dynamic party/date/line keys are modeled explicitly; a readonly literal tuple describes the actual six editable cells. Null text/control values display as empty while state/payload remains intact. Initial list loading is cancellable and does not fetch on filter edits until the existing action requests it.

- Shared commercial page/model strict lint **0/0**; TypeScript PASS. Commercial BASE/legacy payload, exact support WRITE/action capability and captured-unit render regressions PASS within the 63-test related run below. No invoice conversion/posting permission changed.

## Batch 24 — opening-balance editor and lookup contracts

Typed opening batch/meta/read detail and separate account/inventory/asset editors. Replaced unconstrained Function setters with generic Dispatch/SetStateAction and key/value pairs. Lookup fields and option cells now have scalar contracts. Removed only an unused legacy inventory conversion function; active openingInventoryPayload remains authoritative. Stable initial loading retains explicit batch-search pagination.

- Whole opening page/model/lookup strict lint **0/0**; TypeScript PASS. **63/63 related tests PASS**, including 55 published handler snapshots, unchanged account/asset cleaning and FX formatting, exact BASE opening and legacy kilograms, commercial/support and stored-unit read tests. No historical Backfill or production financial tests were run.

## Batch 25 — navigation lifecycle and public logo rendering

Stabilized entitlement-feature memo identity; mobile-menu closure and open-group synchronization now occur in guarded route/context transitions. Sidebar preference initializes lazily while the shell is still hidden by session hydration. Entitlement, authentication and permission checks are unchanged. Public sidebar logos use Next Image with fixed container sizing and eager loading. Tour highlight measurement runs before paint instead of clearing state in a synchronous Effect; the unused help-entry calculation was removed.

- Four modules/test strict lint **0/0**; TypeScript PASS. **2/2 real shell DOM tests PASS**, proving the existing /me hydration, stored collapsed preference, unchanged permission storage, mobile close on route change and released scroll lock. No production sessions were used.

## Batch 26 — manual journal contracts

Typed journal headers/read lines, reversals, account metadata, form setters and confirmation dialogs. Initial list/meta requests subscribe through stable Promise completion; manual filtering still resets loading and sends the same parameters. Quick-entry validation, balance tolerance, explicit post/reverse access and payloads are unchanged.

- Whole journal page strict lint **0/0**, TypeScript PASS. **66/66 focused tests PASS**: 64 published success/validation snapshots (including all nine journal functions) plus two explicit manual/support access regressions. Catch boundaries remain covered separately.

Batch 26 acceptance correction: the first strict check still found two explicitly annotated account/branch callbacks and therefore had not run the new 66-test selection. Removed those final annotations, reran strict lint, **66/66 tests** and TypeScript successfully. Acceptance applies to this follow-up, not the earlier incomplete check.

## Batch 27 — branch and party directory loading

Typed branch address details and directory failures through the existing unknown boundary. Tuple network requests preserve platform-only company listing and company/branch-manager branch lookup; fallback branch labels and all CRUD validators remain unchanged. Stable party name/code callbacks resolve real memo dependencies without changing filtering.

- Branch and shared customer/supplier modules/test strict lint **0/0**; TypeScript PASS. **4/4 actual directory DOM tests PASS** asserting exact company-owner/platform read scopes and customer/supplier endpoints/labels. No test mutation or production access occurred.

## Batch 28 — user administration contracts and context lifecycle

Typed users, roles, branch/company options and failure messages. Stored-user/form initialization remains client-owned under the authenticated shell; reload updates context on network completion. Guarded company/branch context transitions replace a synchronous Effect without changing role filters. Restored the original loading-protected dialog close handler after focused DOM tests exposed an editing omission, before committing the batch.

- User page/test strict lint **0/0**; TypeScript PASS. **3/3 real DOM tests PASS**: company owners cannot assign SUPER_ADMIN; branch managers cannot assign platform/company-manager roles; self-disable and invalid creation issue no mutation. All original validation rules and request headers remain unchanged.

## Batch 29 — document print contracts and route isolation

Typed the per-document endpoint map and discriminated print packets for invoices/commercial documents/weighing/shipments/journals/vouchers/expenses/operations/returns. Reused the canonical TaxInvoicePrint renderer; removed its unreachable private predecessor and exclusively referenced helpers. Historical profile snapshots are read through scalar guards, not assertions. Keyed route state and cancellation prevent previous document/company branding from appearing on route transitions. Existing API fallback occurs only after 404; optional branding failure stays nonfatal.

- Whole print route/models/tests strict lint **0/0**; TypeScript PASS. **15/15 final focused tests PASS**: eight HTML SHA256 baselines generated exclusively from published 9a2f691, two real route/cancellation tests and five existing print-header snapshots. Amounts, captured units, table markup/classes and active document render output match the published baseline for all eight non-invoice families. Additional published type-runtime checks passed before final acceptance.

## Batch 30 — dashboard, audit and permission-matrix subscriptions

Separated initial read completion from manual loading transitions in dashboard/audit; typed audit export rows and scalar request filters. Permission-matrix loading is stable/cancellable; explicit overrides, inherited permissions, selected-user identity and save route remain unchanged.

- All three pages/test strict lint **0/0**, TypeScript PASS. **5/5 related tests PASS**: returned dashboard metrics/dimensional stock text, read-only audit loading, explicit DENY persisted only after save to selected user17, plus existing financial/support capability tests. The matrix test uses a native fixture selector; shared search-select acceptance remains separate.

## Batch 31 — recipe/cost editor contracts and branch transitions

Typed recipe metadata, stored definitions and documented processing costs. Branch selection resets the same dependent draft fields in the branch event/metadata completion rather than a synchronous Effect; recipe reads are cancellable. Request-key retention, approved-definition selection, posting permission and exact decimal payload remain unchanged. A missing selected recipe is explicitly rejected before constructing an operation request.

- Recipe page, cost editor, model and test strict lint **0/0**; TypeScript PASS. **12/12 related tests PASS** (ten quantity/account regressions plus two actual recipe-page flows): retry preserves request key, successful draft cannot be created twice, branch changes clear selected recipe/cost drafts without a POST.
- Latest complete inventory before this batch: **135 errors / 15 warnings**. Remaining work is still not release-qualified.

## Batch 32 — commercial return drafts and source contracts

Typed return summaries/details, source invoices/lines and entered quantities against the current service/controller. Void response binding follows the actual service wrapper (return contains the detailed return packet); no Backend contract changed. Closed-draft setters retain null, and valid BASE/legacy serialization still uses returnPayloadLine. Initial type-filter reads are cancellable; real type changes reset the existing loading/error state in their event.

- Whole return page/model/test strict lint **0/0**, TypeScript PASS. **8 distinct related tests PASS** across five existing quantity/read regressions and three actual draft-page flows (the final combined run has five overlapping tests): exact source invoice101/line201 preserved, BASE quantity stays string 0.000001, legacy service quantity stays number1.25, no post endpoint is called, and missing source/quantity sends no request.

## Batch 33 — generic reports and account statements

Typed dynamic report columns/rows/summaries with unknown cells handled by existing formatting, and explicit statement entities, balances and journal rows. Removed the report-list assertion through actual catalogue typing. Report changes keep current filters; statement kind/branch events clear the same selection/result before subscribing to scoped entities. Export routes and formulas are unchanged.

- Both pages/test strict lint **0/0**; TypeScript PASS. **4/4 focused tests PASS** including report date/branch binding and exact tiny quantity, statement scope/selection clearing, existing driver statement pagination and permission-error visibility. The general-statement fixture stubs the separately tested driver subreport only.

## Batch 34 — company settings and road-document contracts

Typed nullable company settings/address/currency metadata, existing dirty snapshots and upload/error boundaries. Public preview typing now reuses PrintProfile. Upload thumbnails use unoptimized Next Image in an equal-sized scale-down frame, preserving intrinsic maximum sizing without an optimizer request. Road-waybill IDs normalize through the unchanged conversion logic; raw template records are guarded before spreading, without pre-merging a different selected variant.

- Settings/preview/road pages and tests strict lint **0/0**; TypeScript PASS. **3/3 actual page tests PASS** for unchanged legal-setting payload/unsaved-change protection, disabled read-only-support save, and existing road update IDs/quantity. No upload or production operation occurred.

### Batch 35 — Imports
Typed catalogue, preview and import records and checked API failures; retained Base64, mapping, DRAFT and SKIP_EXISTING requests and confirmation. TypeScript and strict file ESLint passed. Two isolated DOM tests passed: exact CSV preview/confirmed import and rejection before upload. No production requests.

### Batch 36 — Official documents
Typed settings, attachment and editor props and asynchronous read loaders; retained draft rich content, print metadata and attachment requests. Replaced floating JSX image with unoptimized Next image at its existing dimensions. TypeScript and strict file ESLint passed; isolated DOM draft-save test passed, including no injected tenant and unchanged floating metadata. Generated print HTML remains unchanged.

### Batch 37 — Fixed assets
Typed category GL references and numeric display boundaries. Read-loader state transitions now happen in network callbacks, with explicit user refresh state and branch/report context resets. Existing endpoint/filter/pagination and category action payloads retained. TypeScript and strict file ESLint passed. Nine isolated DOM tests passed (four read/report-scope tests plus five existing asset-dialog lifecycle tests); no writes in read tests.

### Batch 38 — Browser state, help and login
Replaced synchronous effect-derived state with browser URL/session external-store subscriptions, retaining role/permission filtering and existing login redirect/action logic. Expired-session notice no longer resets form fields; legal content remains explicitly draft/unapproved. Public login logos use fixed-frame Next images. TypeScript, strict file lint and three isolated DOM tests passed (legal deep link/tab, expired notice preserving username/no request, scoped help/signout).

### Batch 39 — Authenticated print images
Each enabled company/asset/version now owns its authenticated blob, abort and cleanup. Late cancelled responses cannot create stale URLs; decode joins print readiness. Next images remain unoptimized for private blobs; explicit intrinsic/width/height/box sizing preserves caller layout and natural dimensions. TypeScript, strict lint and three resource lifecycle tests passed; all eight published document HTML parity tests and three settings/waybill DOM tests passed. Full lint snapshot is now 0 errors / 0 warnings; final build/full-suite/browser acceptance still pending.

### Batch 40 — Footer compatibility acceptance
The first full-suite run exposed a reviewed sizing prop changing the bytecode of the previously parity-locked PrintFooter. Restored that call site exactly and made footer-image width preservation the private image component's default. The original fixture was not regenerated or weakened. All 25 whole-module parity checks, private-image tests and the full suite now pass.

### Batch 41 — Remove inherited lint suppressions
Removed the two pre-existing set-state-in-effect suppression comments in expense types and print branding. Stable network callbacks handle initial completion; explicit user-action reloads preserve loading/error semantics. Expense errors now use the checked failure boundary rather than an unchecked assertion. Two additional isolated DOM read-contract tests pass, including allowed private image reads. No endpoint, permissions, save payload or settings defaults changed.

## Final local acceptance — COMPLETE, NOT DEPLOYED

- Exact published-source baseline: **920 errors / 60 warnings**. Final complete Frontend ESLint: **0 errors / 0 warnings**, including `eslint . --no-inline-config --max-warnings 0`. No source rule was disabled, no TypeScript suppression added, and both inherited inline disables were removed. Generated Next/QA output is the only added ignore.
- `tsc --noEmit --incremental false`: PASS.
- Full optimized Next.js 16.2.9 build: PASS, 62 static pages generated. Build used loopback API fixture URL; no production credentials or API were used. Production deployment must rebuild with its preserved environment.
- **All 275 Frontend tests PASS**, zero failed/skipped/cancelled, using `node --test --test-concurrency=2` over every `tests/*.test.mjs`. Includes shipment quick-add/edit/delete and invoiced refusal UI, quantity/UOM, invoice/return/voucher/journal/expense/opening payloads, payroll isolation, permissions/users, print parity and new lifecycle tests.
- Browser acceptance used the actual production-mode local Next build on 127.0.0.1:3107 and an in-memory loopback fixture on port 18157. Verified sale and purchase forms, car/driver save and auto-selection, disabled repeat-save controls, cancel preserving shipment notes, actual API error message, unbilled edit/save, billed edit/delete absent, fixture login and limited-user quick-add controls absent. These are isolated UI/contract checks, not a claim of production API authorization testing.
- RTL/mobile: actual 390x844 viewport, document width 375px with no page-level horizontal overflow; nested editor and shipment footer remained usable. Viewport reset and temporary tab closed. Both owned local servers stopped after testing. Browser captured no console errors in the verified shipment/login flow.
- Shared private print images additionally passed resource/abort/aspect-ratio DOM tests. The interactive flow did not test uploading private print images or all 115 application files visually. Eight printed-document HTML snapshots and 25 whole-module emitted-code baselines remain bound to published 9a2f691; financial formatting fixtures were not regenerated from current code.
- Shipment, car-directory and driver-directory page files remain byte-identical to published 9a2f691. Changes to shared components were covered by the existing transport tests and actual browser flow.
- Reviewed source scope: 115 Frontend application files; full changed-file inventory is `frontend-cleanup-files.md`. Detailed original diagnostics by file/rule/severity and review risk are in `frontend-eslint-baseline.json`; final results are in `frontend-eslint-current.json`.
- All cleanup commits descend from published 9a2f691. Backend, database, migrations, package manifests/lockfiles, secrets and VPS remain unchanged. No production writes or deployment occurred.
- No remaining ESLint diagnostics or known unsafe deferred lint fixes. This acceptance does not certify new Backend or production-data behavior; those were outside scope.
- The existing proven Frontend-only deployment tool is reused, pinned independently to 692f242ce326011cc2f00ef6cd45df7d2852fa7e. One Bash command, automatic code-only rollback and verification expectations are in `frontend-cleanup-deployment.md`. Bash syntax: PASS. Actual VPS activation is pending explicit approval of the final cleanup commit.
