#!/usr/bin/env bash
# Prepare only. Never changes service state, maintenance, accounts, schema or active code.
set -Eeuo pipefail
umask 077
APP=bbfdacb4a1bdf2d81daa3d50bcdd23235781ec36
MODE=${1:---plan}
TOOL=${2:-}
if [[ $MODE == --plan ]]; then
  printf 'application=%s\nsteps=export,backend_dependencies,frontend_build,readonly_schema_backup_review\nproduction_activation=NOT_AUTHORIZED\nmigrations=000028,000029_only_after_final_approval\n' "$APP"
  exit 0
fi
[[ $MODE == --prepare ]] || { echo 'update_prepare=BLOCKED reason=PREPARE_ONLY'; exit 78; }
STAGE=CONTEXT
WORK=
trap 's=$?; if ((s)); then printf "update_prepare=BLOCKED stage=%s evidence=%s active_code_changed=false\n" "$STAGE" "$WORK" >&2; fi' EXIT
[[ $EUID == 0 && $TOOL =~ ^[a-f0-9]{40}$ ]]
cd -- /home/sulb-release
[[ $(pwd -P) == /home/sulb-release && $(git rev-parse HEAD) == "$TOOL" && -z $(git status --porcelain) ]]
remote=$(git remote get-url origin); remote=${remote%/}; remote=${remote%.git}
[[ $remote == https://github.com/mptech96/salb ]]
exec 9>/run/sulb-commercial-deploy.lock
flock -n 9
[[ ! -e /run/sulb-release.fence && ! -e /home/mgye-api-sulb/htdocs/api.sulb.mgye.tech/storage/framework/down ]]
BACK=/home/mgye-api-sulb/htdocs/api.sulb.mgye.tech
FRONT=/home/mgye-sulb/htdocs/sulb.mgye.tech
[[ $(realpath -e "$BACK") == "$BACK" && $(realpath -e "$FRONT") == "$FRONT" ]]
NODE=/home/mgye-sulb/.nvm/versions/node/v22.23.2/bin
unset NODE_OPTIONS NEXT_PUBLIC_API_URL SULB_QA_UOM PHP_INI_SCAN_DIR PHPRC
PHP=$(command -v php8.5)
[[ $($PHP -r 'echo PHP_MAJOR_VERSION,".",PHP_MINOR_VERSION;') == 8.5 ]]
[[ $($NODE/node --version) == v22.23.2 ]]
STAGE=EXPORT
if ! git cat-file -e "$APP^{commit}" 2>/dev/null; then git fetch --no-tags origin "$APP"; fi
nonce=$(python3 -c 'import secrets; print(secrets.token_hex(8))')
STAGING=/home/sulb-release-staging
if [[ ! -e $STAGING && ! -L $STAGING ]]; then mkdir -m 700 -- "$STAGING"; fi
[[ -d $STAGING && ! -L $STAGING && $(realpath -e "$STAGING") == "$STAGING" && $(stat -c %u "$STAGING") == 0 ]]
permissions=$(stat -c %a "$STAGING")
(( (8#$permissions & 0022) == 0 ))
WORK=$STAGING/update-$nonce
CANDIDATE=/home/mgye-sulb/.sulb-update-$nonce
mkdir -m 700 -- "$WORK" "$CANDIDATE"
git archive "$APP" backend frontend > "$WORK/source.tar"
tar -xf "$WORK/source.tar" -C "$WORK"
rsync -a -- "$WORK/frontend/" "$CANDIDATE/"
STAGE=BACKEND
python3 ops/sulb-update/support.py backend "$WORK" "$BACK" > "$WORK/backend-private.json"
python3 ops/sulb-update/support.py backend-files > "$WORK/backend-files.txt"
while IFS= read -r file; do "$PHP" -l "$WORK/backend/$file" >> "$WORK/build-private.log" 2>&1; done < "$WORK/backend-files.txt"
mkdir -p "$WORK/backend/storage/framework/"{cache,sessions,views} "$WORK/backend/storage/logs"
STAGE=FRONTEND_ENV
chown -R mgye-sulb:mgye-sulb -- "$CANDIDATE"
python3 ops/sulb-update/support.py frontend-env "$FRONT" "$CANDIDATE" > "$WORK/frontend-env-private.json"
STAGE=FRONTEND_BUILD
for action in ci build; do
  if [[ $action == ci ]]; then args=(ci --no-audit --no-fund); else args=(run build); fi
  (cd -- "$CANDIDATE"; runuser -u mgye-sulb -- /usr/bin/env -i LANG=C.UTF-8 "PATH=$NODE:/usr/local/bin:/usr/bin:/bin" HOME=/home/mgye-sulb "$NODE/npm" "${args[@]}") >> "$WORK/build-private.log" 2>&1
done
STAGE=SAVE_PREPARED_CODE
python3 ops/sulb-update/support.py receipt "$WORK" "$CANDIDATE" "$APP" "$TOOL"
STAGE=READONLY_DATABASE_REVIEW
"$PHP" ops/sulb-update/inspect.php "$WORK" "$TOOL"
printf 'update_prepare=BUILT evidence=%s\nproduction_activation=NOT_AUTHORIZED\nmaintenance_changed=false\nservices_changed=false\nmigrations_executed=0\n' "$WORK"
