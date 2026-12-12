"""An explicitly reviewed archive transfer in a fresh, disposable pilot lab."""
import base64
import csv
import io
import json
import uuid
from datetime import datetime, timedelta
from urllib.error import HTTPError
from urllib.parse import urlencode
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from smoke import ORIGIN
from supply_roles import sign_in


def read(client, action, batch, key="O-02", expect=200):
    # The smoke client's keyword "key" is reserved for the request id.
    url = ORIGIN+"/api.php?"+urlencode(dict(action=action, batch=batch, key=key))
    try:
        result = client.http.open(url, timeout=12)
    except HTTPError as err:
        result = err
    with result:
        body = json.load(result)
        assert result.status == expect, (action, result.status, body)
        return body


def sample(owner, clinic):
    info = owner.request("trial-import")
    file = owner.request("trial-import", template="csv", detail="1")["file"]
    rows = list(csv.reader(io.StringIO(base64.b64decode(file).decode("utf-8-sig")), delimiter=";"))
    # One historical task has already been paid through a payroll statement.
    past = rows[0]
    def extra(**values):
        rows.append([values.get(k, "") for k in past])
    extra(Тип="Операция", Код="T-05", Название="Подготовка каркаса", Количество="1", Единица="шт.",
          Ставка="200", Сумма="200", **{"Код наряда":"O-02","Код изделия":"I-02","Код техника":"T-B",
          "Код работы или операции":"PREP","Закрыт в цехе":"2025-04-06","Код ведомости":"S-C"})
    extra(Тип="Ведомость", Код="S-C", Название="Апрель", Создан="2025-04-07", Сумма="200",
          **{"Код техника":"T-B","Старый номер":"В-32А"})
    extra(Тип="Примерка", Код="F-01", Название="Первая примерка", Срок="2025-04-10",
          **{"Код наряда":"O-02","Код изделия":"I-02","Закрыт в цехе":"2025-04-10"})
    out = io.StringIO()
    csv.writer(out, delimiter=";").writerows(rows)
    return dict(source="ztl12", organization="LAB-01", as_of="2025-04-30", format="csv",
                file=base64.b64encode(out.getvalue().encode("utf-8-sig")).decode(),
                mapping={**info["columns"], **info["extra"]}, links={"clinic:K-01":clinic})


def load_batch(owner, cmd):
    plan = owner.request("trial-preview", cmd)
    assert plan["can_save"], [r for r in plan["rows"] if r.get("decision")=="review"]
    return owner.request("trial-confirm", dict(cmd, version=plan["version"]))["number"]


def prepare(f, opening=False, free=False):
    owner = sign_in(f["email"], f["password"])
    assert owner.session()["lab_id"] == f["lab"] and not owner.request("journal", filter="all")["count"]
    supply = owner.request("material", dict(name="Цирконий (тест)", sku="QA-ZR", unit="г", minimum="0", target="0"))["id"]
    if not opening:
        owner.request("stock-receipt", dict(material=supply, quantity="3", unit_cost="100", note="Пробная смена"))
    cat = owner.request("catalog-item", dict(name="Мост целиком", sku="BR", unit="шт.", price="9999"))["id"]
    owner.request("production-template", dict(id=cat, steps=[
        dict(name="Подготовить каркас", minutes=10, material_id=supply, quantity="2"),
        dict(name="Моделирование", minutes=25, material_id=supply, quantity="1.5")]))
    data = sample(owner, f["clinic"])
    if free:
        rows = list(csv.reader(io.StringIO(base64.b64decode(data["file"]).decode("utf-8-sig")), delimiter=";"))
        for row in rows:
            if row[1] in ("O-02","I-02"):
                row[rows[0].index("Цена работ")]="0"
        out=io.StringIO()
        csv.writer(out,delimiter=";").writerows(rows)
        data["file"]=base64.b64encode(out.getvalue().encode("utf-8-sig")).decode()
        f["free"]=True
    batch = load_batch(owner, data)
    today = datetime.now(ZoneInfo("Asia/Yekaterinburg")).date()
    day = lambda n: (today+timedelta(days=n)).isoformat()
    f.update(batch=batch, bridge=cat, supply=supply, due=day(4), step=day(1), fitting=day(2), opening=opening)
    return owner


def finish_free(f):
    """Finish the separately confirmed transfer from resume_browser in its disposable laboratory."""
    assert f.get("free") and f["email"].endswith("@example.test")
    owner,admin,tech=[sign_in(f[k],f["password"]) for k in ("email","administrator","technician")]
    assert owner.session()["lab_id"]==f["lab"]
    order=read(owner,"journal-archive",f["batch"])["live"]["id"]
    staff=admin.request("journal",id=order)
    reason="Согласован учебный образец"
    assert reason not in json.dumps(staff,ensure_ascii=False)
    assert owner.request("order",id=order)["price_history"][0]["reason"]==reason
    line,=staff["items"]
    assert line["no_charge"] and line["price_source"]=="legacy" and line["unit_price"]==0 and line["quantity"]==1
    task,=tech.request("production-queue",order=order)
    assert task["reserved_quantity"]==1500 and task["agreed_due_on"]==f["step"]
    owner.request("production-source",dict(order_id=order,reference="QA-free-018"))
    lot=next(row for row in task["available_lots"] if int(row["remaining"])>=1250)
    tech.request("production-finish",dict(order_id=order,id=task["id"],minutes=23,quantity="1.25",
        lot_usage=[dict(lot_id=lot["id"],quantity="1.25")]))
    owner.request("production-quality",dict(order_id=order,checked=True),expect=409)
    owner.request("fitting-cancel",dict(order_id=order,id=line["fitting_id"],revision=1,reason="Учебный образец"))
    owner.request("production-quality",dict(order_id=order,checked=True))
    handoff=dict(id=order,item_ids=[line["id"]],recipient="Представитель",handed_on=staff["today"])
    assert admin.request("journal-handoff",handoff)["charged"]==0
    admin.request("journal-handoff",handoff,expect=409)
    live=owner.request("journal",id=order)
    assert live["status"]=="delivered" and live["charged"]==live["balance"]==0 and not live["first_charged_on"]
    owner.request("document-preview",id=order,kind="invoice",expect=409)
    act=owner.request("document-preview",id=order,kind="act")
    assert act["total"]==0 and reason not in json.dumps(act,ensure_ascii=False)
    assert owner.request("issue",dict(id=order,kind="act",handoff_id=act["handoff_id"],preview_hash=act["preview_hash"]))["id"]
    print("OK free archive transfer. One bridge, reserve 1.5 g, usage 1.25 g, fitting gate, QC, act, private reason, no duplicate, no debt.")


def exercise(f):
    owner = prepare(f)
    admin, tech = [sign_in(f[k], f["password"]) for k in ("administrator","technician")]
    batch = f["batch"]
    opts = "trial-resume-options"
    read(admin, opts, batch, expect=403)
    read(tech, opts, batch, expect=403)
    read(owner, opts, batch, "O-01", 409)
    card = read(owner, "journal-archive", batch)
    assert not card["live"] and not card["blocked"] and sum(t["booked"] for t in card["staff"])==20000
    config = read(owner, opts, batch)
    assert config["clinic_id"] == f["clinic"] and len(config["technicians"]) == 1
    step = dict(key="T-04", technician_id=tech.session()["id"], due_on=f["step"])
    work = dict(key="I-02", catalog_id=f["bridge"], kind="bridge", teeth=["14","15","16"],
                shade="A2", source="digital", steps=[dict(key="T-05"),step])
    visit = dict(key="F-02", operation="T-04", visit_date=f["fitting"], window_from="10:00",
                 window_to="11:00", mode="digital", contact="Тестовый врач")
    cmd = dict(batch=batch, key="O-02", clinic=f["clinic"], branch=f["branch"], doctor_id=f["doctors"][0],
               handover_mode="self", due_on=f["due"], works=[work], visits=[visit], reason="Проверена ведомость В-32А")
    preview, confirm = "trial-resume-preview", "trial-resume-confirm"
    admin.request(preview, cmd, expect=403)
    owner.request(preview, dict(cmd, key="O-01"), expect=409)
    owner.request(preview, dict(cmd, visits=[]), expect=422)
    owner.request(preview, dict(cmd, works=[dict(work, steps=[step,step])]), expect=422)
    owner.request(preview, dict(cmd, works=[dict(work, steps=[dict(key="T-05"),dict(step, technician_id=admin.session()["id"])])]), expect=409)
    plan = owner.request(preview, cmd)
    assert (plan["total"],plan["current"],plan["stock"][f["supply"]]["required"]) == (840000,999900,1500)
    approved = dict(cmd, version=plan["version"], verified=True)
    owner.request(confirm, dict(approved, verified=False), expect=422)
    owner.request(confirm, dict(approved, doctor_id=f["doctors"][1]), expect=409)
    owner.request("stock-receipt", dict(material=f["supply"], quantity="1", unit_cost="100", note="Тест сверки"))
    owner.request(confirm, approved, expect=409)
    assert not owner.request("journal", filter="all")["count"] and not tech.request("production-queue")
    approved["version"]=owner.request(preview, cmd)["version"]
    key = str(uuid.uuid4())
    created = owner.request(confirm, approved, key=key)
    assert created == owner.request(confirm, approved, key=key)
    owner.request(confirm, approved, expect=409)
    order = created["id"]
    view = lambda: owner.request("journal", id=order)
    active = view()
    assert active["total"]==840000 and not active["charged"] and not active["balance"]
    line, = active["items"]
    assert line["teeth"]=="14 15 16" and line["quantity"]==1 and line["price_source"]=="legacy"
    assert line["fitting_id"] and active["transfer"]["prior_case"]=="DL-018"
    assert owner.request("order", id=order)["costs"]["gaps"]["legacy_work"]
    history = admin.request("journal", id=order)["transfer"]["history"]
    assert len(history)==3 and not any("rate" in row or "amount" in row or "statement" in row for row in history)
    task, = tech.request("production-queue", order=order)
    assert task["reserved_quantity"]==1500 and task["agreed_due_on"]==f["step"] and task["planned_minutes"]==25
    assert not task["source_ready"] and task["name"]=="Моделирование"
    job = dict(order_id=order, id=task["id"])
    tech.request("production-start", job, expect=409)
    owner.request("trial-rollback", dict(number=batch))
    for term in ("0018","DL-018","O-02"):
        result = admin.request("journal", filter="all", q=term)
        assert result["count"]==1 and not result["archive"] and result["rows"][0]["id"]==order
    batch2 = load_batch(owner, sample(owner, f["clinic"]))
    live = read(owner, "journal-archive", batch2)["live"]
    assert live["id"]==order and not live["changed"]
    owner.request(preview, dict(cmd, batch=batch2), expect=409)
    owner.request("production-source", dict(order_id=order, reference="SCAN-TEST018"))
    tech.request("production-finish", dict(job, minutes=23, quantity="1.25"), expect=409)
    lot = next(row for row in task["available_lots"] if int(row["remaining"])>=1250)
    tech.request("production-finish", dict(job, minutes=23, quantity="1.25",
                 lot_usage=[dict(lot_id=lot["id"], quantity="1.25")]))
    owner.request("production-quality", dict(order_id=order, checked=True), expect=409)
    owner.request("fitting-cancel", dict(order_id=order, id=line["fitting_id"], revision=1, reason="Отмена для проверки"))
    owner.request("production-quality", dict(order_id=order, checked=True))
    assert not view()["charged"]
    handoff = dict(id=order, item_ids=[line["id"]], recipient="Представитель", handed_on=config["today"])
    assert admin.request("journal-handoff", handoff)["charged"]==840000
    admin.request("journal-handoff", handoff, expect=409)
    assert view()["charged"]==840000
    print("OK roles, closed/incomplete, stale/mutated, replay, 1 live bridge, 1 task, 1.5 g, no old wages, fitting gate, archive rollback, reimport, 1 charge 8400")


if __name__ == "__main__":
    f = setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"], False)
