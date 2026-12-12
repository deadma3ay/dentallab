#!/bin/sh
set -eu
umask 077

app=$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)
cd "$app"
runtime="$app/tooling/clamav"
scanner="$runtime/root/usr/local"
storage="$app/server/private/cad"

mkdir -p "$storage"
exec 9>>"$storage/scan.lock"
/usr/bin/flock -w 60 9

log=$(mktemp "$runtime/freshclam.XXXXXX")
trap 'rm -f -- "$log"' EXIT
status=0
{
    date -Is
    LD_LIBRARY_PATH="$scanner/lib" CVD_CERTS_DIR="$scanner/etc/certs" \
        /usr/bin/timeout --kill-after=10s 10m \
        "$scanner/bin/freshclam" --config-file="$runtime/freshclam.conf" || status=$?
} >"$log" 2>&1
mv -- "$log" "$runtime/last-update.log"
exit "$status"
