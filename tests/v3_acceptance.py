"""Run Dental v3 from the deployed root. Choose the database mode explicitly."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import sys
from time import monotonic
import urllib.request


def server_digest():
    digest = hashlib.sha256()
    for path in sorted([*Path("server").glob("*.php"), Path("server/schema.sql"), Path("composer.lock")]):
        digest.update((path.as_posix() + "\0").encode())
        digest.update(hashlib.sha256(path.read_bytes()).digest())
    return digest


def fingerprint():
    # smoke binds its origin at import. Never import it with the public URL
    # in the process running the disposable CGI clients.
    from smoke import ORIGIN
    digest = server_digest()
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


def deployed_probe(root):
    # The disposable cluster intercepts all HTTP in its process. Use a
    # separate read-only probe for the two public assets after each step.
    env = {k: os.environ[k] for k in ("PATH","DENTAL_TEST_ORIGIN","DENTAL_TEST_ADDRESS") if k in os.environ}
    env["PYTHONPATH"] = str(Path(__file__).resolve().parent)

    def check():
        cmd = [sys.executable, "-B", "-c", "from v3_acceptance import fingerprint; print(*fingerprint())"]
        entry, sha = subprocess.check_output(cmd, cwd=root, env=env, text=True, timeout=50).split()
        return entry, sha
    return check


def scanner_paths(root):
    # Only paths to the local scanner are needed. Do not copy private
    # configuration files, application credentials or customer attachments.
    cmd = 'require "server/cad-health.php"; echo json_encode(cadLocalState()[0]);'
    settings = json.loads(subprocess.check_output(["php8.5","-r",cmd], cwd=root))
    if not settings:
        raise RuntimeError("Local CAD scanner or up-to-date signatures unavailable")
    lines = []
    for key in ("binary","certs","database","library_path"):
        path = (root / settings[key]).resolve(strict=True)
        if not path.is_relative_to((root / "tooling").resolve(strict=True)) or any(c in str(path) for c in '"$\r\n'):
            raise RuntimeError("Invalid local CAD scanner path")
        if key == "binary" and path.name != "clamscan":
            raise RuntimeError("The isolated acceptance run requires ClamAV")
        lines.append(f'{key}="{path}"\n')
    return "".join(lines)


def scenarios(verify):
    import fittings
    import journal_shift
    import mixed_shift
    import sample_route

    def php(name):
        subprocess.run(["php8.5", "tests/" + name + ".php"], check=True)

    # Server tests use their own transactions and do not consume sign-in attempts.
    def cutover():
        for name in ("cutover_month", "trial_history", "finance_period", "accrual", "free_price", "journal_receivers", "journal_adjustments",
                     "journal_navigation", "group_billing", "billing_lookup",
                     "resume_scope", "stock_opening", "piecework", "pilot_observations"):
            php(name)

    verify("Г", cutover)
    f = journal_shift.setup()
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
        journal_shift.toggle(f["lab"], False)


def isolated(root, pg, version, verify):
    import v3_blockers as peer

    config = scanner_paths(root)
    with peer.temporary_cluster(pg) as work:
        import smoke
        if smoke.ORIGIN != peer.ORIGIN or Path.cwd() != work:
            raise RuntimeError("Expected disposable API and working directory")
        # Bind the actual copied server, schema and deployed dependencies to
        # the release before the first registration or synthetic upload.
        Path("composer.lock").write_bytes((root / "composer.lock").read_bytes())
        digest = server_digest()
        digest.update((root / "dist" / version[0]).read_bytes())
        if digest.hexdigest() != version[1]:
            raise RuntimeError("Disposable server and deployed version differ")
        with Path("server/private/cad-scanner.ini").open("x") as handle:
            handle.write(config)
        peer.run("php8.5","-r",'require "server/cad-health.php"; if (!cadScannerConfig()) exit(1);')
        import journal_shift
        peer.run("createdb","--template=baseline","test_issuing")
        peer.configure("test_issuing")
        verify("Смена", lambda: journal_shift.main(receipt_plan=True))
        peer.configure("baseline")
        scenarios(verify)


def run():
    if not __debug__:
        raise RuntimeError("Python assertions must be enabled")
    parser = argparse.ArgumentParser(description=__doc__)
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument("--synthetic", action="store_true", help="Write synthetic records on the configured deployment")
    mode.add_argument("--isolated", action="store_true", help="Run the shift and four demos in disposable PostgreSQL")
    parser.add_argument("--pg-bin", type=Path, help="Local PostgreSQL server tools for --isolated")
    args = parser.parse_args()
    if args.isolated != bool(args.pg_bin):
        parser.error("--isolated requires --pg-bin, --synthetic must omit it")
    root = Path.cwd()
    probe = deployed_probe(root) if args.isolated else fingerprint
    report = {"mode":"isolated" if args.isolated else "synthetic", "steps":[], "ok":False, "stage":"release"}
    start = monotonic()

    def verify(label, step):
        report["stage"] = label
        before = monotonic()
        step()
        if probe() != version:
            raise RuntimeError("Release changed during " + label)
        elapsed = round(monotonic()-before, 2)
        report["steps"].append({"name":label, "seconds":elapsed})
        print(f"PASS {label} ({elapsed:.2f} s)", flush=True)

    try:
        version = probe()
        report.update(entry=version[0], sha256=version[1], stage="setup")
        print("Release", *version, flush=True)
        if args.isolated:
            isolated(root, args.pg_bin, version, verify)
        else:
            scenarios(verify)
        report["stage"] = "final"
        if probe() != version:
            raise RuntimeError("Release changed during cleanup")
        report.update(ok=True, stage="done")
        print("PASS А Б В Г", *version)
    finally:
        report["seconds"] = round(monotonic()-start, 2)
        print("DENTAL_V3_RESULT", json.dumps(report, ensure_ascii=False), flush=True)


if __name__ == "__main__":
    run()
