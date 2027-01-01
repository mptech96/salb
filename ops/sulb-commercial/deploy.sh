#!/usr/bin/env bash
# One coordinated entry. --qualify has no production schema/account/service changes.
set -Eeuo pipefail
umask 077
MODE=${1:---qualify}
TOOL=${2:-}
APP=bbfdacb4a1bdf2d81daa3d50bcdd23235781ec36
fail(){ printf 'commercial_deploy=BLOCKED reason=%s\n' "$1" >&2; exit 78; }
[[ $EUID == 0 ]] || fail ROOT_REQUIRED
[[ $MODE == --qualify || $MODE == --execute ]] || fail EXPLICIT_MODE_REQUIRED
[[ $TOOL =~ ^[a-f0-9]{40}$ ]] || fail EXACT_TOOL_COMMIT_REQUIRED
cd -- /home/sulb-release
[[ $(pwd -P) == /home/sulb-release ]] || fail CANONICAL_RELEASE_ROOT_REQUIRED
[[ $(git rev-parse HEAD) == "$TOOL" ]] || fail TOOL_COMMIT_MISMATCH
[[ -z $(git status --porcelain) ]] || fail DIRTY_RELEASE_CHECKOUT
if [[ $MODE == --execute ]]; then
  [[ ${SULB_COMMERCIAL_OWNER_APPROVAL:-} == "$APP:$TOOL" ]] || fail FINAL_OWNER_APPROVAL_REQUIRED
fi
if ! RESULT=$(python3 ops/sulb-commercial/deploy.py --qualify); then
  printf '%s\n' "$RESULT" >&2
  fail QUALIFICATION_BLOCKED
fi
printf '%s\n' "$RESULT"
QUALIFICATION=$(printf '%s' "$RESULT" | python3 -c 'import json,sys; r=json.load(sys.stdin); assert r.get("commercial_qualification")=="PASS"; print(r["qualification_file"])')
if [[ $MODE == --qualify ]]; then
  printf 'production_execution=NOT_AUTHORIZED qualification_file=%s\n' "$QUALIFICATION"
  exit 0
fi
exec python3 ops/sulb-commercial/deploy.py --execute --qualification "$QUALIFICATION" --owner-approved-app "$APP" --owner-approved-tool "$TOOL"
