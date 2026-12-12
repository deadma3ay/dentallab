"""Run v3 demos from the deployed application root, against that same installation."""
import argparse
import hashlib
from pathlib import Path
import re
import subprocess
from time import monotonic
import urllib.request

import fittings
import mixed_shift
import sample_route
from journal_shift import setup, toggle
from smoke import ORIGIN


def fingerprint():
    digest = hashlib.sha256()
    for path in sorted([*Path("server").glob("*.php"), Path("server/schema.sql"), Path("composer.lock")]):
        digest.update((path.as_posix() + "\0").encode())
        digest.update(hashlib.sha256(path.read_bytes()).digest())
    with urllib.request.urlopen(ORIGIN + "/", timeout=20) as res:
        match = re.search(rb'assets/index-[a-zA-Z0-9_-]+\.js', res.read())
    if not match:
        raise RuntimeError("Could not identify the served application")
    entry = match.group().decode()
    local = (Path("dist") / entry).read_bytes()
    with urllib.request.urlopen(ORIGIN + "/" + entry, timeout=30) as res:
        if local != res.read():
            raise RuntimeError("Served and local builds differ")
    digest.update(local)
    return entry, digest.hexdigest()


def run():
    if not __debug__:
        raise RuntimeError("Python assertions must be enabled")
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--synthetic", action="store_true", required=True,
                        help="Create one temporary journal lab with synthetic orders, accounts and files")
    parser.parse_args()
    version = fingerprint()
    print("Release", *version, flush=True)

    def verify(label, step):
        start = monotonic()
        step()
        if fingerprint() != version:
            raise RuntimeError("Release changed during " + label)
        print(f"PASS {label} ({monotonic()-start:.1f} s)", flush=True)

    def php(name):
        subprocess.run(["php8.5", "tests/" + name + ".php"], check=True)

    # Server tests use their own transactions and do not consume sign-in attempts.
    def cutover():
        for name in ("cutover_month", "trial_history", "finance_period", "accrual", "free_price", "journal_receivers", "journal_adjustments",
                     "journal_navigation", "group_billing", "billing_lookup",
                     "resume_scope", "stock_opening", "piecework", "pilot_observations"):
            php(name)

    verify("Г", cutover)
    f = setup()  # No credentials are loaded from or saved to the owner's demo.
    try:
        def logistics():
            php("branch_visits")
            php("shipment_incidents")
            sample_route.exercise(f)

        verify("А", logistics)

        def production():
            mixed_shift.exercise(f)
            php("task_clock")
            php("purchase_planning")
            php("usage_corrections")
            php("task_supplies")

        verify("Б", production)

        def fitting():
            fittings.exercise(f)
            fittings.digital(f)

        verify("В", fitting)
    finally:
        toggle(f["lab"], False)
    print("PASS А Б В Г", *version)


if __name__ == "__main__":
    run()
