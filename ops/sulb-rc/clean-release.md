# Clean application deployment, existing post-DDL production database

Application source remains `9d799a03eccfc05b70581fc61aa92f2cca05464e`.
No migration, financial backfill or production database restore exists in this path.
The existing source checkout, signed accounting and writer evidence remain unchanged.

`clean-prepare.php --prepare` is separately authorized preparation only. It checks
the actual source UUID, complete migration ledger and live account/process fence.
It creates an encrypted snapshot of the CURRENT schema, encrypted application and
private configuration archives, and verifies an actual isolated Percona restore
using the existing reviewed namespace/cgroup/AppArmor implementation. It then
exports the exact application commit to a fresh `/home/sulb-clean-release.<id>`,
builds locked Composer dependencies with plugins/scripts disabled and builds Next
as its site user. A temporary loopback-only frontend process verifies login HTML
and a matching compiled asset, then stops. No production service is changed.

The collector uses the sole approved administrative channel in a read-only
consistent snapshot. Credentials stay in memory; rows and private configuration
stay encrypted on the VPS outside web roots. No new privileges are granted.

After preparation, `clean-switch.php --review <candidate>` fingerprints the sealed
trees, original prepared receipt and actual fresh restore receipt. It publishes
an UNSIGNED private review. It does not approve or switch anything.

One explicit owner decision must name the reviewed tool commit and candidate.
The agent records the actual decision, identity, reference and time privately in
`switch-approval-private.json`, bound to the exact review SHA. This is an operator
authorization record, not an invented institutional signature. No additional Git
GO commit is needed merely to restate that decision. `--execute` refuses absent,
unsigned, changed, future-dated or mismatched decisions before production changes.

The approved switch takes the execution lock, verifies live row digests against
the post-DDL snapshot and checks configuration/tree drift. It retains the old code
separately, replaces application code and only exact generated dependency/build
directories, preserving existing `.env*`, storage, uploads, public/storage and ACME.
This is a controlled replacement under the write fence, not an atomic multi-site
filesystem transaction. The review pins every unmanaged source file by exact path and SHA-256. After verified old-code preservation, these files are retained again as private non-executable archives outside web roots and removed from live code only during the approved switch. Persistent files remain excluded and untouched. Changed, linked or unpreserved files block the switch. Each unsigned review is versioned by tool commit; prior reviews are retained unchanged. Shared PHP-FPM, Cron and
Deal are never stopped or reloaded. Only SULB Frontend is restarted. The reviewed
natural OPcache refresh policy and existing readiness/fence tools remain mandatory.

Fence release is last, after content/build checks and fenced HTTPS readiness.
Failure retains maintenance and exclusion. `--rollback-code` is covered by the
explicit code-only rollback decision, verifies the retained code fingerprint and
restores code ONLY while still fenced. It never restores an older production DB
or unlocks writers. New deployment attempts are not silently replayed after failure.

After successful official release, verify public API/Frontend, authenticated login
with the owner's session, tenant data availability and recent error counts. Do not
claim those acceptance checks from a static HTML/503 response alone.
