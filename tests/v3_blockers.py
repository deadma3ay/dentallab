"""Run v3 release checks with the real PHP entry point and disposable PostgreSQL.

No network listener, live database, browser fixture or provider is needed. A
browser UX17 run and lab sign-off are separate. Run this file as a CLI program.
"""
import argparse
import contextlib
import email.parser
import io
import os
from pathlib import Path
import runpy
import secrets
import shutil
import signal
import subprocess
import tempfile
import time
import urllib.parse
import urllib.request
import urllib.response
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
ORIGIN = "https://dental.invalid"
CASES = {
    "invoice_audit.py": "UX-39/40 (invoice payment day, method, exact approval and retries)",
    "subscription-state.test.php": "T19 (one extension per confirmed payment event)",
    "subscription_gate.py": "T20 (expiry while a delivery is in transit)",
    "order_removal.py": "Delete mistaken orders and cancel with a reason",
    "lab_clock.py": "02 (local day, first launch and frozen history)",
    "invoice_bank.py": "02 07 T22 (bank setup, invoice issue and PDF integrity)",
    "finance_rights.py": "02 07 (independent accountant rights, revocation and document scope)",
    "payment_refunds.py": "07 (refund right, overpayment and concurrent writes)",
    "clinic_advances.py": "07 (refund and reversal rights on an advance)",
    "owner_start.py": "02 (owner setup and read-only practice order)",
    "clinic_directory.py": "02 (clinic search and duplicates)",
    "doctor_archive.py": "02 (archive, history and personal access)",
    "clinic_access.py": "02 (clinic access and restoration)",
    "clinic_order_scope.py": "T01 T02 (same number and private attachment in two labs)",
    "incoming_scans.py": "UX 3.2 (scan receipt to order)",
    "clinic_scans.py": "UX 3.2 (submit doctor order with private scan set)",
    "task_scans.py": "06 U04 (technician scans for the assigned operation)",
    "journal_draft.py": "UX17 (draft and pickup)",
    "journal_multi_draft.py": "UX17 (private parallel drafts, version and source)",
    "journal_works.py": "04 (multiple works and sources)",
    "tariff_items.py": "04 (tariff quantities and composition for repairs and kits)",
    "input_rules.py": "04 (catalog permission and per-item source checks)",
    "work_fields.py": "04 (work parameters, incomplete submissions and repeat)",
    "delivery_point.py": "04 05 (independent pickup and final delivery)",
    "journal_repeat.py": "04 (repeat and reprice)",
    "journal_reference.py": "04 (clinic number, distinct cases and competing saves)",
    "readiness_slots.php": "04 (shift capacity and skill validity)",
    "queue_time.py": "06 (remaining time and shared production steps)",
    "production_tags.py": "06 (case, item, package, shared operation and admission)",
    "readiness.py": "04 (readiness and handover)",
    "production_dispatch.py": "06 (technician suggestions and automatic assignment)",
    "production_handover.py": "06 (shift handover, time and shared production)",
    "production_equipment.py": "06 (station use and cost)",
    "material_options.py": "06 (approved material substitutions, stock and rework)",
    "cad_updates.py": "06 (CAD scanner updates and availability)",
    "journal_adjustments.php": "04 (one-time prices and adjustments)",
    "free_price.php": "OR12 OR13",
    "resume_scope.php": "OR12 (archive)",
    "portal_intake.py": "OR12 OR13 PR01",
    "production_intake.php": "06 (ordinary intake, pending routes, legacy timers and quality)",
    "auto_intake.py": "01 U02 (clinic policy, doctor, plan and pickup)",
    "portal_pricing.py": "04 U02 OR13 (portal prices and units)",
    "tooth_pairs.py": "04 U02 (explicit catalogue pairs on the same FDI number)",
    "clarifications.py": "U02 (doctor clarification)",
    "ordinary_inquiry.py": "U02 (ordinary orders, recipient and answers)",
    "order_notes.py": "03 (separate lab notes and clinic messages)",
    "order_waits.php": "03 (order waits)",
    "order_leads.py": "08 (lead technician)",
    "reserve_review.py": "06 (senior material review and revocation)",
    "journal_packing.py": "08 (batch print and packing)",
    "piecework.php": "08 (production and pay)",
    "branch_revision.py": "CR04",
    "branch_visits.php": "CR04 (route)",
    "physical_inputs.py": "LG01 LG04",
    "sample_split.py": "05 LG04 (atomic distribution from a pickup to multiple orders and individual units)",
    "shift_dispatch.py": "LG02",
    "pickup_receipts.py": "05 L1 (doctor pickup, bot delivery and verification)",
    "shift_windows.php": "05 (service duration and windows)",
    "routing_regression.py": "05 (whole day, assigned driver, simulated provider, replan and manual publishing)",
    "routing_scope.py": "05 (partial plan, held visits, stale proposal and full window)",
    "routing_load.py": "05 (vehicle capacity, custody, manual sequence, handoff and calculated plans)",
    "route_solver.php": "05 (local route timings and limits)",
    "route_local.py": "05 (local route, pinned stop and mid-run pickup)",
    "routing_morning.py": "05 (calendar, day opening, local preparation, single notice and opt-out)",
    "dispatcher.py": "05 (dispatcher, independent day planning, publication, role revocation)",
    "routing_reconciliation.py": "05 (missing receipt, retry protection, spending ledger and stale results)",
    "partial_delivery.py": "LG03",
    "quality_rework.py": "PR02",
    "quality_checks.py": "06 (item quality checks and revision)",
    "quality_role.py": "02 06 (controller workspace)",
    "cad-positional.test.php": "06 (controller and technician CAD scope)",
    "cad_scope.php": "03 06 (CAD review by item)",
    "dental_projects.py": "04 06 (DentalCAD proposal and mapping)",
    "project_stock.py": "03 04 06 (DentalCAD stock preview, grouped preparation and actual reservation)",
    "project_handoff.py": "02 04 06 (project notifications, assignment and safe draft)",
    "journal_receivers.php": "07 (payments after partial handoff)",
    "partial_handoff.py": "03 07 (independent handoff and act)",
    "task_pause.py": "06 (individual pauses)",
    "task_help.py": "06 (technician questions, pause and owner reply)",
    "office_attention.py": "06 (ordinary order actions by role and local day)",
    "office_debt.py": "T18 (ordinary invoice balances and payment by order)",
    "order_lookup.py": "03 (order number, work, SKU and exact tooth before pagination)",
    "legacy_lookup.py": "03 U03 (same old number in two clinics, years and visibility)",
    "partial_cancel.py": "PR03",
    "production_lots.py": "PR15 ST02",
    "last_reserve.py": "T06 (two concurrent technicians and the last usable balance)",
    "contract_work.py": "UX 3.2 (external production)",
    "task_supplies.php": "UX 3.2 (per-material consumption sources)",
    "purchase_planning.php": "ST09 (confirmed supplies across orders and partial receipts)",
    "usage_corrections.php": "UX 3.2 (stock corrections)",
    "manufacturing.py": "UX 3.2 (model, run and material cost)",
    "journal_warranty.py": "PR19",
    "claim_work.py": "06 (billable work after a claim)",
    "purchase_receipts.py": "ST16 ST18",
    "purchase_returns.py": "06 (purchase lot returns and financial settlement)",
    "purchase_mail_review.php": "06 (purchase request limits and mail reconciliation)",
    "purchase_replies.py": "06 (supplier reply triage and manual routing)",
    "receipt_allocation.php": "FN01",
    "receipt_purpose.php": "07 (bank payment purpose and invoice matching)",
    "receipt_purpose_flow.py": "07 (bank purpose, concurrent sessions and export)",
    "group_billing.php": "07 (one receipt across a period invoice)",
    "month_selection.py": "07 (excluded orders, monthly breakdowns and doctor visibility)",
    "month_supplement.py": "07 (missing breakdowns after invoice issue)",
    "month_documents.py": "07 (automatic monthly selection, issue and archive)",
    "finance_reversal.php": "FN02",
    "finance_shift.py": "FN01 FN02 (role-scoped allocation, transfer and reversal)",
    "billing_lookup.php": "FN11",
    "profitability.py": "FN20",
    "analytics.py": "FN-analytics",
}


def run(*cmd, **kwargs):
    return subprocess.run(cmd, check=True, **kwargs)


def cgi_open(handler, req):
    # Keep CookieJar, CSRF, POST, response headers, status and JSON handling
    # identical to smoke.Client. Dispatch this test origin over stdin only.
    path = urllib.parse.urlsplit(req.full_url)
    if req.full_url != ORIGIN + "/api.php?" + path.query:
        raise ValueError("Unexpected test URL")
    env = dict(os.environ, REDIRECT_STATUS="200", GATEWAY_INTERFACE="CGI/1.1",
               REQUEST_METHOD=req.get_method(), SCRIPT_NAME=path.path,
               SCRIPT_FILENAME=str(Path("server/api.php").resolve()), QUERY_STRING=path.query,
               HTTP_HOST=path.hostname, SERVER_NAME=path.hostname, HTTPS="on", SERVER_PORT="443",
               REQUEST_URI=req.selector, SERVER_PROTOCOL="HTTP/1.1", REMOTE_ADDR="127.0.0.1")
    for key, value in req.header_items():
        key = key.upper().replace("-", "_")
        env[key if key in ("CONTENT_TYPE", "CONTENT_LENGTH") else "HTTP_" + key] = value
    raw = run("php-cgi8.5", env=env, input=req.data or b"", stdout=subprocess.PIPE, timeout=30).stdout
    head, body = raw.split(b"\r\n\r\n", 1)
    headers = email.parser.BytesHeaderParser().parsebytes(head + b"\r\n\r\n")
    status = headers.get("Status", "200 OK")
    response = urllib.response.addinfourl(io.BytesIO(body), headers, req.full_url, int(status.split()[0]))
    response.msg = status.partition(" ")[2]
    return response


def check_margin():
    from smoke import Client, owner_token
    import profitability
    owner, buyer = Client(), Client()
    secret = secrets.token_urlsafe(24)
    owner.register("Проверка себестоимости", owner_token(), secret)
    owner.fixture_bank()
    clinic = owner.request("clinic", dict(name="Отдельная клиника"))["id"]
    buyer.register("Клиника", owner.request("invite", dict(id=clinic))["token"], secret)
    buyer.session()
    profitability.exercise(owner, buyer)


def configure(db):
    Path("server/private/database.php").write_text(
        "<?php return ['dsn'=>'pgsql:host=" + os.environ["PGHOST"] + ";port=5432;dbname=" + db
        + "','user'=>'qa','password'=>''];\n", encoding="ascii")


def check(case):
    db = "test_" + Path(case).stem
    run("createdb", "--template=baseline", db)
    configure(db)
    if case.endswith(".php"):
        run("php8.5", "tests/" + case)
    elif case == "profitability.py":
        check_margin()
    else:
        runpy.run_path(str(ROOT / "tests" / case), run_name="__main__")
    print("PASS", CASES[case], case, flush=True)

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--pg-bin", required=True, type=Path)
    parser.add_argument("--case", choices=CASES, action="append")
    parser.add_argument("--compare-journal", type=Path, help="server/journal.php from commit 9c6f8f0")
    args = parser.parse_args()
    cases = args.case or list(CASES)
    prior = args.compare_journal.resolve() if args.compare_journal else None
    with temporary_cluster(args.pg_bin):
        if prior:
            import compare_journal
            compare_journal.instrument(prior)
        start = time.monotonic()
        try:
            for case in cases:
                print("Checking", case, flush=True)
                check(case)
        finally:
            if prior:
                compare_journal.results()
        print(f"PASS {len(cases)} suites in {time.monotonic()-start:.1f} s. Browser checks are separate.")


@contextlib.contextmanager
def temporary_cluster(pg):
    if not __debug__ or os.geteuid() == 0:
        raise RuntimeError("Run as an ordinary user with assertions enabled")
    pg = pg.resolve()
    os.umask(0o077)
    signal.signal(signal.SIGTERM, raise_exit)
    # No settings or data from server/private or the hosting environment.
    with tempfile.TemporaryDirectory(prefix="dental-check-", dir="/tmp") as tmp, contextlib.chdir(tmp):
        work = Path(tmp)
        for directory in ("socket", "server/private/cad", "server/private/pdf", "server/private/sessions", "tests"):
            Path(directory).mkdir(parents=True, exist_ok=True)
        for source in [*(ROOT / "server").glob("*.php"), ROOT / "server/schema.sql", *(ROOT / "tests").glob("*.php")]:
            shutil.copyfile(source, source.relative_to(ROOT))
        if (ROOT / "scripts/receive-supplier-mail.py").is_file():
            Path("scripts").mkdir()
            shutil.copyfile(ROOT / "scripts/receive-supplier-mail.py", "scripts/receive-supplier-mail.py")
        Path("vendor").symlink_to(ROOT / "vendor", target_is_directory=True)
        env = dict(PATH=os.environ["PATH"], HOME=tmp, TMPDIR=tmp, LANG="C.UTF-8",
                   DENTAL_TEST_ORIGIN=ORIGIN, PGHOST=str(work / "socket"), PGPORT="5432",
                   PGUSER="qa", PGDATABASE="postgres", NO_PROXY="*")
        with patch.dict(os.environ, env, clear=True), patch.object(urllib.request.HTTPSHandler, "https_open", cgi_open):
            run(pg / "initdb", "-D", "data", "-U", "qa", "--encoding=UTF8", "--locale=C",
                "--auth-local=trust", "--auth-host=reject", stdout=subprocess.DEVNULL)
            ctl = [pg / "pg_ctl", "-D", "data", "-w"]
            try:
                run(*ctl, "start", "-l", "postgres.log", "-o", "-c listen_addresses='' -k " + env["PGHOST"])
                run("createdb", "baseline")
                configure("baseline")
                run("php8.5", "server/admin.php", "migrate")
                yield work
            finally:
                if Path("data/postmaster.pid").exists():
                    run(*ctl, "stop", "-m", "fast")


def raise_exit(*_):
    raise SystemExit(143)


if __name__ == "__main__":
    main()
