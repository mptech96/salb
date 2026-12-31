# Frontend cleanup deployment — approval required

Production stays on `9a2f691d9d2b5941be36345326d69b48ba8cd89e` until the owner approves the final cleanup commit. This command has **not** been run on VPS.

Reuse the successful Frontend-only tools at immutable commit `692f242ce326011cc2f00ef6cd45df7d2852fa7e`. Application code is independently pinned to the exact approved cleanup SHA; branch HEAD is never deployed implicitly. No new deployment mechanism is introduced.

After approval, replace `APPROVED_FRONTEND_SHA` with the full qualified commit in the final delivery and paste this single Bash block as root:

```bash
bash -s -- APPROVED_FRONTEND_SHA <<'BASH'
set -Eeuo pipefail
umask 077
APP=$1
TOOLS=692f242ce326011cc2f00ef6cd45df7d2852fa7e
[[ $EUID == 0 && $APP =~ ^[0-9a-f]{40}$ ]] || exit 78
cd /home/sulb-release
case "$(git remote get-url origin)" in https://github.com/mptech96/salb|https://github.com/mptech96/salb.git|git@github.com:mptech96/salb.git) ;; *) echo UNEXPECTED_RELEASE_ORIGIN; exit 78;; esac
git fetch --no-tags origin "$APP" "$TOOLS"
git cat-file -e "$APP^{commit}"
git cat-file -e "$TOOLS^{commit}"
PRIVATE_TOOLS=$(mktemp -d /root/sulb-ui-tools.XXXXXXXXXXXX)
git archive "$TOOLS" ops/sulb-rc/deploy-frontend-only.sh ops/sulb-rc/frontend-release-files.py | tar -x -C "$PRIVATE_TOOLS"
bash "$PRIVATE_TOOLS/ops/sulb-rc/deploy-frontend-only.sh" --deploy "$APP"
BASH
```

The existing tool preserves the live environment and unmanaged public files, exports only Frontend, runs locked npm installation/build with existing site Node 22.23.2, probes loopback HTTP and static assets, checks source/environment/service drift, then renames the old domain tree into private `previous` and activates the candidate. Only `sulb-frontend.service` can be stopped/started. It refuses active full-release maintenance/write fences. It neither invokes Backend nor connects to a database or runs migrations. The old trusted 0664 environment repair removes group-write only after descriptor/owner/group/hash checks; it does not alter secret contents.

Success must print `frontend_deploy=PASS`, `frontend_http=200`, `api_readonly_http=200`, `compiled_quick_add=VERIFIED`, and `database_operations=0`. The API check is read-only, not a claim of authenticated production mutation testing. No production test records are created.

Failure after cutover automatically attempts **Frontend-code-only rollback**, retaining the failed tree; failure before cutover leaves the live tree untouched. Keep `private_evidence`, `rollback_directory`, and the exact `rollback_command` printed by the tool. A later owner-requested rollback uses that printed command, verifies deployed build/config drift, and restores only the previous Frontend. There is no database restore path.
