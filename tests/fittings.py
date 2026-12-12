"""U05. Use an isolated synthetic journal lab. No external delivery jobs or messages."""
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo
import uuid

from journal_shift import setup, toggle
from supply_roles import sign_in
from smoke import Client, ORIGIN, mesh_upload
from pilot_cad_production import TRIANGLE


def participants(f, owner):
    driver, doctor = Client(), Client()
    f["driver"] = driver.register("Тест курьера", owner.request("invite-courier", {})["token"], f["password"])
    access = owner.request("invite", dict(id=f["clinic"], clinic_doctor_id=f["doctors"][0]))["token"]
    f["doctor"] = doctor.register("Смирнова", access, f["password"])
    return driver, doctor


def exercise(f):
    owner, tech, admin = [sign_in(f[k], f["password"]) for k in ("email", "technician", "administrator")]
    assert owner.session()["lab_id"] == f["lab"]
    if "driver" in f:
        driver, doctor = [sign_in(f[k], f["password"]) for k in ("driver", "doctor")]
    else:
        driver, doctor = participants(f, owner)
    courier = driver.session()["id"]
    today = datetime.now(ZoneInfo("Asia/Yekaterinburg")).date()
    day = lambda n: (today + timedelta(days=n)).isoformat()
    key = lambda: str(uuid.uuid4())
    tag = key()[:8]
    catalog = owner.request("catalog-item", dict(name="Коронка " + tag, sku="FIT-" + tag, unit="шт.", price="4500"))["id"]
    owner.request("production-template", dict(id=catalog, steps=[
        dict(name=name, technician_id=tech.session()["id"], minutes=10) for name in ("Каркас", "Финиш")]))
    q = dict(clinic=f["clinic"], doctor_id=f["doctors"][0], catalog_id=catalog)
    version = owner.request("journal-quote", **q)["version"]
    order = admin.request("journal-create", dict(q, version=version, branch=f["branch"], kind="single", teeth=["11","12"],
        shade="A2", due_on=day(4), handover_mode="self", input_kinds=["digital","digital"]))["id"]
    card = lambda: owner.request("journal", id=order)
    queue = lambda: tech.request("production-queue", order=order)
    jobs = lambda: owner.request("order", id=order)["tasks"]
    info = lambda: doctor.request("fittings", order_id=order)
    live = lambda: next(r for r in info()["history"] if r["status"] not in ("completed","canceled"))
    visit = lambda rid: owner.request("logistics-item", id=rid)
    def finish(task):
        tech.request("production-finish", dict(order_id=order, id=task["id"], minutes=10))
    def ref():
        r = live()
        return dict(order_id=order, id=r["id"], revision=r["revision"])
    def launch(rid):
        if visit(rid)["status"]!="scheduled":
            owner.request("logistics-status", dict(id=rid, status="scheduled", courier_id=courier))
        row = visit(rid)
        scope = dict(date=row["visit_date"], courier=courier)
        plan = owner.request("courier-route", **scope)
        points = [p["id"] for p in plan["points"]]
        owner.request("courier-publish", dict(scope, points=points, validator=plan["validator"]))
        point=next(p for p in driver.request("courier-route", date=scope["date"])["points"] if p["id"]==rid)
        assert point["fitting_id"]==row["fitting_id"]
        return dict(id=rid, courier_id=courier, courier=row["courier"], shipment_ids=[row["shipments"][0]["id"]])
    def arrive(rid):
        for step in ("depart", "arrive"):
            driver.request("courier-action", dict(id=rid, step=step))
    first, second = [i["id"] for i in card()["items"]]
    tasks = jobs()
    of = lambda item: sorted([t for t in tasks if str(t["item_id"])==item], key=lambda t:t["position"])
    a, b = of(first)
    c, d = of(second)
    owner.request("production-source", dict(order_id=order,reference="SCAN-"+tag))
    data = dict(order_id=order,checkpoints=[a["id"]], mode="delivery", address="Тестовая 1",contact="Стойка",
                visit_date=day(2), window_from="14:00", window_to="15:00")
    tech.request("fitting-new", data, expect=403)
    session_key = key()
    fit = admin.request("fitting-new",data,key=session_key)
    assert fit==admin.request("fitting-new",data,key=session_key)
    owner.request("fitting-new",data,expect=409)
    out = fit["outbound"]
    paper=lambda: owner.request("document-preview",id=order,kind="work_order")
    initial=paper()
    assert not fit["conflict"] and visit(out)["fitting_id"]==fit["id"]
    assert not visit(out)["branch_check"] and visit(out)["address"]==data["address"]
    owner.request("logistics-reschedule",dict(id=out),expect=409)
    launch(out)
    route = lambda n: owner.request("courier-route", date=day(n), courier=courier)
    previous = route(2)
    def check_draft(n):
        points = [p for p in route(n)["points"] if p["id"]==out]
        assert len(points)==1 and points[0]["route_position"] is None and points[0]["window_from"][:5]=="15:00"
        assert not any(p["id"]==out for p in driver.request("courier-route", date=day(n))["points"])
    def notices():
        return {r["id"]:r["type"] for r in owner.request("notifications")["rows"] if r["reference_id"] in (order,out)}
    before=notices()
    old = dict(ref(),visit_date=day(5),window_from="15:00",window_to="16:00",reason="Перенос пациента")
    k = key()
    for _ in range(2):
        assert doctor.request("fitting-move",old,key=k)["conflict"]
    doctor.request("fitting-move",old,expect=409)
    assert card()["due_on"]==day(4) and card()["control_date"]==day(4)
    assert visit(out)["visit_date"]==day(5)
    assert [t for i,t in notices().items() if i not in before]==["fitting_conflict"]
    assert not any(p["id"]==out for p in route(2)["points"])
    owner.request("courier-publish",dict(date=day(2), courier=courier, points=[out],validator=previous["validator"]),expect=409)
    check_draft(5)
    new = doctor.request("fitting-move",dict(old, **ref(),visit_date=day(1)))
    assert not new["conflict"] and card()["control_date"]==day(1) and visit(out)["visit_date"]==day(1)
    check_draft(1)
    owner.request("issue",dict(id=order,kind="work_order",preview_hash=initial["preview_hash"]),expect=409)
    preview=paper()
    slot,=preview["snapshot"]["fittings"]
    assert slot["day"]==day(1) and slot["slot"]=="15:00–16:00" and "Каркас" in slot["contents"]
    assert "11" in slot["contents"] and preview["snapshot"]["due_on"]==day(4)
    issued=owner.request("issue",dict(id=order,kind="work_order",preview_hash=preview["preview_hash"]))["id"]
    with owner.http.open(ORIGIN+"/api.php?action=pdf&id="+issued, timeout=20) as doc:
        pdf=doc.read()
        assert pdf.startswith(b"%PDF-")
    assert not any(p["id"]==out for p in route(5)["points"])
    print("Published courier retained in one updated draft, stale route rejected, one warning")
    view = {t["id"]: t for t in queue()}
    assert view[a["id"]]["finish_by"].startswith(day(1)) and view[b["id"]]["fitting_blocked"]
    assert not view[c["id"]]["finish_by"] and not view[d["id"]]["fitting_blocked"]
    print("U05 moved twice, stale revision rejected, other crown intact", order)
    owner.request("fitting-pack",dict(ref(),checked=True),expect=409)
    finish(a)
    for task in (c,d):
        finish(task)
    tech.request("production-start",dict(order_id=order,id=b["id"]),expect=409)
    owner.request("production-quality",dict(order_id=order,item_id=first,checked=True),expect=409)
    owner.request("production-quality",dict(order_id=order,item_id=second,checked=True))
    dispatch = launch(out)
    owner.request("logistics-shipment-dispatch",dispatch,expect=409)
    admin.request("fitting-pack",dict(ref(),checked=True),expect=403)
    owner.request("fitting-pack",dict(ref(),checked=True))
    owner.request("logistics-shipment-dispatch",dispatch)
    doctor.request("fitting-move",dict(old,**ref()),expect=409)
    arrive(out)
    deliver=dict(id=out,step="deliver",shipment_ids=dispatch["shipment_ids"])
    driver.request("courier-action",deliver,expect=422)
    k=key()
    for _ in range(2):
        driver.request("courier-action",dict(deliver,recipient="Стойка"),key=k)
    assert live()["status"]=="doctor" and not card()["charged"] and not card()["handoffs"]
    print("One fitting package dispatched, delivered twice with same key, no final receipt")
    reply = dict(ref(),decision="adjust",comment="Уточнить форму",item_ids=[first],
                 visit_date=day(2),window_from="14:00",window_to="15:00")
    doctor.request("fitting-feedback",dict(reply,item_ids=[second]),expect=422)
    k=key()
    back = doctor.request("fitting-feedback",reply,key=k)["pickup"]
    assert back==doctor.request("fitting-feedback",reply,key=k)["pickup"]
    assert live()["status"]=="returning" and len(jobs())==4
    delivery = launch(back)
    arrive(back)
    driver.request("courier-action",dict(id=back,step="collect",shipment_ids=delivery["shipment_ids"]))
    assert len(jobs())==4 and live()["collected"]
    tech.request("production-finish",dict(order_id=order,id=b["id"],minutes=8),expect=409)
    k=key()
    for _ in range(2):
        owner.request("logistics-status",dict(id=back,status="completed",shipment_ids=delivery["shipment_ids"]),key=k)
    tasks=jobs()
    assert len(tasks)==5 and of(first)[1]["rework_of"]==a["id"] and of(first)[2]["id"]==b["id"]
    assert len(of(second))==2 and card()["items"][1]["quality_checked_at"]
    finish(of(first)[1])
    finish(b)
    print("Return received once, one correction before final operation")
    fit2=owner.request("fitting-new",dict(data,mode="self",checkpoints=[b["id"]]))
    owner.request("fitting-pack",dict(ref(),checked=True))
    admin.request("fitting-handoff",dict(ref(),recipient="Врач"))
    doctor.request("fitting-feedback",dict(ref(),decision="fits"))
    owner.request("production-quality",dict(order_id=order,checked=True),expect=409)
    admin.request("fitting-receive",dict(ref(),sender="Врач"))
    assert not card()["charged"] and len(info()["history"])==2 and not visit(out)["position_delivery"]
    item = card()["items"][0]
    owner.request("production-quality",dict(order_id=order,checked=True,item_id=first,
        review_tasks={first:item["review_task"]},review_versions={first:item["review_version"]}))
    assert card()["status"]=="ready" and not card()["charged"]
    k=key()
    for _ in range(2):
        admin.request("journal-handoff",dict(id=order,item_ids=[first,second],handed_on=day(0),recipient="Получатель"),key=k)
    assert int(card()["charged"])==900000 and len(card()["handoffs"])==1 and int(card()["balance"])==900000
    print("Self fitting, receipt, QC, two fittings in history, final 9000 RUB charged once")
    with owner.http.open(ORIGIN+"/api.php?action=pdf&id="+issued,timeout=20) as doc:
        assert doc.read()==pdf
    print("Technical schedule in snapshot, old preview rejected, issued PDF unchanged")

    # Warranty applies to only one crown. Record real stock cost in a separate production plan.
    mat=owner.request("material",dict(name="Тест "+tag,sku="FT-"+tag,unit="г",minimum="0",target="0"))["id"]
    owner.request("stock-receipt",dict(material=mat,quantity="10",unit_cost="100",lot="FT-"+tag,note="Тест"))
    owner.request("production-template",dict(id=catalog,steps=[dict(name="Керамика",technician_id=tech.session()["id"],
        minutes=10,material_id=mat,quantity="1.5")]))
    claim=owner.request("warranty-report",dict(order=order,reason="Тест",items=[dict(item_id=first,quantity=1)]))["id"]
    child=owner.request("warranty-decision",dict(id=claim,decision="approved",responsibility="lab",
        source="digital",due_on=day(3),handover_mode="delivery"))["order_id"]
    redo=lambda: owner.request("journal",id=child)
    unit,=redo()["items"]
    assert redo()["warranty"] and unit["teeth"]=="11" and redo()["original_order"]["id"]==order
    owner.request("production-source",dict(order_id=child,reference="SCAN-"+tag))
    job,=tech.request("production-queue",order=child)
    tech.request("production-finish",dict(id=job["id"],order_id=child,minutes=9,quantity="1.25"))
    owner.request("production-quality",dict(order_id=child,checked=True))
    assert int(owner.request("order",id=child)["material_costs"][0]["known_cost"])==12500
    visit_id=admin.request("logistics-new",dict(order_id=child,branch=f["branch"],visit_date=day(3),kind="delivery",
        contact="Стойка",window_from="08:00",window_to="20:00",item_ids=[unit["id"]]))["id"]
    shipping=launch(visit_id)
    if visit(visit_id)["strict_handoff"]:
        owner.request("logistics-shipment-dispatch",shipping)
    arrive(visit_id)
    driver.request("courier-action",dict(id=visit_id,step="deliver",recipient="Получатель",shipment_ids=shipping["shipment_ids"]))
    assert redo()["status"]=="delivered" and redo()["balance"]==redo()["charged"]==0 and redo()["handed_count"]==1
    assert card()["balance"]==card()["charged"]==900000 and len(card()["handoffs"])==1
    print("Warranty after fittings, one of two replaced, own delivery and 125 RUB cost, zero new debt")

    # A move before dispatch must flow into the fitting and its return. Keep
    # the separate warranty and the original walk-in above untouched.
    site=dict(clinic=f["clinic"],name="Переезд "+tag,address="Старый адрес",contact="Стойка")
    point=owner.request("clinic-branch",site)
    extra=admin.request("journal-create",dict(q,version=owner.request("journal-quote",**q)["version"],
        branch=point["id"],kind="single",teeth=["21"],shade="A2",due_on=day(6),
        handover_mode="self",input_kinds=["digital"]))["id"]
    owner.request("production-source",dict(order_id=extra,reference="MOVE-"+tag))
    operation,=owner.request("order",id=extra)["tasks"]
    booked=owner.request("fitting-new",dict(data,order_id=extra,checkpoints=[operation["id"]],
        address="Отдельный кабинет",visit_date=day(4)))
    forward=booked["outbound"]
    assert not visit(forward)["branch_check"]
    shipping=launch(forward)
    owner.request("clinic-branch",dict(site,**point,address="Новая точка",contact="Стойка Б"))
    proposed=visit(forward)["branch_change"]
    decision=dict(id=forward,version=proposed["version"],decision="update",reason="Врач подтвердил",
        contact=proposed["contact"],comment="Этаж 2")
    admin.request("logistics-branch-review",decision,expect=403)
    k=key()
    accepted=owner.request("logistics-branch-review",decision,key=k)
    assert owner.request("logistics-branch-review",decision,key=k)==accepted
    assert accepted["revision"]==2
    moved=lambda:doctor.request("fittings",order_id=extra)["history"][0]
    assert moved()["address"]=="Новая точка" and moved()["revision"]==2
    oldref=dict(order_id=extra,id=booked["id"],revision=1)
    tech.request("production-finish",dict(id=operation["id"],order_id=extra,minutes=7,quantity="1"))
    owner.request("fitting-pack",dict(oldref,checked=True),expect=409)
    owner.request("fitting-pack",dict(oldref,revision=2,checked=True))
    owner.request("logistics-shipment-dispatch",shipping)
    driver.request("courier-action",dict(id=forward,step="depart",route_revision=1),expect=409)
    for step in ("depart","arrive","deliver"):
        driver.request("courier-action",dict(id=forward,step=step,route_revision=2,
            shipment_ids=shipping["shipment_ids"],recipient="Врач"))
    inbound=doctor.request("fitting-feedback",dict(oldref,revision=moved()["revision"],decision="fits",
        visit_date=day(5),window_from="14:00",window_to="15:00"))["pickup"]
    actual=visit(inbound)
    assert not actual["branch_check"] and actual["address"]==moved()["pickup_address"]=="Новая точка"
    assert actual["contact"]==moved()["pickup_contact"]=="Стойка Б"
    shipment=launch(inbound)
    arrive(inbound)
    driver.request("courier-action",dict(id=inbound,step="collect",shipment_ids=shipment["shipment_ids"]))
    owner.request("logistics-status",dict(id=inbound,status="completed",shipment_ids=shipment["shipment_ids"]))
    assert moved()["status"]=="completed" and not owner.request("journal",id=extra)["charged"]
    print("Moved fitting OK. Custom address, confirmation, replay, stale route, doctor, delivery and return at new address, 0 charged")
    return order


def digital(f):
    owner,tech,doctor=[sign_in(f[k],f["password"]) for k in ("email","technician","doctor")]
    assert owner.session()["lab_id"]==f["lab"]
    tag=uuid.uuid4().hex[:8]
    cat=owner.request("catalog-item",dict(name="CAD "+tag,sku="DIG-"+tag,unit="шт.",price="4500"))["id"]
    owner.request("production-template",dict(id=cat,steps=[dict(name="Модель",technician_id=tech.session()["id"],minutes=8)]))
    today=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date()
    q=dict(clinic=f["clinic"],doctor_id=f["doctors"][0],catalog_id=cat)
    order=owner.request("journal-create",dict(q,version=owner.request("journal-quote",**q)["version"],
        branch=f["branch"],kind="single",teeth=["11"],shade="A2",due_on=(today+timedelta(days=4)).isoformat(),
        handover_mode="self",input_kinds=["digital"]))["id"]
    task,=owner.request("order",id=order)["tasks"]
    card=lambda: owner.request("journal",id=order)
    unit,=card()["items"]
    data=dict(order_id=order,mode="digital",checkpoints=[task["id"]],contact="Врач",
        visit_date=(today+timedelta(days=1)).isoformat(),window_from="14:00",window_to="15:00")
    first=owner.request("fitting-new",data)
    ref=dict(order_id=order,id=first["id"],revision=1)
    doctor.request("fitting-cancel",dict(ref,reason="Тест"),expect=403)
    owner.request("fitting-cancel",dict(ref,reason="Повторное назначение"))
    assert not owner.request("document-preview",id=order,kind="work_order")["snapshot"].get("fittings")
    first=owner.request("fitting-new",data)
    assert not first["outbound"]
    ref=dict(ref,id=first["id"])
    owner.request("production-source",dict(order_id=order,reference="SCAN-"+tag))
    tech.request("production-finish",dict(order_id=order,id=task["id"],minutes=8))
    owner.request("fitting-pack",dict(ref,checked=True),expect=409)
    model=mesh_upload(doctor,order,"test.stl",TRIANGLE)
    verified=dict(decision="approved",existing_work_confirmed=True,note="Проверено",item_ids=[unit["id"]])
    owner.request("cad-decision",dict(verified,id=model["id"]))
    owner.request("fitting-pack",dict(ref,checked=True))
    live=lambda: next(x for x in doctor.request("fittings",order_id=order)["history"] if x["id"]==first["id"])
    def file_id():
        file,=live()["items"][0]["files"]
        return file["id"]
    assert live()["status"]=="doctor" and file_id()==model["id"]
    with doctor.http.open(ORIGIN+"/api.php?action=cad-download&id="+file_id(),timeout=15) as result:
        assert result.read()==TRIANGLE
    change=mesh_upload(doctor,order,"test.stl",TRIANGLE.replace(b"vertex 1",b"vertex 2"))
    owner.request("cad-decision",dict(verified,id=change["id"]),expect=409)
    reply=doctor.request("fitting-feedback",dict(ref,revision=live()["revision"],decision="fits"))
    assert not reply["pickup"] and live()["status"]=="completed" and not card()["charged"]
    owner.request("cad-decision",dict(verified,id=change["id"]))
    assert file_id()==model["id"]
    print("Digital: cancellation, approved file required, frozen version, no pickup or debt", order)


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
        digital(f)
    finally:
        toggle(f["lab"],False)
