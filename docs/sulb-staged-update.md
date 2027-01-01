# SULB staged update preparation

Pinned application: bbfdacb4a1bdf2d81daa3d50bcdd23235781ec36.
Entry: `bash ops/sulb-update/prepare.sh --prepare TOOL_COMMIT` in the clean, exact
/home/sulb-release checkout with official GitHub origin (with or without .git).
`--plan` is non-mutating and works without server credentials.

This new entry performs preparation only. It has no activation, account-lock,
maintenance, service mutation, production migration or database-restore command.
It does not call the former --qualify loop or scan/archive application symlinks.
The previous tools and evidence are preserved for reference; no guard is disabled.

Preparation stages:
1. Export the exact application from the official repository to a new root-private
   /home/sulb-release-staging/update-<nonce> and a separate site-owned Frontend candidate.
2. Verify all 28 Backend application/route hashes, both migration hashes and composer.lock.
   Copy already installed locked vendor without Composer. Preserve old affected code
   privately, verify its known base/target hashes, copy .env privately and lint PHP.
   Backend/env/rollback copies are below a root-owned staging parent; the application
   account cannot rename or replace that private parent.
   Candidate storage is empty and private: no writes or copies of production storage.
3. Copy only the current recognized Next.js env files to the candidate, retaining their
   contents and private permissions. Use the existing v22.23.2 Node/npm as mgye-sulb.
   Run npm ci and build before any maintenance. Verify approved Frontend source blobs,
   build ID/compiled-artifact digest, API URL and the existing quick-add/shipment actions in compiled output.
4. Write prepared-private.json with source/build/env bindings and code rollback copies.
   This is a build receipt, never an owner approval or a GO record.
5. Inspect the real database through the existing local credential provider, in a read-only
   transaction. Record exact schema, all-table row digests, migration status and integrity
   privately. Read-only HTTP/live activation checks remain required before switching.
6. Compare existing backup manifests to the current source UUID, schema and all row digests.
   Require actual isolated restore success and stopped/isolated owned-server evidence;
   authenticate/decrypt the matching encrypted archive. Select by matching evidence,
   never merely by newest timestamp. Do not rewrite old manifests or dates.

No backup is captured by this preparation entry. A missing, incomplete or stale snapshot
is explicitly reported as NO_VERIFIED_CURRENT_MATCH; it is not called PASS. The decision
whether a fresh capture is necessary is based on this actual comparison. Existing raw
restore evidence is not misrepresented as a rehearsal of migrations 000028/000029.
If no matching two-migration clone proof exists, that rehearsal remains pending.

The current implementation stops after build and read-only assessment. It deliberately
has no executable production activation mode. A production-ready activation command must
be completed against the actual prepared paths, current backup/clone evidence and a final
owner-approved plan. Do not describe BUILT as READY_FOR_PRODUCTION or deployment success.

Planned short execution window, after that final approval:
- Recheck the prepared code/env and actual live schema/data against the reviewed receipt.
- Reuse a matching authenticated/restored backup; capture and isolate-restore a new database
  snapshot only if current data/schema drift makes the existing snapshot inadequate.
- Use the reviewed site-only write/account/session/process exclusion and maintenance.
- Apply precisely 000028 and 000029 once, with immediate pre-DDL drift checks. A partial
  migration is a stop condition; never replay old migrations or run general migrate/reset.
- Preserve production .env/storage/uploads, retain the old Frontend directory and Backend
  affected-file copies, activate both applications together and restart only sulb-frontend.
- Verify site FPM/OPcache timestamp behavior, API/Frontend HTTP, code compatibility and
  integrity before formal fence/maintenance release. No shared PHP-FPM/Nginx restart.

Before DDL, a failed build/assessment has no impact on the active site. After DDL, do not
restore an old database automatically. Code-only rollback requires proven additive-schema
compatibility and no new financial meanings; otherwise hold isolation and repair forward.
This plan is not authorization to start a production window.

Application code and migrations are unchanged. Prior exact-application acceptance (local
Frontend build/typecheck/lint/295 tests and the focused MySQL two-migration/financial tests)
is reused; it is not claimed to have been repeated or run on the current VPS snapshot.
Trusted SSH/usable Terminal access is still required to prepare and assess the real VPS.
