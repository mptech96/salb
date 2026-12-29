#!/usr/bin/env bash
# Frontend-only rollout. Source approval is intentionally independent of later lint commits.
set -Eeuo pipefail
umask 077
SOURCE=ac85c56d2f8022eb11c2ff3bd8a3e4c11d83a692
LIVE=/home/mgye-sulb/htdocs/sulb.mgye.tech
REPO=/home/sulb-release
NODEBIN=/home/mgye-sulb/.nvm/versions/node/v22.23.2/bin
SERVICE=sulb-frontend.service
ROOT=/home/mgye-sulb
TOOLS=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
HELPER=$TOOLS/frontend-release-files.py
STEP=CONTEXT WORK= PROBE= MOVED=0 NEW_LIVE=0 CUTOVER=0 OK=0
unit_op(){ [[ $1 == start || $1 == stop ]] && [[ $2 == "$SERVICE" ]] || return 78; systemctl "$1" "$2"; }
service_check(){
 [[ $(systemctl show "$SERVICE" -p User --value) == mgye-sulb ]] || return 78
 [[ $(systemctl show "$SERVICE" -p WorkingDirectory --value) == "$LIVE" ]] || return 78
 [[ -n $(systemctl show "$SERVICE" -p ExecStart --value) ]] || return 78
}
no_fence(){ [[ ! -e /run/sulb-release.fence && ! -L /run/sulb-release.fence && ! -e /home/mgye-api-sulb/htdocs/api.sulb.mgye.tech/storage/framework/down ]]; }
http_ok(){ [[ $(curl -sS --max-time 20 -H 'Cache-Control: no-cache' -o "$2" -w '%{http_code}' "$1") == 200 ]]; }
probe_stop(){ if [[ -n $PROBE ]]; then kill -TERM -- "-$PROBE" 2>/dev/null || true; wait "$PROBE" 2>/dev/null || true; PROBE=; fi; }
restore_old(){
 unit_op stop "$SERVICE" || return
 if [[ $MOVED == 1 ]]; then
   if [[ $NEW_LIVE == 1 ]]; then [[ -d $LIVE && ! -L $LIVE && ! -e $WORK/failed ]] || return 78; mv -T -- "$LIVE" "$WORK/failed" || return; NEW_LIVE=0; fi
   [[ ! -e $LIVE && -d $WORK/previous && ! -L $WORK/previous ]] || return 78
   mv -T -- "$WORK/previous" "$LIVE" || return; MOVED=0
 fi
 unit_op start "$SERVICE" || return
 systemctl is-active --quiet "$SERVICE" && http_ok https://sulb.mgye.tech/login "$WORK/rollback-http-private.html"
}
finish(){
 local status=$?; trap - EXIT INT TERM; probe_stop
 if [[ $OK != 1 ]]; then
   printf 'frontend_deploy=BLOCKED stage=%s\n' "$STEP"
   if [[ $CUTOVER == 1 ]]; then
     if restore_old; then printf 'frontend_rollback=RESTORED_PREVIOUS_CODE\n'; else printf 'frontend_rollback=BLOCKED_RETAIN_BOTH_TREES\n'; fi
   fi
   [[ -z $WORK ]] || printf 'private_evidence=%s\n' "$WORK"
   exit "${status:-78}"
 fi
}
main(){
 [[ $EUID == 0 && $# == 2 && $1 == --deploy && $2 == "$SOURCE" ]] || { echo UI_EXACT_SOURCE_APPROVAL_REQUIRED; exit 78; }
 for cmd in git python3 tar runuser systemctl curl flock mktemp mv setsid timeout sha256sum getent cp cmp stat realpath id cut grep chmod chgrp chown mkdir date journalctl; do command -v "$cmd" >/dev/null || { echo "UI_MISSING_COMMAND=$cmd"; exit 78; }; done
 [[ -x $NODEBIN/node && -x $NODEBIN/npm && -f $HELPER && ! -L $HELPER ]] || { echo UI_EXISTING_NODE_AND_HELPER_REQUIRED; exit 78; }
 [[ $(realpath -e "$LIVE") == "$LIVE" && $(realpath -e "$ROOT") == "$ROOT" && $(realpath -e "$REPO") == "$REPO" ]] || { echo UI_CANONICAL_DOMAIN_PATH_REQUIRED; exit 78; }
 exec 9>/run/lock/sulb-frontend-only.lock; flock -n 9 || { echo UI_OTHER_FRONTEND_DEPLOY_ACTIVE; exit 78; }
 trap finish EXIT; trap 'exit 130' INT TERM
 STEP=SERVICE_SCOPE; service_check; no_fence; systemctl is-active --quiet "$SERVICE"
 UID_WEB=$(id -u mgye-sulb); GID_WEB=$(id -g mgye-sulb); HOME_WEB=$(getent passwd mgye-sulb | cut -d: -f6)
 [[ $HOME_WEB == "$ROOT" && $(stat -c %d "$LIVE") == "$(stat -c %d "$ROOT")" ]]
 [[ -d $LIVE/.next && ! -L $LIVE/.next ]]
 STEP=DISK_HEADROOM
 python3 -c 'import shutil,sys;sys.exit(0 if shutil.disk_usage("/home").free>=4294967296 else 78)'
 git -C "$REPO" cat-file -e "$SOURCE^{commit}"
 WORK=$(mktemp -d "$ROOT/sulb-ui-deploy.XXXXXXXXXXXX"); chmod 0710 "$WORK"; chgrp "$GID_WEB" "$WORK"
 cp -- "${BASH_SOURCE[0]}" "$HELPER" "$WORK/"; chmod 0600 "$WORK"/deploy-frontend-only.sh "$WORK"/frontend-release-files.py
 systemctl cat "$SERVICE" > "$WORK/service-private.txt"; sha256sum "$WORK/service-private.txt" > "$WORK/service-private.sha256"
 mkdir "$WORK/candidate" "$WORK/.npm"; chown "$UID_WEB:$GID_WEB" "$WORK/.npm"
 STEP=EXPORT_PINNED_FRONTEND
 git -C "$REPO" archive "$SOURCE" frontend | tar -x -C "$WORK/candidate" --strip-components=1 --exclude='frontend/tests' --exclude='frontend/docs' --exclude='frontend/AGENTS.md'
 python3 "$HELPER" stage "$REPO" "$SOURCE" "$LIVE" "$WORK" "$UID_WEB" "$GID_WEB"
 RUN=(runuser -u mgye-sulb -- env -i "HOME=$HOME_WEB" "PATH=$NODEBIN:/usr/bin:/bin" "npm_config_cache=$WORK/.npm" NEXT_TELEMETRY_DISABLED=1 NEXT_PUBLIC_API_URL=https://api.sulb.mgye.tech/api)
 STEP=LOCKED_FRONTEND_BUILD
 (cd "$WORK/candidate"; "${RUN[@]}" "$NODEBIN/npm" ci --include=dev --no-audit --no-fund; "${RUN[@]}" "$NODEBIN/npm" run build) > "$WORK/build-private.log" 2>&1
 python3 "$HELPER" check "$WORK" "$WORK/candidate"
 [[ -s $WORK/candidate/.next/BUILD_ID ]]
 python3 "$HELPER" seal "$WORK/candidate" "$UID_WEB" "$GID_WEB"
 STEP=PRIVATE_HTTP_PROBE
 PORT=$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')
 (cd "$WORK/candidate"; exec setsid timeout --kill-after=5 120 "${RUN[@]}" "$NODEBIN/node" node_modules/next/dist/bin/next start --hostname 127.0.0.1 --port "$PORT") > "$WORK/probe-private.log" 2>&1 & PROBE=$!
 READY=0; for _ in {1..45}; do if http_ok "http://127.0.0.1:$PORT/shipments" "$WORK/probe-private.html"; then READY=1; break; fi; kill -0 "$PROBE" 2>/dev/null || break; sleep 1; done
 [[ $READY == 1 ]]; python3 "$HELPER" assets "$WORK/candidate" "$WORK/probe-private.html" "http://127.0.0.1:$PORT"; probe_stop
 STEP=PRE_CUTOVER_DRIFT_CHECK
 service_check; no_fence; systemctl cat "$SERVICE" > "$WORK/service-current-private.txt"; cmp -s "$WORK/service-private.txt" "$WORK/service-current-private.txt"
 python3 "$HELPER" old-check "$WORK" "$LIVE"
 [[ $(cat "$LIVE/.next/BUILD_ID") == "$(python3 -c 'import json,sys;print(json.load(open(sys.argv[1]))["old_build_id"])' "$WORK/files-private.json")" ]]
 STEP=FRONTEND_ONLY_SWITCH; CUTOVER=1; STARTED=$(date +%s); unit_op stop "$SERVICE"
 python3 "$HELPER" old-check "$WORK" "$LIVE"
 mv -T -- "$LIVE" "$WORK/previous"; MOVED=1
 mv -T -- "$WORK/candidate" "$LIVE"; NEW_LIVE=1
 unit_op start "$SERVICE"
 STEP=LIVE_HTTP_AND_ASSET_CHECK
 READY=0; for _ in {1..30}; do if systemctl is-active --quiet "$SERVICE" && http_ok https://sulb.mgye.tech/shipments "$WORK/live-private.html"; then READY=1; break; fi; sleep 1; done
 [[ $READY == 1 ]]; python3 "$HELPER" assets "$LIVE" "$WORK/live-private.html" https://sulb.mgye.tech
 http_ok https://api.sulb.mgye.tech/api/test "$WORK/api-readonly-private.json"
 journalctl -u "$SERVICE" --since "@$STARTED" --no-pager -o cat > "$WORK/runtime-private.log"
 if grep -Eiq 'MODULE_NOT_FOUND|EADDRINUSE|uncaughtException|unhandledRejection|FATAL ERROR' "$WORK/runtime-private.log"; then exit 78; fi
 python3 "$HELPER" check "$WORK" "$LIVE"
 cat "$LIVE/.next/BUILD_ID" > "$WORK/deployed-build-id.txt"
 printf '%s\n' "$SOURCE" > "$WORK/deployed-commit.txt"; chmod 0700 "$WORK"; OK=1
 printf 'rollback_command=bash %q --rollback %q\n' "$WORK/deploy-frontend-only.sh" "$WORK"
 printf 'frontend_deploy=PASS\nsource_commit=%s\nfrontend_http=200\napi_readonly_http=200\ncompiled_quick_add=VERIFIED\nrollback_directory=%s/previous\nprivate_evidence=%s\ndatabase_operations=0\n' "$SOURCE" "$WORK" "$WORK"
}
rollback_main(){
 [[ $EUID == 0 && $# == 2 && $1 == --rollback && $2 =~ ^/home/mgye-sulb/sulb-ui-deploy\.[a-zA-Z0-9]{12}$ ]] || { echo UI_REVIEWED_ROLLBACK_PATH_REQUIRED; exit 78; }
 [[ ! -L $LIVE && $(realpath -e "$LIVE") == "$LIVE" ]] || { echo UI_CANONICAL_DOMAIN_PATH_REQUIRED; exit 78; }
 WORK=$2; [[ $(realpath -e "$WORK") == "$WORK" && $(stat -c %u "$WORK") == 0 && $(stat -c %a "$WORK") == 700 ]]
 [[ -d $WORK/previous && ! -L $WORK/previous && $(cat "$WORK/deployed-commit.txt") == "$SOURCE" ]]
 [[ $(cat "$LIVE/.next/BUILD_ID") == "$(cat "$WORK/deployed-build-id.txt")" ]]
 exec 9>/run/lock/sulb-frontend-only.lock; flock -n 9
 trap finish EXIT; trap 'exit 130' INT TERM
 STEP=ROLLBACK_PRECHECK; service_check; no_fence
 systemctl cat "$SERVICE" > "$WORK/service-rollback-current-private.txt"; cmp -s "$WORK/service-private.txt" "$WORK/service-rollback-current-private.txt"
 python3 "$HELPER" check "$WORK" "$LIVE"
 CUTOVER=1; MOVED=1; NEW_LIVE=1; STEP=RESTORE_PREVIOUS_FRONTEND; restore_old
 OK=1; printf 'frontend_rollback=PASS\ndatabase_operations=0\nprivate_evidence=%s\n' "$WORK"
}
if [[ ${BASH_SOURCE[0]} == "$0" ]]; then
 if [[ ${1:-} == --rollback ]]; then rollback_main "$@"; else main "$@"; fi
fi
