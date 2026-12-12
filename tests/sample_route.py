"""Portal → one stop with two actions → rescheduled pickup → receipt and QC."""
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo
import uuid

from journal_shift import setup, toggle
from smoke import Client
from supply_roles import sign_in


def exercise(f):
    owner, tech, admin = [sign_in(f[k], f["password"]) for k in ("email", "technician", "administrator")]
    driver, buyer = Client(), Client()
    driver.register("Курьер смены", owner.request("invite-courier", {})["token"], f["password"])
    invite = owner.request("invite", dict(id=f["clinic"], clinic_doctor_id=f["doctors"][0]))["token"]
    email = buyer.register("QA врач", invite, f["password"])
    profile = buyer.session()
    assert profile["standalone_pickup"] and profile["clinic_doctor_id"] == f["doctors"][0]
    courier = driver.session()["id"]
    branch = owner.request("clinic-branch", dict(clinic=f["clinic"], name="Филиал " + uuid.uuid4().hex[:6],
        address="Тестовая, 2", contact="Стойка", latitude="56.8", longitude="60.6"))["id"]
    today = datetime.now(ZoneInfo("Asia/Yekaterinburg")).date()
    day, tomorrow = today.isoformat(), (today + timedelta(days=1)).isoformat()
    def visit(rid):
        return owner.request("logistics-item", id=rid)
    def publish(date, ids):
        scope = dict(date=date, courier=courier)
        plan = owner.request("courier-route", **scope)
        groups = [ids] if len(ids) == 2 else []
        if groups:
            assert len(plan["stop_suggestions"]) == 1
            assert plan["stop_suggestions"][0]["window"] == ["15:00:00", "16:00:00"]
        owner.request("courier-publish", dict(scope, points=ids, groups=groups, validator=plan["validator"]))

    request = dict(kind="pickup", visit_date=day, window_from="15:00", window_to="17:00", shipment_count=1)
    buyer.request("logistics-new", request, expect=422)
    buyer.request("logistics-new", dict(request, branch=branch, doctor_id=f["doctors"][1]), expect=403)
    key = str(uuid.uuid4())
    pickup, same = [buyer.request("logistics-new", dict(request, branch=branch), key=key)["id"] for _ in range(2)]
    assert pickup == same
    assert buyer.request("logistics-item", id=pickup)["requested_doctor_id"] == f["doctors"][0]
    member = dict(clinic=f["clinic"], id=profile["id"])
    owner.request("clinic-workspace-profile", dict(member, clinic_doctor_id=f["doctors"][1]))
    buyer.request("logistics-item", id=pickup, expect=404)
    assert not any(v["id"] == pickup for v in buyer.request("logistics"))
    assert not admin.request("journal-sample-options", clinic=f["clinic"], branch=branch, pickup=pickup, doctor_id=f["doctors"][1])
    owner.request("clinic-workspace-profile", dict(member, clinic_doctor_id=f["doctors"][0]))
    sample = visit(pickup)["shipments"][0]["id"]
    scope = dict(clinic=f["clinic"], catalog_id=f["catalog"], doctor_id=f["doctors"][0])
    if not owner.request("journal-quote", **scope)["allow_partial_handoff"]:
        owner.request("journal-policy", dict(clinic=f["clinic"], allow_partial_handoff=True))
    common = dict(scope, branch=branch, kind="single", shade="A2", due_on=tomorrow,
                  version=admin.request("journal-quote", **scope)["version"])
    pending = dict(common, teeth=["21"], handover_mode="self", source="physical", samples=dict(mode="pending"))
    incoming = admin.request("journal-create", pending)["id"]
    other_doctor = dict(scope, doctor_id=f["doctors"][1])
    wrong = admin.request("journal-create", dict(pending, **other_doctor,
        version=admin.request("journal-quote", **other_doctor)["version"]))["id"]
    options = lambda: [o["id"] for o in admin.request("journal-sample-orders", pickup=pickup)]
    assert options() == [incoming] and admin.request("journal", id=incoming)["unassigned_samples"]
    def released():
        return tech.request("production-queue", order=incoming)[0]["source_ready"]
    assert not released()
    link = dict(id=incoming, samples=dict(mode="existing", shipment_ids=[sample]))
    admin.request("journal-sample-link", dict(link, id=wrong), expect=409)
    tech.request("journal-sample-link", link, expect=403)
    key = str(uuid.uuid4())
    for _ in range(2):
        admin.request("journal-sample-link", link, key=key)
    admin.request("journal-sample-link", link, expect=409)
    assert not options() and not released()
    owner.request("status", dict(id=wrong,status="canceled"))
    assert buyer.request("logistics", order=incoming)[0]["id"] == pickup
    print("OK doctor pickup · own requests only, exact branch and doctor, deferred link, replay and wrong doctor rejection")
    outgoing = admin.request("journal-create", dict(common, teeth=["11","12"], handover_mode="delivery", source="digital"))["id"]
    order = lambda: owner.request("journal", id=outgoing)
    owner.request("production-source", dict(order_id=outgoing, reference="Скан QA"))
    for task in tech.request("production-queue", order=outgoing):
        work = dict(order_id=outgoing, id=task["id"])
        tech.request("production-start", work)
        tech.request("production-finish", work)
    owner.request("production-quality", dict(order_id=outgoing, checked=True))
    items = [i["id"] for i in order()["items"]]
    delivery = admin.request("logistics-new", dict(kind="delivery", order_id=outgoing, branch=branch,
        visit_date=day, window_from="14:00", window_to="16:00", item_ids=items))["id"]
    for rid in (pickup,delivery):
        owner.request("logistics-status", dict(id=rid, status="scheduled", courier_id=courier))
    publish(day, [pickup,delivery])
    scheduled = admin.request("journal", id=incoming)["next_pickup"]
    assert scheduled["assigned"] and scheduled["date"] == day and scheduled["start"] == "15:00"
    out = visit(delivery)
    stop = out["route_stop_id"]
    assert stop and stop == visit(pickup)["route_stop_id"]
    first, second = [s["id"] for s in out["shipments"]]
    def run(rid, step, **kw):
        return driver.request("courier-action", dict(id=rid, step=step, route_stop_id=stop, **kw))
    driver.request("courier-action", dict(id=pickup, step="depart", route_stop_id=stop), expect=409)
    owner.request("logistics-shipment-dispatch", dict(id=delivery, courier_id=courier, courier=out["courier"],
        shipment_ids=[first,second]))
    run(pickup, "depart")
    run(pickup, "arrive")
    assert not order()["charged"]
    snapshot = driver.request("courier-route", date=day)
    outbound = next(p for p in snapshot["points"] if p["id"] == delivery)
    package = outbound["shipments"][1]
    assert package["id"] == second and package["in_custody"] and not package["incident"]
    mark = dict(date=day, revision=snapshot["published"]["revision"],
                synced_at=snapshot["synced_at"], marked_at=snapshot["synced_at"])
    report = dict(id=delivery, step="incident", route_stop_id=stop, incident_kind="damaged", shipment_ids=[second],
                  custody_revision=package["custody_revision"], note="Трещина на коробке", offline=mark)
    key = str(uuid.uuid4())
    incident = driver.request("courier-action", report, key=key)
    assert driver.request("courier-action", report, key=key) == incident
    details = visit(delivery)
    assert len(details["incidents"]) == 1 and details["incidents"][0]["id"] == incident["incident_id"]
    assert details["shipments"][1]["holder_id"] == courier and details["shipments"][1]["incident"] == "damaged"
    external = buyer.request("logistics-item", id=delivery)
    assert "incidents" not in external and "incident" not in external["shipments"][1]
    assert any(r["id"] == delivery and int(r["open_incidents"]) == 1 for r in admin.request("logistics"))
    attempt = dict(id=delivery, step="deliver", route_stop_id=stop, shipment_ids=[first,second], recipient="Регистратор")
    driver.request("courier-action", attempt, expect=409)
    assert not order()["charged"] and all(s["state"] == "courier" for s in visit(delivery)["shipments"])
    owner.request("logistics-status", dict(id=delivery, status="completed", shipment_ids=[second], recipient="А"), expect=409)
    close = dict(id=delivery, incident_id=incident["incident_id"], decision="return",
                 resolution="Коробку приняли в лаборатории", confirmed=True)
    admin.request("shipment-incident-close", close, expect=403)
    owner.request("shipment-incident-close", dict(close, confirmed=False), expect=422)
    owner.request("shipment-incident-close", close, expect=409)
    assert not visit(delivery)["incidents"][0]["closed_at"]
    assert driver.request("courier-action", dict(attempt, shipment_ids=[second], offline=mark))["review"]
    assert not order()["charged"]
    run(delivery, "deliver", shipment_ids=[first], recipient="Администратор клиники")
    run(delivery, "problem", note="Вторая коробка возвращается")
    run(pickup, "problem", note="Слепок не готов")
    assert visit(delivery)["shipments"][1]["holder_id"] == courier
    assert visit(pickup)["status"] == "failed" and not released()
    owner.request("logistics-shipment-return", dict(id=delivery, shipment_ids=[second]), expect=409)
    owner.request("shipment-incident-close", close)
    owner.request("shipment-incident-close", close, expect=409)
    assert visit(delivery)["incidents"][0]["decision"] == "return"
    assert visit(delivery)["shipments"][1]["state"] == "origin"
    owner.request("journal-cancel-remainder", dict(id=outgoing, item_ids=items[1:], reason="Отмена после возврата"))
    assert order()["balance"] == 450000 and order()["handed_count"] == 1
    assert visit(delivery)["status"] == "completed"
    print("OK LG02–03 · portal retry, one stop, one delivery, refusal and return, 4500 due")

    owner.request("logistics-reschedule", dict(id=pickup, visit_date=tomorrow, window_from="10:00",
        window_to="12:00", note="Слепок будет готов завтра"))
    assert visit(delivery)["visit_date"] == day and visit(delivery)["route_stop_id"] == stop
    assert not visit(pickup)["route_stop_id"]
    assert admin.request("journal", id=incoming)["next_pickup"]["date"] == tomorrow
    publish(tomorrow, [pickup])
    stop = None
    run(pickup, "depart")
    run(pickup, "arrive")
    key = str(uuid.uuid4())
    for _ in range(2):
        driver.request("courier-action", dict(id=pickup, step="collect", shipment_ids=[sample]), key=key)
    assert not released() and visit(pickup)["status"] == "picked_up"
    assert not admin.request("journal", id=incoming)["next_pickup"]
    box = dict(id=incoming, shipment_id=sample)
    held = visit(pickup)["shipments"][0]
    lost = dict(id=pickup, incident_kind="lost", shipment_ids=[sample], custody_revision=held["custody_revision"],
                note="Коробка не найдена при передаче")
    admin.request("shipment-incident", dict(lost, shipment_ids=[first]), expect=409)
    lost_id = admin.request("shipment-incident", lost)["incident_id"]
    owner.request("shipment-incident", lost, expect=409)
    admin.request("journal-sample-accept", box, expect=409)
    owner.request("logistics-shipment-accept", dict(id=pickup, shipment_ids=[sample]), expect=409)
    assert not released() and visit(pickup)["shipments"][0]["holder_id"] == courier
    owner.request("shipment-incident-close", dict(id=pickup, incident_id=lost_id, decision="resume",
                  resolution="Бирка сверена, место найдено у курьера", confirmed=True))
    owner.request("shipment-incident", lost, expect=409)
    assert not released() and visit(pickup)["shipments"][0]["state"] == "courier"
    print("OK LG incidents · damaged package returned once, only one charged, missing sample held until verified")
    admin.request("journal-sample-accept", box)
    assert not released() and visit(pickup)["status"] == "completed"
    assert [s["action"] for s in reversed(visit(pickup)["shipment_events"])] == ["collect","accept"]
    admin.request("journal-sample-review", dict(box, checked=True, decision="approved"))
    assert released() and order()["balance"] == 450000
    work = dict(order_id=incoming, id=tech.request("production-queue", order=incoming)[0]["id"])
    tech.request("production-start", work)
    tech.request("production-finish", work)
    assert owner.request("journal", id=incoming)["pending_quality"]
    print("OK L2, L3, L7 · only pickup rescheduled, one collection on replay, receipt, inspection and release")
    return email


if __name__ == "__main__":
    f = setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"], False)
