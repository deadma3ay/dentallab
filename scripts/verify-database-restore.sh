#!/bin/sh
set -eu
umask 077

if [ "$#" -ne 2 ]; then
    echo "Usage: sh scripts/verify-database-restore.sh /path/to/pg-server-bin /path/to/schema-source.dump" >&2
    exit 2
fi

project=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
server_bin=$(realpath -- "$1")
archive=$(realpath -- "$2")
php_bin=${PHP_BIN:-php}
test -r "$archive"
for path in initdb pg_ctl postgres; do test -x "$server_bin/$path"; done

work=$(mktemp -d /tmp/dental-restore.XXXXXXXX)
cleanup() {
    if [ -f "$work/data/postmaster.pid" ]; then
        if ! "$server_bin/pg_ctl" -D "$work/data" -m fast -w stop >/dev/null 2>&1; then
            echo "Could not stop the temporary instance. Retained: $work" >&2
            return 1
        fi
    fi
    case "$work" in /tmp/dental-restore.????????) rm -rf -- "$work";; esac
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

mkdir "$work/socket" "$work/private"
set -- --encoding=UTF8 --locale=C --auth-local=trust --auth-host=reject
"$server_bin/initdb" -D "$work/data" --username=restore_qa "$@" >"$work/init.log"
server_options="-c listen_addresses='' -k $work/socket -p 5432"
"$server_bin/pg_ctl" -D "$work/data" -l "$work/server.log" -o "$server_options" -w start >/dev/null

# These clients connect only to this run's private socket.
unset PGHOST PGHOSTADDR PGPORT PGDATABASE PGUSER PGSERVICE PGSERVICEFILE PGOPTIONS PGPASSFILE PGPASSWORD
PGHOST="$work/socket"; PGPORT=5432; PGUSER=restore_qa
export PGHOST PGPORT PGUSER
psql -X -v ON_ERROR_STOP=1 -d postgres -q <<'SQL'
CREATE DATABASE fixture;
CREATE DATABASE restored;
SQL
pg_restore --schema-only --no-owner --no-acl --single-transaction --exit-on-error -d fixture "$archive"
psql -X -v ON_ERROR_STOP=1 --single-transaction -d fixture -q -f "$project/tests/restore-fixture.sql"

# Run the regular application backup entry point with a private test configuration.
cp "$project/server/admin.php" "$project/server/core.php" "$work/"
cat >"$work/private/database.php" <<PHP
<?php
return [
    'dsn' => 'pgsql:host=$work/socket;port=5432;dbname=fixture',
    'host' => '$work/socket',
    'database' => 'fixture',
    'user' => 'restore_qa',
    'password' => '',
];
PHP
"$php_bin" "$work/admin.php" backup
set -- "$work/private/backups/"*.dump
test "$#" -eq 1
pg_restore --no-owner --no-acl --single-transaction --exit-on-error -d restored "$1"

fingerprint() {
    psql -X -v ON_ERROR_STOP=1 -At -d "$1" -f "$project/tests/restore-verify.sql"
}
before=$(fingerprint fixture)
after=$(fingerprint restored)
test -n "$before"
test "$before" = "$after"
echo "Restored database matches the synthetic source across orders, documents, payments and stock."
