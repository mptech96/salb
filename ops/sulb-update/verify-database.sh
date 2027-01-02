#!/usr/bin/env bash
# Existing build only: one current DB snapshot, isolated restore and exactly two clone migrations.
set -Eeuo pipefail
umask 077
trap 's=$?; if ((s)); then echo "database_qualification=BLOCKED exit=$s production_activation=NOT_AUTHORIZED" >&2; fi' EXIT
[[ $EUID == 0 && ($# == 2 || $# == 3) && $2 =~ ^[a-f0-9]{40}$ ]]
cd -- /home/sulb-release
[[ $(pwd -P) == /home/sulb-release && $(git rev-parse HEAD) == "$2" && -z $(git status --porcelain) ]]
remote=$(git remote get-url origin); remote=${remote%/}; remote=${remote%.git}
[[ $remote == https://github.com/mptech96/salb ]]
exec 9>/run/sulb-commercial-deploy.lock
flock -n 9
[[ ! -e /run/sulb-release.fence && ! -e /home/mgye-api-sulb/htdocs/api.sulb.mgye.tech/storage/framework/down ]]
[[ $(php8.5 -r 'echo PHP_MAJOR_VERSION,".",PHP_MINOR_VERSION;') == 8.5 ]]
unset PHPRC PHP_INI_SCAN_DIR
python3 ops/sulb-update/database-verify.py "$@"
