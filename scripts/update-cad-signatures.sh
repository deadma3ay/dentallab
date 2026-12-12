#!/bin/sh
set -eu
umask 077
cd "$(dirname -- "$0")/.."
exec /usr/bin/timeout --kill-after=10s 12m /usr/bin/python3 -I -B scripts/cad_signatures.py "$@" >> tooling/clamav/updates.log 2>&1
