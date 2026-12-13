"""Disposable PostgreSQL 16 journal workload. No network listener or live settings."""
import argparse
import json
import math
import os
from pathlib import Path
import secrets
import subprocess
import threading
import time
import urllib.parse
from concurrent.futures import ThreadPoolExecutor
from v3_blockers import temporary_cluster, run, configure, ORIGIN


def report(name, values, first=None):
    ordered = sorted(values)
    n = len(ordered)
    print(json.dumps(dict(test=name, n=n, first_ms=first, median=ordered[math.ceil(0.5*n)-1],
                          p95=ordered[math.ceil(0.95*n)-1], max=ordered[-1])), flush=True)


def burst():
    # All clients start at a barrier. The worker pool limits CPU and memory
    # pressure on shared hardware. Count queue time separately from PHP reads.
    barrier = threading.Barrier(30, timeout=30)
    slots = threading.Semaphore(4)

    def request(n):
        barrier.wait()
        start = time.monotonic()
        with slots:
            data = run("php8.5", "tests/journal_scale.php", "read", str(n), stdout=subprocess.PIPE, timeout=20)
        name, duration = json.loads(data.stdout)
        return name, duration, round(1000*(time.monotonic()-start), 2)

    with ThreadPoolExecutor(max_workers=30) as clients:
        results = list(clients.map(request, range(1, 31)))
    assert len(results) == 30
    report("burst-30-service", [r[1] for r in results])
    report("burst-30-including-queue", [r[2] for r in results])


def cgi_series(samples, secret):
    # smoke.Client is loaded after the environment and temporary socket are set.
    from smoke import Client, ORIGIN as client_origin
    assert client_origin == ORIGIN == "https://dental.invalid"
    for role, index in (("owner", 1), ("administrator", 5)):
        client = Client()
        assert not client.session()
        client.request("login", dict(email=f"qa1-{index}@example.test", password=secret))
        account = client.session()
        assert account["role"] == role and account["journal"]
        record = client.request("journal", filter="all", q="DL-09999")["rows"][0]
        for label, params, count in [
                ("journal", {}, 2800 if role == "owner" else 2000),
                ("code", dict(filter="all", q="DL-09999"), 1),
                ("clinic", dict(filter="all", q="клиника 023"), 100),
                ("card", dict(id=record["id"]), None)]:
            url = ORIGIN+"/api.php?"+urllib.parse.urlencode(dict(action="journal", **params))
            times = []
            for attempt in range(samples+1):
                with client.http.open(url, timeout=15) as result:
                    data = json.loads(result.read())
                    duration = float(result.headers["Server-Timing"].split("dur=")[1])
                    assert result.status == 200 and (
                        data["number"] == 9999 if count is None else data["count"] == count)
                    if role == "administrator":
                        assert "debt" not in data and "balance" not in data
                    if not attempt:
                        first = duration
                    else:
                        times.append(duration)
            report("api-"+role+"-"+label, times, first)


def workload_series(samples, secret):
    from smoke import Client, ORIGIN as client_origin
    assert client_origin == ORIGIN == "https://dental.invalid"
    admin = Client()
    assert not admin.session()
    admin.request("login", dict(email="qa1-5@example.test", password=secret))
    assert admin.session()["role"] == "administrator"
    times = []
    for n in range(samples + 1):
        with admin.http.open(ORIGIN + "/api.php?action=orders&workload=1", timeout=18) as res:
            data = json.loads(res.read())
            ms = float(res.headers["Server-Timing"].split("dur=")[1])
            assert res.status == 200 and len(data) == 1
            r = data[0]
            assert r["tasks"] == 6000 and r["orders"] == 1500 and r["remaining"] == 60000 and not r["unknown"]
            if not n:
                first = ms
                print("Verified 6000 open tasks, 1500 orders and 60000 minutes of work. First ms", ms)
            else:
                times.append(ms)
    report("administrator-workload-ms", times, first)
    for endpoint, size in (("orders", 20), ("journal", 30)):
        p = admin.request(endpoint, worker=r["worker"], assignment="assigned")
        assert p["count"] == 1500 and len(p["rows"]) == size
        print("PASS", endpoint, p["count"], "orders, page 1", len(p["rows"]))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--pg-bin", required=True, type=Path)
    parser.add_argument("--samples", type=int, default=3, choices=range(1, 41))
    parser.add_argument("--explain", action="store_true")
    parser.add_argument("--plan", type=Path)
    parser.add_argument("--api", action="store_true", help="Check authenticated API Server-Timing on private CGI")
    parser.add_argument("--workload", action="store_true", help="Measure the technician list and verify both drill-downs only")
    parser.add_argument("--waits", action="store_true", help="Seed 1500 waiting orders with 500 overdue reminders")
    parser.add_argument("--burst", action="store_true", help="One simultaneous burst of 30 synthetic clients, four workers")
    args = parser.parse_args()
    plan = args.plan.resolve() if args.plan else None
    with temporary_cluster(args.pg_bin):
        run("createdb", "--template=baseline", "test_journal_scale")
        configure("test_journal_scale")
        os.environ["PGDATABASE"] = "test_journal_scale"
        if args.waits:
            os.environ["DENTAL_SCALE_WAITS"] = "1"
        os.environ["PGOPTIONS"] = "-c statement_timeout=12000 -c max_parallel_workers_per_gather=0"
        secret = secrets.token_urlsafe(34)
        run("php8.5", "tests/journal_scale.php", "seed", timeout=100,
            env=dict(os.environ, DENTAL_SCALE_SESSION=secret))
        run("vacuumdb", "-q", "--analyze", "--jobs=1", "test_journal_scale", timeout=80)
        if args.workload:
            workload_series(args.samples, secret)
            return
        if args.explain:
            run("php8.5", "tests/journal_scale.php", "plan", timeout=60)
            if plan:
                plan.write_bytes(Path("plan.json").read_bytes())
        run("php8.5", "tests/journal_scale.php", "sample", str(args.samples), timeout=180)
        if args.api:
            cgi_series(args.samples, secret)
        if args.burst:
            burst()


if __name__ == "__main__":
    main()
