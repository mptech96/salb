# Completion of the already migrated production attempt

Attempt: `/home/mgye-api-sulb/sulb-release-backup.5e10041ed1ab9325`.
Original published commit: `e5880a90a060277ea0bf68ef447d4c8081aad6a8`.

Live observation on 2026-12-21: frontend active, write fence and maintenance
active, HTTPS API `/api/test` returns 503 with `SULB_RELEASE_WRITE_FENCE`.
`/up` returns Laravel's HTML maintenance response and is not the API fence probe.
The existing runtime-policy source and its signed evidence remain unchanged.

The corrected operational curl adapter requests `/api/test` with certificate
validation, expects the exact existing fence JSON and still rejects arbitrary
503/HTML or successful 200 responses. No application route or middleware changes.

## Explicitly authorized completion only

The technical repair is NO-GO until the owner approves the corrected commit and
the corresponding authorization commit records `post_ddl_completion.authorized`,
`deployment_authorized`, and GO. The prior authorization is retained as evidence;
it does not authorize arbitrary successor code.

Existing executor mode: `deploy-reviewed-release.sh --complete-after-ddl <attempt>`.
It requires the normal exact approved commit, PHP 8.5, clean protected checkout,
existing approved history path, normal release guard and exclusive execution lock.
It exits before all original build, backup, migration and publication steps.

1. Read-only checksum comparison of published Backend/Frontend, vendor,
   node_modules, Next build and BUILD_ID against the unchanged candidate.
   Exclude the original persistent `.env`, storage, uploads and runtime caches.
2. Verify original private PASS postcheck and exact pinned SHA, original complete
   36-event journal and SHA, 18 migration records (read only), restored backup,
   completed derived balances and activation. Reject any application/catalog
   change from the original commit; successor changes are limited to the listed
   completion implementation, tests, documentation, workflow and manifest.
3. Verify current account/session fence, site-specific PHP-FPM/OPcache policy,
   pool binding and live process identities. Preserve old process and permit
   receipts; issue new receipts from current observations, never re-date old ones.
   Wait for natural ondemand worker drain. Do not signal shared PHP-FPM or Deal.
   The fresh permit authorizes only the fence tool, not migrations or backups.
4. While still fenced, require a fresh completion receipt, live service/runtime
   checks, exact fenced API response and frontend HTTPS 200. Recheck accounts,
   sessions and processes after HTTP. Retain original postcheck unchanged; bind
   fresh readiness to its SHA and the approved successor commit.
5. Only then call the existing `--release`, which archives the maintenance/down
   and fence, restores only the originally unlocked account, and records the
   actual release result. All preceding failures retain isolation. No automatic
   database rollback, backup replacement, migration replay or shared service
   operation exists in this branch.

After release, verify public Frontend and API without credentials or business
data. Never declare completion from the certificate or frontend status alone.
