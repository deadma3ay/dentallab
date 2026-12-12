"""Synthetic pilot. A departure cannot move goods, even inside a combined visit."""
import secrets
import uuid
from datetime import date

from journal_shift import toggle
from smoke import Client, owner_token


def main():
    owner, driver = Client(), Client()
    password = secrets.token_urlsafe(24)
    owner.register("QA погрузка", owner_token(), password)
    lab = owner.session()["lab_id"]
    toggle(lab, True)
    driver.register("QA курьер", owner.request("invite-courier", {})["token"], password)
    courier = driver.session()["id"]
    clinic = owner.request("clinic", dict(name="QA совмещение"))["id"]
    branch = owner.request("clinic-branch", dict(clinic=clinic, name="Филиал", address="Тестовая, 1",
        contact="Регистратура", latitude="56.8", longitude="60.6"))["id"]
    day = date(2080, 3, 1).isoformat()
    common = dict(clinic=clinic, branch=branch, visit_date=day)
    pickup = owner.request("logistics-new", dict(common, kind="pickup", window_from="14:00", window_to="16:00"))["id"]
    delivery = owner.request("logistics-new", dict(common, kind="delivery", window_from="15:00", window_to="17:00",
        shipment_count=2, shipment_contents=["Коробка A", "Коробка Б"]))["id"]
    for request in [pickup, delivery]:
        owner.request("logistics-status", dict(id=request, status="scheduled", courier_id=courier))
    scope = dict(date=day, courier=courier)
    def publish(expected):
        plan = owner.request("courier-route", **scope)
        assert bool(plan["stop_suggestions"]) == (expected == 200)
        owner.request("courier-publish",dict(scope, points=[pickup,delivery], groups=[[pickup,delivery]],
            validator=plan["validator"]), expect=expected)
    owner.request("routing-visit", dict(id=delivery, minutes=51))
    publish(409)
    owner.request("routing-visit", dict(id=delivery, minutes=10, latitude="56.9", longitude="60.6"))
    publish(409)
    owner.request("routing-visit", dict(id=delivery, minutes=10))
    publish(200)
    def visit():
        return owner.request("logistics-item", id=delivery)
    out = visit()
    group = out["route_stop_id"]
    depart = dict(id=pickup, route_stop_id=group, step="depart")
    driver.request("courier-action", depart, expect=409)
    assert owner.request("logistics-item", id=pickup)["status"]=="scheduled"
    assert all(s["state"]=="origin" for s in visit()["shipments"])
    first, second = [item["id"] for item in out["shipments"]]
    load = dict(id=delivery, courier_id=courier, courier=out["courier"], shipment_ids=[first])
    owner.request("logistics-shipment-dispatch",dict(load, courier="Другой"),expect=409)
    key = str(uuid.uuid4())
    for _ in range(2):
        owner.request("logistics-shipment-dispatch",load,key=key)
    owner.request("logistics-shipment-dispatch",load,expect=409)
    driver.request("courier-action",depart,expect=409)
    assert [s["state"] for s in visit()["shipments"]]==["courier","origin"]
    owner.request("logistics-shipment-dispatch",dict(load,shipment_ids=[second]))
    driver.request("courier-action",depart)
    assert len(visit()["shipment_events"])==2
    driver.request("courier-action",dict(id=pickup, step="arrive", route_stop_id=group))
    driver.request("courier-action",dict(id=delivery, step="deliver", route_stop_id=group, shipment_ids=[first,second]))
    driver.request("courier-action",dict(id=pickup, step="problem", route_stop_id=group, note="Слепок не готов"))
    assert visit()["status"]=="completed" and owner.request("logistics-item",id=pickup)["status"]=="failed"
    toggle(lab, False)
    print("OK confirmed dispatch · no handoff on departure, two separately loaded packages, independent stop outcomes")


if __name__=="__main__":
    main()
