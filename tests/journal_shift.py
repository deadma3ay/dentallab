"""Synthetic shift on an isolated lab. Run from the deployed app directory."""
import json
import os
import secrets
import subprocess
import uuid
from datetime import datetime
from pathlib import Path
from zoneinfo import ZoneInfo

from smoke import Client, ORIGIN, owner_token
from supply_roles import invite, sign_in


def toggle(lab, enabled):
    subprocess.run(["php8.5", "server/admin.php", "journal", lab, "on" if enabled else "off"], check=True)


def setup(invoice_bank=True):
    secret = secrets.token_urlsafe(24)
    owner = Client()
    email = owner.register("Dental · Проверочная смена", owner_token(), secret)
    lab = owner.session()["lab_id"]
    owner.request("journal", expect=403)
    if invoice_bank and not os.getenv("DENTAL_KEEP_SHIFT"):
        owner.fixture_bank()
    tech = Client()
    technician = tech.register("Техник смены", owner.request("invite-technician", {})["token"], secret)
    admin, profile = invite(owner, "administrator", secret, uuid.uuid4().hex[:8])
    clinic = owner.request("clinic", dict(name="Белая линия"))["id"]
    branch = owner.request("clinic-branch", dict(clinic=clinic, name="Центральный", address="Тестовая, 1"))["id"]
    doctors = [owner.request("clinic-doctor", dict(clinic=clinic, name=n))["id"] for n in ("Смирнова", "Ким")]
    catalog = owner.request("catalog-item", dict(name="Коронка ZrO₂", sku="ZR-CROWN", unit="шт.", price="4500"))["id"]
    owner.request("production-template", dict(id=catalog, steps=[
        dict(name="Изготовить коронку", technician_id=tech.session()["id"], minutes=10)]))
    toggle(lab, True)
    return dict(email=email, technician=technician, administrator=profile["email"], password=secret,
                lab=lab, clinic=clinic, branch=branch, doctors=doctors, catalog=catalog)


def main(*, receipt_plan=False):
    os.umask(0o077)
    fixture = Path("server/private/journal-shift.json")
    if os.environ.get("DENTAL_KEEP_SHIFT") and fixture.is_file():
        f = json.loads(fixture.read_text())
    else:
        f = setup()
        if os.environ.get("DENTAL_KEEP_SHIFT"):
            with fixture.open("x") as out:
                json.dump(f, out)
    owner, tech, admin = [sign_in(f[k], f["password"]) for k in ("email", "technician", "administrator")]
    assert owner.session()["journal"] and admin.session()["journal"]
    tech.request("journal", expect=403)
    admin.request("journal", filter="debt", expect=403)
    today = datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    first, second = [dict(clinic=f["clinic"], catalog_id=f["catalog"], doctor_id=d) for d in f["doctors"]]
    standard = owner.request("journal-quote", **first)
    old = owner.request("journal-quote", **second)
    rate = dict(second, price="4200", valid_from=today, revision=old["revision"])
    admin.request("journal-rate", rate, expect=403)
    owner.request("journal-rate", rate)
    owner.request("journal-rate", rate, expect=409)
    reduced = admin.request("journal-quote", **second)
    again = admin.request("journal-quote", **first)
    assert [r["price"]*2 for r in (standard, reduced, again)] == [900000, 840000, 900000]
    assert reduced["source"] == "doctor" and again["source"] == "catalog"
    create = dict(first, branch=f["branch"], teeth=["11","12"], shade="A2", due_on=today,
                  kind="single", source="digital", handover_mode="self", version=again["version"])
    admin.request("journal-create", dict(create, doctor_id=second["doctor_id"]), expect=409)
    admin.request("journal-create", dict(create, **second, version=old["version"]), expect=409)
    admin.request("journal-create", dict(create, teeth=["11","11"]), expect=422)
    key = str(uuid.uuid4())
    created = admin.request("journal-create", create, key=key)
    assert created == admin.request("journal-create", create, key=key)
    order = created["id"]
    read = lambda: owner.request("journal", id=order)
    card = read()
    assert card["command"] == "source" and card["total"] == 900000 and len(card["items"]) == 2
    assert "balance" not in admin.request("journal", id=order)
    assert owner.request("journal", filter="all", q=created["case_code"])["count"] == 1
    assert any(r["id"] == order for r in owner.request("journal", q="11")["rows"])
    tasks = tech.request("production-queue", order=order)
    assert len(tasks) == 2 and all("billing_rate" not in t and t["item_shade"]=="A2" for t in tasks)
    tech.request("production-start", dict(order_id=order, id=tasks[0]["id"]), expect=409)
    owner.request("production-source", dict(order_id=order, reference="SCAN-"+created["case_code"]))
    wo = owner.request("document-preview", id=order, kind="work_order")
    assert wo["total"] == 0 and "price" not in json.dumps(wo["snapshot"]) and "rate" not in json.dumps(wo["snapshot"])
    paper = admin.request("issue", dict(id=order, kind="work_order", preview_hash=wo["preview_hash"]))["id"]
    with owner.http.open(ORIGIN+"/api.php?action=pdf&id="+paper, timeout=15) as result:
        pdf = result.read()
        assert pdf.startswith(b"%PDF-")
        if os.environ.get("DENTAL_KEEP_SHIFT"):
            Path("server/private/journal-work.pdf").write_bytes(pdf)
    for task in tasks:
        work = dict(order_id=order, id=task["id"])
        tech.request("production-start", work)
        tech.request("production-finish", work)
    ids = [i["id"] for i in card["items"]]
    handoff = dict(id=order, item_ids=ids, recipient="Представитель клиники", handed_on=today)
    admin.request("journal-handoff", handoff, expect=409)
    owner.request("production-quality", dict(order_id=order, checked=True))
    assert not owner.request("order", id=order)["delivery_draft"]
    assert read()["command"] == "handoff"
    owner.request("issue", dict(id=order, kind="invoice"), expect=409)
    admin.request("journal-handoff", dict(handoff, item_ids=ids[:1]), expect=422)
    key = str(uuid.uuid4())
    for _ in range(2):
        assert admin.request("journal-handoff", handoff, key=key)["charged"] == 900000
    admin.request("journal-handoff", handoff, expect=409)
    act = owner.request("document-preview", id=order, kind="act")
    assert act["snapshot"]["handoff"]["recipient"] == handoff["recipient"] and act["total"] == 900000
    payment = dict(id=order, amount="3000", reference="TEST-"+created["case_code"], received_on=today)
    admin.request("journal-payment", payment, expect=403)
    if receipt_plan:
        # Exercise the journal form's current two-step contract. The legacy
        # journal-payment path remains covered by the standalone shift.
        details = dict(order=order, clinic=f["clinic"], received_on=today, amount="3000", method="bank",
                       reference=payment["reference"], note="", auto=True, lines=[], expected_balance=900000)
        preview = owner.request("receipt-plan", details)
        assert preview["free"] == 0 and preview["amount"] == 300000 and read()["balance"] == 900000
        row, = preview["rows"]
        assert row["order_id"] == order and row["teeth"] == "11" and row["amount"] == 300000
        post = dict(details, version=preview["version"])
        owner.request("receipt-confirm", dict(post, amount="2000"), expect=409)
        key = str(uuid.uuid4())
        receipt = owner.request("receipt-confirm", post, key=key)
        assert receipt == owner.request("receipt-confirm", post, key=key)
        assert receipt == owner.request("receipt-confirm", post)
        owner.request("receipt-plan", dict(details, expected_balance=600000), expect=409)
    else:
        owner.request("journal-payment", payment)
        owner.request("journal-payment", payment)
        owner.request("journal-payment", dict(payment, amount="2000"), expect=409)
        owner.request("journal-payment", dict(payment, amount="7000", reference="excess"), expect=409)
    owner = sign_in(f["email"], f["password"])
    assert read()["balance"] == 600000
    reg = owner.request("journal", filter="debt", q=created["case_code"])
    assert reg["debt"] == reg["rows"][0]["balance"] == 600000
    settlement = dict(clinic=f["clinic"], to=today, **{"from": today})
    report = owner.request("reconciliation", **settlement)
    if receipt_plan:
        rows = [r for r in report["rows"] if r["kind"]=="handoff" and r["number"]==card["number"]]
        receipt_row, = [r for r in report["rows"] if r["kind"]=="receipt"]
        allocation, = [r for r in report["rows"] if r["kind"]=="order_allocate"]
        assert receipt_row["reference"] == payment["reference"] and receipt_row["paid"] == 300000
        assert allocation["number"] == card["number"] and allocation["transferred"] == 300000
        assert allocation["paid"] == 0
        rows.append(receipt_row)
    else:
        rows = [r for r in report["rows"] if r["number"]==card["number"] and r["kind"] in ("handoff","order_payment")]
    assert len(rows)==3 and sum(r["charged"]-r["paid"] for r in rows)==600000
    if not os.environ.get("DENTAL_KEEP_SHIFT"):
        assert int(report["closing"]) == 600000
        draft = owner.request("document-preview", id=order, kind="invoice", with_act="1")
        invoice = owner.request("issue", dict(id=order, kind="invoice", with_act=True, preview_hash=draft["preview_hash"]))["id"]
        document = owner.request("document", id=invoice)
        if receipt_plan:
            line, = document["order_allocations"]
            assert line["reference"] == payment["reference"] and line["amount"] == document["applied_paid"] == 300000
            assert not document["payments"]
            print("OK receipt-plan and confirm, 3000 once, invoice and reconciliation agree")
        else:
            assert document["payments"][0]["reference"] == payment["reference"]
        assert read()["balance"]==600000 and int(owner.request("reconciliation", **settlement)["closing"])==600000
        toggle(f["lab"], False)
        owner.request("journal", expect=403)
        assert owner.request("order", id=order)["number"] == card["number"]
    print("OK shift · 9000 → 8400 → 9000 · 2 items, tech, PDF, QC, self pickup, draft act, payment 3000, due 6000 · no duplicate")
    print("Reconciliation closing", report["closing"], "order", card["number"])


if __name__ == "__main__":
    main()
