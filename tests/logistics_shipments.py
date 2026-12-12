import json
import uuid
from datetime import date, timedelta

from smoke import Client
from supply_roles import sign_in


def main():
    with open("server/private/browser-fixture.json", encoding="utf-8") as file:
        fixture = json.load(file)
    owner = sign_in(fixture["email"], fixture["password"])
    courier = sign_in(fixture["courier_email"], fixture["password"])
    driver = courier.session()
    suffix = uuid.uuid4().hex[:8]
    day = (date(2080, 1, 1) + timedelta(days=int(suffix, 16) % 3100)).isoformat()
    clinic = owner.request("clinic", dict(name="QA отправления " + suffix))["id"]
    branch = owner.request("clinic-branch", dict(clinic=clinic, name="QA филиал", address="Проверочная улица, 73",
        contact="QA контакт"))["id"]
    buyer = Client()
    buyer.register("QA клиника", owner.request("invite", dict(id=clinic))["token"], fixture["password"])
    base = dict(branch=branch, visit_date=day, window_from="10:00", window_to="12:00", shipment_count=2)
    pickup = buyer.request("logistics-new", dict(base, kind="pickup", shipment_contents=["Слепок", "Модель"]))["id"]
    catalog = owner.request("catalog-item", dict(name="QA конструкция", sku="PACK-" + suffix, unit="шт.", price="120"))["id"]
    owner.request("production-template", dict(id=catalog,
        steps=[dict(name="QA работа", assignee="QA техник", minutes=10)]))
    order = owner.request("new-order", dict(pickup=pickup, clinic=clinic, branch=branch, source="physical", priority="normal",
        due_on=day, title="QA физический заказ " + suffix, items=[dict(catalog_id=catalog, quantity=1)]))["id"]
    owner.request("status", dict(id=order, status="accepted"))
    task = owner.request("order", id=order)["tasks"][0]["id"]
    work = dict(order_id=order, id=task)
    owner.request("production-start", work, expect=409)
    owner.request("logistics-status", dict(id=pickup, status="scheduled", courier_id=driver["id"]))
    scope = dict(courier=driver["id"], date=day)
    plan = owner.request("courier-route", **scope)
    owner.request("courier-publish", dict(scope, validator=plan["validator"], points=[pickup]))
    route = courier.request("courier-route", date=day)
    first, second = [row["id"] for row in route["points"][0]["shipments"]]
    assert [row["contents"] for row in route["points"][0]["shipments"]] == ["Слепок", "Модель"]
    courier.request("courier-action", dict(id=pickup, step="depart"))
    courier.request("courier-action", dict(id=pickup, step="arrive"))
    courier.request("courier-action", dict(id=pickup, step="collect"), expect=422)
    courier.request("courier-action", dict(id=pickup, step="collect", shipment_ids=[str(uuid.uuid4())]), expect=409)
    take_one = dict(id=pickup, step="collect", shipment_ids=[first])
    key = str(uuid.uuid4())
    assert courier.request("courier-action", take_one, key=key)["status"] == "on_way"
    courier.request("courier-action", take_one, key=key)
    courier.request("courier-action", take_one, expect=409)
    owner.request("logistics-shipment-accept", dict(id=pickup, shipment_ids=[first]))
    partial = owner.request("logistics-item", id=pickup)
    assert partial["status"] == "on_way" and [item["state"] for item in partial["shipments"]] == ["received", "origin"]
    assert [event["action"] for event in partial["shipment_events"]] == ["accept", "collect"]
    owner.request("production-start", work, expect=409)
    courier.request("courier-action", dict(id=pickup, step="collect", shipment_ids=[second]))
    assert owner.request("logistics-item", id=pickup)["status"] == "picked_up"
    owner.request("production-start", work, expect=409)
    owner.request("logistics-shipment-accept", dict(id=pickup, shipment_ids=[second]))
    assert owner.request("logistics-item", id=pickup)["status"] == "completed"
    owner.request("production-start", work)

    outbound = owner.request("logistics-new", dict(base, clinic=clinic, kind="delivery",
        shipment_contents=["Коробка A", "Коробка B"]))["id"]
    owner.request("logistics-status", dict(id=outbound, status="scheduled", courier_id=driver["id"]))
    owner.request("logistics-status", dict(id=outbound, status="on_way"))
    out_first, out_second = [row["id"] for row in owner.request("logistics-item", id=outbound)["shipments"]]
    owner.request("logistics-status", dict(id=outbound, status="completed", shipment_ids=[out_first]))
    owner.request("logistics-status", dict(id=outbound, status="failed", note="QA получатель принял одно место"))
    owner.request("logistics-status", dict(id=outbound, status="scheduled", courier="QA другой курьер"), expect=409)
    owner.request("logistics-shipment-return", dict(id=outbound, shipment_ids=[out_second]))
    owner.request("logistics-status", dict(id=outbound, status="scheduled", courier="QA другой курьер"))
    outbound_state = owner.request("logistics-item", id=outbound)
    assert [item["state"] for item in outbound_state["shipments"]] == ["received", "origin"]
    assert outbound_state["shipment_events"][0]["action"] == "return_to_lab"
    print("OK: package counts, partial physical acceptance, no duplicate handoffs and accountable courier reassignment")


if __name__ == "__main__":
    main()
