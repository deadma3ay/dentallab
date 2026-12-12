"""Isolated test shift with two real technician sessions and synthetic orders."""
import json
import os
import sys
import uuid
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime
from pathlib import Path
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from supply_roles import sign_in
from smoke import Client


def prepare(f):
    owner, one, office = [sign_in(f[k], f["password"]) for k in ("email", "technician", "administrator")]
    two = Client()
    f["second"] = two.register("Техник Б", owner.request("invite-technician", {})["token"], f["password"])
    day = datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    first, second = one.session()["id"], two.session()["id"]
    office.request("piecework", expect=403)
    one.request("piecework-settings", expect=403)
    one.request("piecework-paid", {}, expect=403)

    def operation(code, title, basis, dispatch, tech, amount):
        entry = owner.request("piecework-code", dict(code=code, title=title, basis=basis, dispatch=dispatch))["id"]
        owner.request("piecework-rate", dict(technician_id=tech, work_code_id=entry,
            amount=amount, allowed=True, category="Основная", valid_from=day))
        return dict(work_code_id=entry, name=title, minutes=5, technician_id=tech if dispatch=="assign" else "")

    prep = operation("PREP","Подготовка партии","order","scan",first,150)
    owner.request("piecework-rate",dict(technician_id=second, work_code_id=prep["work_code_id"],
        amount=150, allowed=True, category="Основная", valid_from=day))
    steps = [prep,operation("CAD","Моделирование","item","assign",first,350),
             operation("FIN","Обработка","item","assign",second,500)]
    owner.request("production-template", dict(id=f["catalog"], steps=steps))
    scope = dict(clinic=f["clinic"], catalog_id=f["catalog"], doctor_id=f["doctors"][0])
    quote = office.request("journal-quote", **scope)
    def create():
        order = office.request("journal-create",dict(scope,branch=f["branch"],version=quote["version"],kind="single",
            handover_mode="self",due_on=day,teeth=["11","12"],shade="A2",input_kinds=["digital","digital"]))
        owner.request("production-source",dict(order_id=order["id"],reference="QA-"+order["case_code"]))
        return order

    live = create()
    f["order"] = live["id"]
    f["tag"] = live["case_code"]
    queue = two.request("production-queue", tag=f["tag"])
    assert len(queue)==3 and not any("billing_rate" in row or "labor_cost_hour" in row for row in queue)
    assert all(not row["started_at"] for row in queue)
    assert len(owner.request("production-queue", order=f["order"]))==5
    assert not one.request("piecework")["sheets"]
    conflict = create()
    task = next(t for t in one.request("production-queue", tag=conflict["case_code"]) if t["work_code"]=="PREP")
    cmd = dict(order_id=conflict["id"], id=task["id"], tag=conflict["case_code"],start_version=task["start_version"])
    def claim(client):
        key = str(uuid.uuid4())
        try:
            result = client.request("production-start",cmd,key=key)
        except AssertionError as error:
            assert error.args[0][2] in (404,409), error
            return False
        assert client.request("production-start",cmd,key=key)==result
        return True
    with ThreadPoolExecutor(max_workers=2) as pool:
        taken = list(pool.map(claim, (one,two)))
    assert sum(taken)==1
    owner.request("status",dict(id=conflict["id"],status="canceled"))
    assert not one.request("production-queue", tag=conflict["case_code"])
    f["race"] = conflict["id"]
    print("HTTP OK, permissions, two concurrent claims, one winner, idempotent retry")


if __name__=="__main__":
    os.umask(0o077)
    path=Path(sys.argv[1]) if len(sys.argv)>1 else None
    if path:
        assert not path.exists()
    f=setup()
    try:
        if path:
            path.write_text(json.dumps(f))
        prepare(f)
        if path:
            path.write_text(json.dumps(f))
    finally:
        if not path:
            toggle(f["lab"],False)
