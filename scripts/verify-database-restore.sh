#!/bin/sh
set -eu
umask 077

if [ "$#" -lt 1 ] || [ "$#" -gt 2 ]; then
    echo "Usage: sh scripts/verify-database-restore.sh /path/to/pg-server-bin [/path/to/schema-source.dump]" >&2
    exit 2
fi

project=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
server_bin=$(realpath -- "$1")
archive=
if [ "$#" -eq 2 ]; then
    archive=$(realpath -- "$2")
    test -r "$archive"
fi
php_bin=${PHP_BIN:-php}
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
CREATE DATABASE scoped;
SQL
if [ -n "$archive" ]; then
    pg_restore --schema-only --no-owner --no-acl --single-transaction --exit-on-error -d fixture "$archive"
else
    psql -X -v ON_ERROR_STOP=1 --single-transaction -d fixture -q -f "$project/server/schema.sql" >/dev/null
fi
psql -X -v ON_ERROR_STOP=1 --single-transaction -d fixture -q -f "$project/tests/restore-fixture.sql"

# Run the regular application backup entry point with a private test configuration.
# Keep the CLI's dependency tree together, including modules required by notifications.
# Only copy top-level PHP code. The temporary server/private configuration is written below.
cp "$project"/server/*.php "$work/"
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
relative="cad/10000000-0000-4000-8000-000000000001/70000000-0000-4000-8000-000000000002"
other="cad/10000000-0000-4000-8000-000000000002/70000000-0000-4000-8000-000000000004"
mkdir -p "$work/private/$(dirname "$relative")" "$work/private/$(dirname "$other")"
printf 'v 0 0 0\nv 1 0 0\nv 0 1 0\nf 1 2 3\n' >"$work/private/$relative"
cp "$work/private/$relative" "$work/private/$other"
incoming="cad/10000000-0000-4000-8000-000000000001/70000000-0000-4000-8000-000000000006"
cp "$work/private/$relative" "$work/private/$incoming"
printf 'Not referenced by a CAD version' >"$work/private/$(dirname "$relative")/unreferenced"
mesh_bytes=$(wc -c <"$work/private/$relative" | tr -d ' ')
mesh_digest=$(sha256sum "$work/private/$relative" | cut -d ' ' -f 1)
psql -X -v ON_ERROR_STOP=1 -v "mesh_bytes=$mesh_bytes" -v "mesh_digest=$mesh_digest" -d fixture -q <<'SQL'
INSERT INTO scan_messages (id,lab_id,clinic_id,sender,channel,assignment,author_id,manifest) VALUES
    ('71000000-0000-4000-8000-000000000001','10000000-0000-4000-8000-000000000001','20000000-0000-4000-8000-000000000001',
     'Synthetic sender','mail','Pending scan','30000000-0000-4000-8000-000000000001',jsonb_build_array(:'mesh_digest'::text));
INSERT INTO scan_message_keys (lab_id,message_id,channel,source_key)
    SELECT lab_id,id,channel,'sample-mail' FROM scan_messages;
INSERT INTO cad_series (id,lab_id,incoming_id,title,format,current_version)
    SELECT '70000000-0000-4000-8000-000000000005',lab_id,id,'Pending','obj',1 FROM scan_messages;
INSERT INTO cad_versions (id,lab_id,series_id,version,bytes,sha256,author_id) VALUES
    ('70000000-0000-4000-8000-000000000006','10000000-0000-4000-8000-000000000001',
     '70000000-0000-4000-8000-000000000005',1,:'mesh_bytes',:'mesh_digest','30000000-0000-4000-8000-000000000001'),
    ('70000000-0000-4000-8000-000000000002','10000000-0000-4000-8000-000000000001',
     '70000000-0000-4000-8000-000000000001',1,:'mesh_bytes',:'mesh_digest','30000000-0000-4000-8000-000000000001'),
    ('70000000-0000-4000-8000-000000000004','10000000-0000-4000-8000-000000000002',
     '70000000-0000-4000-8000-000000000003',1,:'mesh_bytes',:'mesh_digest','30000000-0000-4000-8000-000000000002');
SQL
"$php_bin" "$work/admin.php" backup-bundle
set -- "$work/private/backups/"dental-*
test "$#" -eq 1
bundle=$1
"$php_bin" "$work/admin.php" verify-bundle "$bundle"
test ! -e "$bundle/$(dirname "$relative")/unreferenced"
pg_restore --no-owner --no-acl --single-transaction --exit-on-error -d restored "$bundle/database.dump"
mkdir -p "$work/restored-storage/$(dirname "$relative")"
cp "$bundle/$relative" "$work/restored-storage/$relative"
cmp "$work/private/$relative" "$work/restored-storage/$relative"
restored_digest=$(psql -X -v ON_ERROR_STOP=1 -At -d restored -c "SELECT sha256 FROM cad_versions WHERE id='70000000-0000-4000-8000-000000000002'")
test "$mesh_digest" = "$restored_digest"

fingerprint() {
    psql -X -v ON_ERROR_STOP=1 -At -d "$1" -f "$project/tests/restore-verify.sql"
}
before=$(fingerprint fixture)
after=$(fingerprint restored)
test -n "$before"
test "$before" = "$after"
PHP_BIN="$php_bin" sh "$project/scripts/recover-lab-backup.sh" "$server_bin" "$bundle" \
    "10000000-0000-4000-8000-000000000001" "$work/scope"
test ! -e "$work/scope/$other"
cmp "$work/scope/$relative" "$work/private/$relative"
cmp "$work/scope/$incoming" "$work/private/$incoming"
cmp "$bundle/$incoming" "$work/private/$incoming"
pg_restore --no-owner --no-acl --single-transaction --exit-on-error -d scoped "$work/scope/database.dump"
psql -X -v ON_ERROR_STOP=1 --single-transaction -d scoped -q -f "$project/tests/restore-lab-verify.sql"
if PHP_BIN="$php_bin" sh "$project/scripts/recover-lab-backup.sh" "$server_bin" "$bundle" \
    "10000000-0000-4000-8000-000000000009" "$work/absent-lab" >"$work/absent.log" 2>&1; then
    echo "A non-existent laboratory was recovered." >&2
    exit 1
fi
grep -q 'Requested lab was not found' "$work/absent.log"
test ! -e "$work/absent-lab"
sed '1s/v 0/v 9/' "$work/private/$relative" >"$bundle/$relative"
if "$php_bin" "$work/admin.php" verify-bundle "$bundle" >"$work/rejected.log" 2>&1; then
    echo "A modified CAD file passed verification." >&2
    exit 1
fi
grep -q 'Backup file is missing or differs from its manifest' "$work/rejected.log"
mv "$work/private/$relative" "$work/missing-mesh"
if "$php_bin" "$work/admin.php" backup-bundle >"$work/missing.log" 2>&1; then
    echo "A bundle without a referenced CAD file was finalized." >&2
    exit 1
fi
grep -q 'Backup file is missing or differs from its manifest' "$work/missing.log"
set -- "$work/private/backups/"dental-*
test "$#" -eq 1
if [ -n "${RECOVERY_QA_COPY:-}" ]; then
    test ! -e "$RECOVERY_QA_COPY"
    test ! -L "$RECOVERY_QA_COPY"
    cp -R -- "$work/scope" "$RECOVERY_QA_COPY"
    "$php_bin" "$work/admin.php" verify-bundle "$RECOVERY_QA_COPY"
fi
echo "Full and tenant recovery verified. Other laboratory data and CAD are excluded from the scoped bundle."
