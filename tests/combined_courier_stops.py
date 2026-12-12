import json
import urllib.parse
import uuid
from datetime import date, timedelta

from smoke import Client, ORIGIN
from supply_roles import sign_in


def main():
    with open("server/private/browser-fixture.json", encoding="utf-8") as file:
        fixture = json.load(file)
    owner = sign_in(fixture["email"], fixture["password"])
    courier = sign_in(fixture["courier_email"], fixture["password"])
    driver = courier.session()
    suffix = uuid.uuid4().hex[:8]
    clinic = owner.request("clinic", dict(name="QA совмещённые визиты " + suffix))["id"]
    point = dict(clinic=clinic, name="QA филиал", address="Проверочная улица, 73", contact="QA контакт")
    branch = owner.request("clinic-branch", point)["id"]
    other_branch = owner.request("clinic-branch", dict(point, name="QA другой филиал"))["id"]
    buyer = Client()
    buyer.register("QA клиника", owner.request("invite", dict(id=clinic))["token"], fixture["password"])
    visit_day = date(2080, 1, 1) + timedelta(days=int(suffix, 16) % 3100)
    day = visit_day.isoformat()
    catalog = owner.request("catalog-item", dict(name="QA конструкция", sku="STOP-" + suffix, unit="шт.", price="120"))["id"]
    owner.request("production-template", dict(id=catalog,
        steps=[dict(name="QA готовая работа", assignee="QA техник", minutes=10)]))
    delivery_order = owner.request("new-order", dict(clinic=clinic, branch=branch, title="QA доставка " + suffix,
        source="digital", priority="normal", due_on=day, items=[dict(catalog_id=catalog, quantity=1)]))["id"]
    owner.request("status", dict(id=delivery_order, status="accepted"))
    owner.request("production-source", dict(order_id=delivery_order, reference="QA"))
    task = owner.request("order", id=delivery_order)["tasks"][0]
    owner.request("production-finish", dict(order_id=delivery_order, id=task["id"], minutes=10))
    owner.request("production-quality", dict(order_id=delivery_order, item_id=task["item_id"], checked=True))
    pickup_options = dict(visit_date=day, kind="pickup", window_from="10:00", window_to="12:00")
    buyer.request("logistics-new", pickup_options, expect=422)
    pickup = buyer.request("logistics-new", dict(pickup_options, branch=branch))["id"]
    unrelated = buyer.request("logistics-new", dict(pickup_options, branch=other_branch))["id"]
    different_window = buyer.request("logistics-new", dict(pickup_options, branch=branch, window_from="14:00", window_to="15:00"))["id"]
    delivery = owner.request("logistics-new", dict(order_id=delivery_order, kind="delivery", visit_date=day,
        window_from="11:00", window_to="13:00"))["id"]
    for request in (pickup, unrelated, different_window, delivery):
        owner.request("logistics-status", dict(id=request, status="scheduled", courier_id=driver["id"]))
    scope = dict(courier=driver["id"], date=day)
    plan = owner.request("courier-route", **scope)
    assert len(plan["stop_suggestions"]) == 1
    suggestion = plan["stop_suggestions"][0]
    assert set(suggestion["ids"]) == {pickup, delivery} and suggestion["window"] == ["11:00:00", "12:00:00"]
    assert courier.request("courier-route", date=day)["points"] == []
    route = dict(scope, validator=plan["validator"], points=[pickup, delivery, unrelated, different_window])
    owner.request("courier-publish", dict(route, groups=[[delivery, unrelated]]), expect=409)
    owner.request("courier-publish", dict(route, points=[pickup, delivery, different_window, unrelated],
        groups=[[delivery, different_window]]), expect=409)
    owner.request("courier-publish", dict(route, groups=[[pickup, delivery]]))
    published = courier.request("courier-route", date=day)
    points = {row["id"]: row for row in published["points"]}
    stop = points[pickup]["route_stop_id"]
    assert stop and stop == points[delivery]["route_stop_id"]
    assert points[unrelated]["route_stop_id"] is None
    assert points[pickup]["window_from"] == "10:00:00" and points[delivery]["window_to"] == "13:00:00"
    courier.request("courier-action", dict(id=pickup, step="depart"), expect=409)
    departure = dict(id=pickup, step="depart", route_stop_id=stop)
    key = str(uuid.uuid4())
    courier.request("courier-action", departure, key=key)
    courier.request("courier-action", departure, key=key)
    courier.request("courier-action", dict(id=delivery, step="arrive", route_stop_id=stop))
    courier.request("courier-action", dict(id=delivery, step="deliver", route_stop_id=stop))
    courier.request("courier-action", dict(id=pickup, step="problem", route_stop_id=stop, note="Слепок ещё не готов"))
    assert owner.request("order", id=delivery_order)["status"] == "delivered"
    done = owner.request("logistics-item", id=delivery)
    waiting = owner.request("logistics-item", id=pickup)
    assert done["status"] == "completed" and waiting["status"] == "failed"
    assert [row["status"] for row in waiting["events"]].count("on_way") == 1
    assert [row["status"] for row in done["events"]].count("arrived") == 1
    owner.request("logistics-reschedule", dict(id=pickup, visit_date=(visit_day+timedelta(days=1)).isoformat(),
        window_from="10:00", window_to="12:00", note="Подтвердили готовность на завтра"))
    assert owner.request("logistics-item", id=pickup)["route_stop_id"] is None
    assert owner.request("logistics-item", id=delivery)["route_stop_id"] == stop
    url = ORIGIN + "/api.php?" + urllib.parse.urlencode(dict(action="courier-route-pdf", **scope, version=1))
    with owner.http.open(url) as response:
        assert response.headers["Content-Type"] == "application/pdf" and response.read().startswith(b"%PDF-")
    print("OK: compatible shared stop, separate actions and results, duplicate departure, rescheduled pickup, archived PDF")


if __name__ == "__main__":
    main()
