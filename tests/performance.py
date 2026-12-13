import argparse
import json
import math
import os
import re
import subprocess
import urllib.parse
import urllib.request
import uuid
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime
from pathlib import Path
from time import perf_counter
from zoneinfo import ZoneInfo

from smoke import Client, ORIGIN, owner_token
from supply_roles import sign_in


FIXTURE = Path("server/private/performance-fixture.json")
SAMPLES = 30


def new_order(clinic, title):
    return dict(clinic=clinic, title=title, source="digital", priority="normal",
                due_on="2031-02-02", items=[dict(name="QA позиция " + str(number), quantity=1, price="1000")
                                          for number in range(1, 4)])


def create():
    if FIXTURE.exists():
        raise RuntimeError("The benchmark fixture already exists.")
    client = Client()
    password = uuid.uuid4().hex
    email = client.register("QA нагрузка " + uuid.uuid4().hex[:8], owner_token(), password)
    client.fixture_bank()
    clinic = client.request("clinic", dict(name="QA нагрузочная клиника"))["id"]
    order = client.request("new-order", new_order(clinic, "QA контрольный заказ"))["id"]
    for status in ("accepted", "production", "quality", "ready"):
        client.request("status", dict(id=order, status=status))
    preview = client.request("document-preview", id=order)
    invoice = client.request("issue", dict(id=order, kind="invoice", preview_hash=preview["preview_hash"]))["id"]
    subprocess.run(["php8.5", "tests/performance_fixture.php", email, invoice], check=True)
    os.umask(0o077)
    with FIXTURE.open("x", encoding="utf-8") as file:
        json.dump(dict(email=email, password=password, clinic=clinic, order=order, invoice=invoice), file)


def elapsed(client, action, *, body=None, pdf=False, validate=None, **params):
    url = ORIGIN + "/api.php?" + urllib.parse.urlencode(dict(action=action, **params))
    headers = {}
    payload = None
    if body is not None:
        headers = {"Content-Type": "application/json", "X-CSRF-Token": client.csrf, "X-Request-Id": str(uuid.uuid4())}
        payload = json.dumps(body).encode()
    request = urllib.request.Request(url, data=payload, headers=headers)
    start = perf_counter()
    with client.http.open(request, timeout=15) as result:
        data = result.read()
        wall = (perf_counter() - start) * 1000
        if pdf:
            assert result.headers["Content-Type"] == "application/pdf" and data.startswith(b"%PDF-")
            return {"wall": wall, "bytes": len(data)}
        server = re.fullmatch(r"app;dur=(\d+\.\d+)", result.headers["Server-Timing"])
        assert server
        if validate:
            validate(json.loads(data))
        return {"wall": wall, "app": float(server[1])}


def stats(values):
    ordered = sorted(values)
    return dict(n=len(ordered), p50=round(ordered[math.ceil(len(ordered)*0.50)-1], 2),
                p95=round(ordered[math.ceil(len(ordered)*0.95)-1], 2), max=round(max(ordered), 2))


def report(rows):
    return {field: stats([row[field] for row in rows]) for field in rows[0]}


def ensure_match(record, title):
    assert record["count"] == 1 and len(record["rows"]) == 1 and record["rows"][0]["title"] == title


def verify_message(record, marker):
    assert record["messages"][0]["body"] == marker


def run():
    fixture = json.loads(FIXTURE.read_text())
    email, password = fixture["email"], fixture["password"]
    owner = sign_in(email, password)
    order, invoice, clinic = fixture["order"], fixture["invoice"], fixture["clinic"]
    totals = dict(orders=owner.request("orders")["count"], invoices=owner.request("documents", finance="1")["count"])
    assert totals["orders"] >= 1000 and totals["invoices"] == 200
    reads = {"orders": {}, "order": {"id": order}, "documents": {"finance": "1"}, "document": {"id": invoice}}
    for action, params in reads.items():
        elapsed(owner, action, **params)
    elapsed(owner, "pdf", id=invoice, pdf=True)
    rows = {action: [] for action in reads}
    for _ in range(SAMPLES):
        for action, params in reads.items():
            rows[action].append(elapsed(owner, action, **params))

    def reader():
        client = sign_in(email, password)
        return [elapsed(client, "documents", finance="1") for _ in range(15)]

    with ThreadPoolExecutor(max_workers=4) as pool:
        concurrent = [metric for results in pool.map(lambda _: reader(), range(4)) for metric in results]
    search, save, messages, pdfs = [], [], [], []
    marker = uuid.uuid4().hex[:8]
    for index in range(SAMPLES):
        code = f"{(300 + index):04}"
        search.append(elapsed(owner, "orders", q="BENCH-"+code,
                              validate=lambda record: ensure_match(record, "QA стенд " + code)))
        save.append(elapsed(owner, "new-order", body=new_order(clinic, f"QA сохранение {marker}-{index}")))
        message = f"QA сообщение {marker}-{index}"
        start = perf_counter()
        elapsed(owner, "message", body={"id": order, "body": message})
        elapsed(owner, "order", id=order, validate=lambda result: verify_message(result, message))
        messages.append({"wall": (perf_counter() - start) * 1000})
        pdfs.append(elapsed(owner, "pdf", id=invoice, pdf=True))
    return dict(measured_at=datetime.now(ZoneInfo("Asia/Yekaterinburg")).isoformat(), totals_before=totals,
                typical={action: report(bucket) for action, bucket in rows.items()},
                documents_concurrent_4=report(concurrent), search=report(search), save=report(save),
                message_and_refresh=report(messages), pdf=report(pdfs))


if __name__ == "__main__":
    args = argparse.ArgumentParser()
    args.add_argument("--create", action="store_true")
    if args.parse_args().create:
        create()
    print(json.dumps(run(), ensure_ascii=False))
