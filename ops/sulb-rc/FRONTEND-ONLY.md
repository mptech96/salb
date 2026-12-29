# Frontend-only rollout for the approved quick-add patch

Approved application source: `ac85c56d2f8022eb11c2ff3bd8a3e4c11d83a692`.

`deploy-frontend-only.sh --deploy <exact-source>` exports **only** the explicitly supplied full commit's Frontend, copies the existing private environment and unmanaged public files, builds with the existing Node 22.23.2/npm and lockfile as `mgye-sulb`, seals the candidate, and probes `/shipments` plus actual static asset bytes on loopback before cutover. Both quick-add labels must exist in the compiled build. Current source, settings and public-file fingerprints are checked again before and after stopping only `sulb-frontend.service`.

The exact existing Frontend directory is renamed to `previous` inside a private `/home/mgye-sulb/sulb-ui-deploy.*` attempt, then the candidate is renamed to the domain path on the same filesystem. Backend, database, migrations, Nginx, CloudPanel, PHP-FPM, certificates and shared services are untouched. The script refuses an active maintenance/write fence and checks the live service User and WorkingDirectory instead of changing them. Test/local build output is not deployed.

After activation it requires service active, HTTPS 200 for `/shipments`, matching served static asset hashes, the compiled quick-add code, API read-only HTTP 200, no selected fatal runtime errors, and unchanged source/private settings. Logs remain private; secrets are not printed. This HTTP/build verification does not invent an authenticated production save test. The previous 25 component tests and local interactive tests remain the functional evidence; production verification should open/cancel the additions without creating trial business records.

Failure before cutover leaves the old service untouched. Failure during/after cutover attempts code-only rollback, retaining the failed candidate as `failed`. No tree is deleted and no database restore is possible in this tool. If rollback itself fails, it reports BLOCKED and retains both trees for repair.

On success the command prints `private_evidence` and `rollback_directory`. A later explicit rollback is:

```bash
bash /home/mgye-sulb/sulb-ui-deploy.<printed-token>/deploy-frontend-only.sh --rollback /home/mgye-sulb/sulb-ui-deploy.<printed-token>
```

The real printed attempt path is mandatory. Manual rollback verifies the deployed commit/build ID, current source/persistent files and unchanged service configuration; new public files or configuration drift block automatic replacement. It restores the previous Frontend tree only. Keep the private directory and logs.

Local verification: Bash syntax PASS; 15 focused tests PASS (private-file policy, preservation, drift, hardlink refusal, real loopback asset verification, restricted service operations and actual temporary-directory rename rollback). POSIX environment mode policy is unit-tested separately on Windows; filesystem tests mock `chown` only. No VPS rollout has been executed by these tests.

The source argument is a full 40-character commit, explicitly selected by the owner; never use branch HEAD implicitly. Later ESLint changes remain a separately reviewed application release. For this rollout pass ac85c56d2f8022eb11c2ff3bd8a3e4c11d83a692.

Environment compatibility fix: UI_PRIVATE_ENV_REQUIRED previously rejected readable existing env files such as 0644, even when their owner and content were unchanged. The tool now accepts existing root/site-owned files without group/other write permission, copies exact bytes privately (0600 while building; root/site-group 0640 after sealing), and leaves the live original unchanged. Foreign-owned, writable, linked or drifting files still block. Rejection reports only the relative filename and mode, never content. Existing Next.js environment files supply the API URL; the tool no longer overrides it. No VPS file mode was inferred from the generic historical error alone. The focused tests cover readable-source preservation, private candidate copies, unsafe writers/owners and actionable errors, in addition to rollback and HTTP assets. No app code or dependencies changed and no production execution was performed by this fix.

## Trusted 0664 source correction

For an existing 0664 env file only, staging now verifies its canonical domain path, regular/single-link identity, root/site owner and root/site group, then opens without following symlinks. Its SHA-256 must still match the initial inventory. It removes group-write (0664 -> 0644) through the opened descriptor, preserving owner, group and runtime readability, verifies inode and unchanged bytes afterward, and records the permission correction in private evidence. No other production file is chmodded. Other unsafe modes/owners/groups remain blocked. Candidate env copies remain 0600 during build and root/site-group 0640 after sealing.

Focused acceptance: 18 tests PASS including exact repair, rejecting foreign owner/group/hardlinks/other modes and changed contents before chmod, existing drift checks, HTTP asset checks and code-only rollback. Descriptor metadata/fchmod are mocked in the Windows repair tests; this is not a claim of live Linux deployment. The final command exports both tool files from the same immutable tool commit and exports application source separately from ac85c56, excluding subsequent ESLint changes. No VPS access or production activation was performed while developing this repair.
