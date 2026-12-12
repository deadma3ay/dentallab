#!/bin/sh
set -eu
umask 077

if [ "$#" -ne 4 ]; then
    echo "Usage: sh scripts/recover-lab-backup.sh /path/to/pg-server-bin /path/to/bundle lab-uuid /path/to/new-bundle" >&2
    exit 2
fi

project=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
server_bin=$(realpath -- "$1")
source=$(realpath -- "$2")
lab=$3
parent=$(realpath -- "$(dirname -- "$4")")
name=$(basename -- "$4")
target="$parent/$name"
php_bin=${PHP_BIN:-php}
printf '%s\n' "$lab" | grep -Eq '^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$'
test -d "$parent"
test ! -e "$target"
test ! -L "$target"
for path in initdb pg_ctl postgres; do test -x "$server_bin/$path"; done

"$php_bin" "$project/server/admin.php" verify-bundle "$source"
work=$(mktemp -d /tmp/dental-lab-recover.XXXXXXXX)
stage=
cleanup() {
    if [ -f "$work/data/postmaster.pid" ]; then
        if ! "$server_bin/pg_ctl" -D "$work/data" -m fast -w stop >/dev/null 2>&1; then
            echo "Could not stop the temporary instance. Retained: $work" >&2
            return 1
        fi
    fi
    case "$work" in /tmp/dental-lab-recover.????????) rm -rf -- "$work";; esac
    case "$stage" in "$parent"/.dental-lab-recover.????????) rm -rf -- "$stage";; esac
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
stage=$(mktemp -d "$parent/.dental-lab-recover.XXXXXXXX")

mkdir "$work/socket"
"$server_bin/initdb" -D "$work/data" --username=recovery --encoding=UTF8 --locale=C --auth-local=trust --auth-host=reject >"$work/init.log"
"$server_bin/pg_ctl" -D "$work/data" -l "$work/server.log" -o "-c listen_addresses='' -k $work/socket -p 5432" -w start >/dev/null
unset PGHOST PGHOSTADDR PGPORT PGDATABASE PGUSER PGSERVICE PGSERVICEFILE PGOPTIONS PGPASSFILE PGPASSWORD
PGHOST="$work/socket"; PGPORT=5432; PGUSER=recovery
export PGHOST PGPORT PGUSER
createdb --no-password lab_recovery

pg_restore --no-owner --no-acl --single-transaction --exit-on-error --section=pre-data --section=data -d lab_recovery "$source/database.dump"
psql -X -v ON_ERROR_STOP=1 -v "lab=$lab" --single-transaction -d lab_recovery -q -f "$project/scripts/scope-recovery.sql" >/dev/null
# PostgreSQL checks the remaining relationships while adding the archived foreign keys.
pg_restore --no-owner --no-acl --single-transaction --exit-on-error --section=post-data -d lab_recovery "$source/database.dump"
pg_dump --no-password --format=custom --dbname=lab_recovery --file="$stage/database.dump"
psql -X -v ON_ERROR_STOP=1 -At -d lab_recovery -c \
    "SELECT COALESCE(json_agg(row_to_json(c)), '[]') FROM (SELECT lab_id,id,bytes,sha256 FROM cad_versions ORDER BY id) c" \
    >"$work/cad.json"
"$php_bin" "$project/scripts/recovery-bundle-files.php" "$source" "$stage" "$lab" "$work/cad.json"

# The target may have appeared while recovery was running.
mv -T -n -- "$stage" "$target"
test ! -e "$stage"
printf 'Recovered laboratory bundle: %s\n' "$target"
