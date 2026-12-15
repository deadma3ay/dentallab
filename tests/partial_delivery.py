"""One package per unit in the pilot. No debt before recipient confirmation."""
from datetime import datetime
import uuid
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from supply_roles import sign_in
from smoke import Client


def exercise(f, cancel=False):
    day = datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    owner, tech, admin = [sign_in(f[k], f["password"]) for k in ("email", "technician", "administrator")]
    driver = Client()
    driver.register("Курьер смены", owner.request("invite-courier", {})["token"], f["password"])
    courier = driver.session()["id"]
    owner.request("production-template", dict(id=f["catalog"], steps=[
        dict(name="Изготовить коронку", technician_id=tech.session()["id"], minutes=10)]))
    scope = dict(clinic=f["clinic"], catalog_id=f["catalog"], doctor_id=f["doctors"][0])
    policy = dict(clinic=f["clinic"], allow_partial_handoff=True)
    if not owner.request("journal-quote", **scope)["allow_partial_handoff"]:
        owner.request("journal-policy", policy)
    quote = admin.request("journal-quote", **scope)
    create = dict(scope, teeth=["11", "12"], shade="A2", due_on=day, kind="single", source="digital",
                  handover_mode="delivery", version=quote["version"])
    admin.request("journal-create", create, expect=422)
    order = admin.request("journal-create", dict(create, branch=f["branch"]))["id"]
    read = lambda: owner.request("journal", id=order)
    ids = [i["id"] for i in read()["items"]]
    owner.request("production-source", dict(order_id=order, reference="SCAN-TEST"))
    for i, task in enumerate(tech.request("production-queue", order=order)):
        data = dict(order_id=order, id=task["id"])
        tech.request("production-start", data)
        tech.request("production-finish", data)
        owner.request("production-quality", dict(order_id=order, checked=True, item_id=ids[i]))
        card = owner.request("order", id=order)
        assert card["delivery_draft"]["address"] == "Тестовая, 1" and len(card["delivery_positions"]) == i+1
    assert read()["command"] == "delivery"
    admin.request("journal-handoff", dict(id=order, item_ids=ids, handed_on=day, recipient="Чужой"), expect=409)
    common = dict(order_id=order, branch=f["branch"], visit_date=day, kind="delivery", contact="Стойка",
                  window_from="08:00", window_to="20:00", item_ids=ids[::-1])
    visit = admin.request("logistics-new", dict(common, shipment_count=1, shipment_contents=["Неверно"]))["id"]
    admin.request("logistics-new", common, expect=409)
    detail = lambda: owner.request("logistics-item", id=visit)
    owner.request("logistics-status", dict(id=visit, status="scheduled", courier_id=courier))
    row = detail()
    first, second = [s["id"] for s in row["shipments"]]
    assert row["receipt_required"] and row["positions"][0]["shipment_id"] == second
    assert row["positions"][1]["shipment_id"] == first and not owner.request("order", id=order)["delivery_draft"]
    route = dict(date=day, courier=courier)
    plan = owner.request("courier-route", **route)
    owner.request("courier-publish", dict(route, points=[visit], validator=plan["validator"]))
    point = driver.request("courier-route", date=day)["points"][0]
    assert point["receipt_required"] and "price" not in str(point) and "Коронка" not in str(point)
    driver.request("courier-action", dict(id=visit, step="depart"), expect=409)
    dispatch = dict(id=visit, courier_id=courier, courier=row["courier"], shipment_ids=[first,second])
    owner.request("logistics-shipment-dispatch", dispatch)
    driver.request("courier-action", dict(id=visit, step="depart"))
    driver.request("courier-action", dict(id=visit, step="arrive"))
    assert not read()["handoffs"] and read()["status"] == "transferred"
    deliver = dict(id=visit, step="deliver", shipment_ids=[second])
    driver.request("courier-action", deliver, expect=422)
    assert all(s["state"] == "courier" for s in detail()["shipments"])
    key = str(uuid.uuid4())
    deliver["recipient"] = "Регистратор А"
    for _ in range(2):
        result = driver.request("courier-action", deliver, key=key)
        assert result["status"] == "on_way" and "charged" not in result
    driver.request("courier-action", deliver, expect=409)
    part = read()
    assert part["handed_count"] == 1 and part["charged"] == 450000 and part["active"]
    assert part["items"][0]["handoff_id"] and not part["items"][1]["handoff_id"]
    assert [s["state"] for s in detail()["shipments"]] == ["courier","received"]
    act = admin.request("document-preview", id=order, kind="act", handoff_id=part["handoffs"][0]["id"])
    assert act["total"] == 450000 and act["snapshot"]["handoff"]["mode"] == "delivery"
    assert act["snapshot"]["items"][0]["name"].endswith("11")
    papers=lambda: admin.request("order-documents",id=order,with_handoffs="1")
    pending=lambda client: {r["id"]:r["office_action"] for r in client.request("orders",status="attention")["rows"]}
    assert pending(admin)[order]==pending(owner)[order]=="act"
    choose=lambda: [r for r in admin.request("document-orders",with_handoffs="1") if r["id"]==order]
    assert choose()[0]["by_handoff"] and not any(r["id"]==order for r in admin.request("document-orders"))
    partial=papers()
    assert not partial["can_bill"] and not partial["covered"] and not partial["free"]
    assert len(partial["handoffs"])==1 and partial["handoffs"][0]["contents"].endswith("11")
    assert partial["handoffs"][0]["recipient"]=="Регистратор А" and partial["handoffs"][0]["total"]==450000
    admin.request("document-preview",id=order,kind="invoice",expect=409)
    if not cancel:
        issue=dict(id=order,kind="act",handoff_id=act["handoff_id"],preview_hash=act["preview_hash"])
        first_id=admin.request("issue",issue)["id"]
        assert papers()["handoffs"][0]["act_id"]==first_id and not choose()
        assert order not in pending(admin)
    assert [i["production_state"] for i in owner.request("order", id=order)["items"]] == ["delivered","transferred"]
    print("OK LG03 · reverse package mapping, required recipient, 1 delivered, 1 held, 4500 charged")
    if cancel:
        command = dict(id=order, item_ids=ids[1:], reason="Отмена после возврата")
        owner.request("journal-cancel-remainder", command, expect=409)
        driver.request("courier-action", dict(id=visit, step="problem", note="Вторая коробка возвращается"))
        owner.request("journal-cancel-remainder", command, expect=409)
        owner.request("logistics-shipment-return", dict(id=visit, shipment_ids=[first]))
        owner.request("journal-cancel-remainder", command)
        final = read()
        assert final["status"] == "delivered" and final["balance"] == final["total"] == 450000
        assert final["canceled_count"] == 1 and len(final["handoffs"]) == 1
        assert [s["state"] for s in detail()["shipments"]] == ["origin","received"]
        assert detail()["status"] == "completed" and not detail()["next"]
        print("OK returned package · cancellation locked in transit, confirmed handoff and 4500 retained")
        return
    owner.request("logistics-status", dict(id=visit, status="completed", shipment_ids=[first], recipient="Регистратор Б"))
    final = read()
    assert final["status"] == "delivered" and final["balance"] == 900000 and len(final["handoffs"]) == 2
    assert detail()["status"] == "completed"
    previous=part["handoffs"][0]["id"]
    following=next(h["id"] for h in final["handoffs"] if h["id"]!=previous)
    repeat=admin.request("document-preview",id=order,kind="act",handoff_id=previous)
    second_act=admin.request("document-preview",id=order,kind="act",handoff_id=following)
    assert repeat["total"]==second_act["total"]==450000
    assert len(repeat["snapshot"]["items"])==len(second_act["snapshot"]["items"])==1
    assert repeat["snapshot"]["items"][0]["name"].endswith("11")
    assert second_act["snapshot"]["items"][0]["name"].endswith("12")
    completed=papers()
    assert pending(admin)[order]=="act"
    assert completed["can_bill"] and choose()[0]["by_handoff"]
    assert [r["act_id"] for r in completed["handoffs"]]==[first_id,None]
    assert [r["contents"].split(" · ")[-1] for r in completed["handoffs"]]==["11","12"]
    assert [r["total"] for r in completed["handoffs"]]==[450000,450000]
    assert admin.request("issue",issue)["id"]==first_id
    admin.request("issue",dict(issue,handoff_id=following),expect=409)
    assert len(papers()["documents"])==1 and read()["balance"]==900000
    print("OK delivery · office confirmed remainder, two receipts, 9000 due")


if __name__ == "__main__":
    f = setup()
    try:
        exercise(f)
        exercise(f, cancel=True)
    finally:
        toggle(f["lab"], False)
