import json
import subprocess
import uuid
from urllib.parse import urlencode

from smoke import Client, ORIGIN, owner_token
from supply_roles import sign_in


def calculation_fixture(job, action, solution=None):
    subprocess.run(
        ["php8.5", "tests/routing_calculation_fixture.php", job, action],
        input=json.dumps(solution), text=True, check=True,
    )


def transport_fixture(job, cap, replies, outcome, budget=None):
    scenario = dict(cap=cap, responses=replies, expect=dict(outcome=outcome, requests=len(replies)))
    if budget is not None:
        scenario["budget"] = budget
    calculation_fixture(job, "yandex", scenario)


def check_combined_calculation(owner, courier, second_id, clinic):
    day = "2038-12-02"
    driver = courier.session()["id"]
    for driver_id in (driver, second_id):
        owner.request("routing-shift", dict(date=day, courier=driver_id, **{"from": "09:00", "to": "18:00"}))
    branch_data = dict(clinic=clinic, name="QA совмещённый филиал", address="QA улица 1", contact="QA контакт",
                       latitude="56.84", longitude="60.63")
    branch = owner.request("clinic-branch", branch_data)["id"]
    other_branch = owner.request("clinic-branch", dict(branch_data, name="QA соседний филиал"))["id"]
    catalog = owner.request("catalog-item", dict(name="QA конструкция", sku="GROUPED-ROUTE", unit="шт.", price="120"))["id"]
    owner.request("production-template", dict(id=catalog, steps=[dict(name="QA изготовление", assignee="QA техник", minutes=10)]))
    order_id = owner.request("new-order", dict(clinic=clinic, branch=branch, title="QA готовая конструкция",
        source="digital", priority="normal", due_on=day, items=[dict(catalog_id=catalog, quantity=1)]))["id"]
    owner.request("status", dict(id=order_id, status="accepted"))
    owner.request("production-source", dict(order_id=order_id, reference="QA"))
    current_order = owner.request("order", id=order_id)
    task = current_order["tasks"][0]
    owner.request("production-finish", dict(order_id=order_id, id=task["id"], minutes=10))
    owner.request("production-quality", dict(order_id=order_id, item_id=task["item_id"], checked=True))
    base = dict(clinic=clinic, branch=branch, visit_date=day, kind="pickup", window_from="10:00", window_to="12:00")
    pickup = owner.request("logistics-new", base)["id"]
    delivery = owner.request("logistics-new", dict(base, kind="delivery", order_id=order_id,
        window_from="11:00", window_to="13:00"))["id"]
    owner.request("logistics-status", dict(id=delivery, status="scheduled", courier_id=driver))
    neighbor = owner.request("logistics-new", dict(base, branch=other_branch))["id"]
    wrong_window = owner.request("logistics-new", dict(base, window_from="13:30", window_to="14:30"))["id"]
    narrow_overlap = owner.request("logistics-new", dict(base, window_to="11:05"))["id"]
    wrong_coordinate = owner.request("logistics-new", base)["id"]
    owner.request("routing-visit", dict(id=wrong_coordinate, latitude="56.85", longitude="60.63"))
    other_driver = owner.request("logistics-new", base)["id"]
    owner.request("logistics-status", dict(id=other_driver, status="scheduled", courier_id=second_id))

    snapshot = owner.request("routing-inputs", date=day)
    assert snapshot["ready"], snapshot["issues"]
    grouped = [stop for stop in snapshot["stops"] if len(stop["visit_ids"]) > 1]
    assert len(grouped) == 1
    assert set(grouped[0]["visit_ids"]) == {pickup, delivery} and grouped[0]["window"] == ["11:00:00", "12:00:00"]
    assert {stop["visit_ids"][0] for stop in snapshot["stops"] if len(stop["visit_ids"]) == 1} == {
        neighbor, wrong_window, narrow_overlap, wrong_coordinate, other_driver,
    }

    codes = {stop["id"]: f"visit-{i}" for i, stop in enumerate(snapshot["stops"], 1)}
    driver_tag = next(f"courier-{i}" for i, vehicle in enumerate(snapshot["vehicles"], 1) if vehicle["id"] == driver)
    address_id = codes[grouped[0]["id"]]
    grouped_fields = dict(id=address_id, time_window="11:00:00-12:00:00", service_duration_s=1200,
                          required_tags=[driver_tag], can_be_merged=False, type="delivery", depot_id="lab")
    job = owner.request("routing-calculate", dict(date=day))["id"]
    provider_id = "45c206a8-6fac1ab2-65d71a0c-cc3891be"
    provider_point = dict(node=dict(value={"id": address_id}), arrival_time_s=41400)
    response = dict(id=provider_id, result=dict(routes=[dict(vehicle_id=driver_tag, route=[provider_point])],
        dropped_locations=[dict(id=code) for code in codes.values() if code != address_id]))
    transport_fixture(job, 2, [
        dict(path="/add/mvrp", payload=True, expected_locations=[grouped_fields], reply=[202, {"id": provider_id}]),
        dict(path=f"/result/mvrp/{provider_id}", reply=[200, response]),
    ], "ready")
    calculated = owner.request("routing-calculation", date=day)["calculation"]["result"]["routes"][0]["stops"][0]
    assert {row["kind"] for row in calculated["visits"]} == {"pickup", "delivery"}
    assert next(row for row in calculated["visits"] if row["id"] == delivery)["order_number"]
    owner.request("routing-publish", dict(id=job))
    points = {row["id"]: row for row in courier.request("courier-route", date=day)["points"]}
    stop_id = points[pickup]["route_stop_id"]
    assert stop_id and points[delivery]["route_stop_id"] == stop_id and points[pickup]["eta_seconds"] == 41400
    courier.request("courier-action", dict(id=pickup, route_stop_id=stop_id, step="depart"))
    courier.request("courier-action", dict(id=delivery, route_stop_id=stop_id, step="arrive"))
    courier.request("courier-action", dict(id=delivery, route_stop_id=stop_id, step="deliver"))
    courier.request("courier-action", dict(id=pickup, route_stop_id=stop_id, step="problem", note="QA слепок не готов"))
    owner.request("logistics-reschedule", dict(id=pickup, visit_date="2038-12-03", window_from="10:00",
        window_to="12:00", note="QA перенос забора"))
    assert owner.request("logistics-item", id=pickup)["route_stop_id"] is None
    assert owner.request("logistics-item", id=delivery)["route_stop_id"] == stop_id
    assert owner.request("order", id=order_id)["status"] == "delivered"


def main():
    with open("server/private/browser-fixture.json", encoding="utf-8") as file:
        fixture = json.load(file)
    owner = Client()
    owner.register("QA маршрутизация", owner_token(), fixture["password"])
    buyer = sign_in(fixture["clinic_email"], fixture["password"])
    courier = Client()
    courier.register("QA курьер", owner.request("invite-courier", {})["token"], fixture["password"])
    driver = courier.session()
    date = "2038-12-01"
    clinic = owner.request("clinic", dict(name="QA клиника"))["id"]
    point = dict(clinic=clinic, name="QA филиал", address="Проверочная улица, 73", contact="QA частный контакт")
    created = owner.request("clinic-branch", point)
    branch = created["id"]
    base = dict(clinic=clinic, branch=branch, visit_date=date, window_from="10:00", window_to="12:00")
    pickup = owner.request("logistics-new", dict(base, kind="pickup", comment="QA внутренний комментарий"))["id"]
    owner.request("logistics-status", dict(id=pickup, status="scheduled", courier_id=driver["id"]))
    scope = dict(date=date, courier=driver["id"])
    buyer.request("routing-inputs", expect=403, **scope)
    courier.request("routing-inputs", expect=403, **scope)
    buyer.request("routing-calculation", expect=403, **scope)
    courier.request("routing-calculate", scope, expect=403)
    owner.request("routing-calculate", scope, expect=409)
    empty = owner.request("routing-inputs", **scope)
    assert {"coordinates_missing", "depot_missing", "shift_missing"} <= {item["code"] for item in empty["issues"]}
    owner.request("routing-depot", dict(latitude="91", longitude="60", minutes=10), expect=422)
    owner.request("routing-depot", dict(latitude="56,834", longitude="60.610", minutes=10))
    owner.request("routing-shift", dict(scope, **{"from": "13:00", "to": "18:00"}))
    geocoded = owner.request("clinic-branch", dict(point, **created, latitude="56.84", longitude="60.63"))
    outside = owner.request("routing-inputs", **scope)
    assert outside["pending"][0]["point_source"] == "branch"
    assert "outside_shift" in {item["code"] for item in outside["issues"]}
    owner.request("routing-shift", dict(scope, **{"from": "09:00", "to": "18:00"}, finish_latitude="56.83", finish_longitude="60.59"))
    ready = owner.request("routing-inputs", **scope)
    assert ready["ready"] and ready["mode"] == "svrp"
    assert ready["vehicles"][0]["start"] == {"lat": 56.834, "lon": 60.61}
    assert ready["vehicles"][0]["finish"] == {"lat": 56.83, "lon": 60.59}
    assert ready["fingerprint"] != outside["fingerprint"]
    assert "QA частный контакт" not in repr(ready) and "QA внутренний комментарий" not in repr(ready)
    owner.request("routing-visit", dict(id=pickup, latitude="56.85", longitude="60.64", minutes=13, urgent=True))
    later = owner.request("logistics-new", dict(base, kind="delivery", window_from="15:00", window_to="16:00"))["id"]
    all_day = owner.request("routing-inputs", date=date)
    assert all_day["mode"] == "mvrp" and {item["id"] for item in all_day["pending"]} == {pickup, later}
    override = next(item for item in all_day["pending"] if item["id"] == pickup)
    assert override["point_source"] == "request" and override["urgent"] and override["service_minutes"] == 13
    owner.request("clinic-branch", dict(point, **geocoded, address="Другой адрес", latitude="56.84", longitude="60.63"))
    assert owner.request("clinic-branches", clinic=clinic)[0]["latitude"] is None
    assert next(item for item in owner.request("routing-inputs", date=date)["pending"] if item["id"] == later)["point_source"] == "snapshot"
    # A branch move now requires a recorded decision for each affected visit.
    owner.request("routing-calculate",dict(date=date),expect=409)
    review=owner.request("routing-inputs",date=date)
    changed=[issue["visit_id"] for issue in review["issues"] if issue["code"]=="branch_check"]
    assert later in changed
    for visit in changed:
        version=owner.request("logistics-item",id=visit)["branch_change"]["version"]
        owner.request("logistics-branch-review",dict(id=visit,decision="keep",version=version,reason="Подтверждён прежний адрес"))
    plan = owner.request("courier-route", **scope)
    day_scope = dict(date=date)
    job = owner.request("routing-calculate", day_scope)["id"]
    assert job == owner.request("routing-calculate", day_scope)["id"]
    assert owner.request("routing-calculation", **day_scope)["calculation"]["state"] == "queued"
    assert owner.request("routing-calculation", **scope)["calculation"] is None
    calculation_fixture(job, "claim")
    answer = dict(routes=[dict(courier_id=driver["id"], stops=[dict(stop=pickup, arrival_seconds=37800)])],
                  excluded=[dict(stop=later, reason="time_window")])
    calculation_fixture(job, "finish", dict(answer, excluded=[]))
    assert owner.request("routing-calculation", **day_scope)["calculation"]["state"] == "failed"
    retry = owner.request("routing-calculate", day_scope)["id"]
    assert retry != job
    provider_id = "45c206a8-6fac1ab2-65d71a0c-cc3891be"
    transport_fixture(retry, 1, [], "permit_refused", budget=499)
    transport_fixture(retry, 1, [dict(path="/add/mvrp", payload=True, reply=[202, {"id": provider_id}])], "waiting")
    assert owner.request("routing-calculation", **day_scope)["calculation"]["state"] == "provider_waiting"
    transport_fixture(retry, 1, [], "waiting")
    poll = f"/result/mvrp/{provider_id}"
    transport_fixture(retry, 2, [dict(path=poll, reply=[0, None])], "poll_unavailable")
    point = dict(node=dict(value={"id": "visit-1"}), arrival_time_s=37800, waiting_duration_s=300, transit_duration_s=600)
    origin = dict(node=dict(value={"id": "lab"}))
    lab_return = dict(node=dict(value={"id": "lab"}), transit_duration_s=400)
    finish = dict(node=dict(value={"id": "courier-1-finish"}), transit_duration_s=200)
    dropped = dict(id="visit-2", detailed_drop_reason=[dict(reason="hard_time_window")])
    reply = dict(id=provider_id, result=dict(
        routes=[dict(vehicle_id="courier-1", route=[origin, point, lab_return, finish])], dropped_locations=[dropped]))
    transport_fixture(retry, 4, [dict(path=poll, reply=[202, {}]), dict(path=poll, reply=[200, reply])], "ready")
    proposal = owner.request("routing-calculation", **day_scope)["calculation"]
    assert proposal["state"] == "ready"
    assert proposal["result"]["routes"][0]["stops"][0]["arrival_seconds"] == 37800
    assert proposal["result"]["routes"][0]["stops"][0]["service_start_seconds"] == 38100
    comparison = proposal["result"]["comparison"][0]
    assert comparison["published"] is None
    assert comparison["proposed"] == dict(stops=1, covered_windows=1, window_violations=0, travel_seconds=1200)
    assert proposal["result"]["excluded"][0]["visit_ids"] == [later]
    assert owner.request("courier-route", **scope)["validator"] == plan["validator"]
    uncertain = owner.request("routing-calculate", scope)["id"]
    transport_fixture(uncertain, 3, [dict(path="/add/svrp", payload=True, reply=[0, None])], "submission_unknown")
    assert owner.request("routing-calculate", scope)["id"] == uncertain
    transport_fixture(uncertain, 3, [], "unavailable")
    owner.request("routing-visit", dict(id=pickup, latitude="56.85", longitude="60.64", minutes=14, urgent=True))
    owner.request("routing-calculate",scope,expect=409)
    review=owner.request("routing-calculation",**day_scope)["submissions"]["pending"]
    assert [r["id"] for r in review]==[uncertain]
    outcome=owner.request("routing-reconcile",dict(id=uncertain,confirmed=True,decision="absent",reference="TEST-429"))
    assert outcome["status"]=="stale"
    late = owner.request("routing-calculate", scope)["id"]
    assert late != uncertain
    calculation_fixture(late, "claim")
    owner.request("courier-publish", dict(scope, validator=plan["validator"], points=[pickup]), expect=409)
    plan = owner.request("courier-route", **scope)
    owner.request("courier-publish", dict(scope, validator=plan["validator"], points=[pickup]))
    courier.request("courier-action", dict(id=pickup, step="depart"), expect=409)
    courier.request("courier-action", dict(id=pickup, step="depart",route_revision=1))
    courier.request("courier-action", dict(id=pickup, step="arrive",route_revision=1))
    calculation_fixture(late, "finish", dict(answer, excluded=[]))
    status = owner.request("routing-calculation", **scope)
    assert status["calculation"]["state"] == "stale" and status["calculation"]["result"] is None
    assert status["day_replan"]
    auto = owner.request("routing-calculation", **day_scope)["calculation"]
    assert auto["state"] == "queued" and auto["id"] != retry
    assert set(auto["replan_reasons"]) == {"on_way", "arrived"}
    delay_key = str(uuid.uuid4())
    for _ in range(2):
        courier.request("courier-action", dict(id=pickup, step="delay", minutes=20,route_revision=1), key=delay_key)
    events = owner.request("logistics-item", id=pickup)["events"]
    assert [event["status"] for event in events].count("routing_delay") == 1
    underway = owner.request("routing-inputs", date=date)
    assert [item["id"] for item in underway["fixed"]] == [pickup]
    assert [item["id"] for item in underway["pending"]] == [later]
    assert underway["vehicles"][0]["last_confirmed"]["visit_id"] == pickup
    assert underway["vehicles"][0]["start"] == {"lat": 56.85, "lon": 60.64}
    assert underway["vehicles"][0]["delay_until"]
    owner.request("routing-visit", dict(id=pickup, latitude="", longitude="", minutes=10), expect=409)
    owner.request("routing-publish", dict(id=retry), expect=409)
    courier.request("routing-publish", dict(id=retry), expect=403)

    second = Client()
    second.register("QA другой курьер", owner.request("invite-courier", {})["token"], fixture["password"])
    second_id = second.session()["id"]
    owner.request("routing-shift", dict(date=date, courier=second_id, **{"from": "09:00", "to": "18:00"}))
    revised = dict(base, address="Другой адрес", window_from="15:00", window_to="17:00")
    extra = owner.request("logistics-new", dict(revised, kind="return"))["id"]
    excluded = owner.request("logistics-new", dict(revised, kind="pickup"))["id"]
    assert owner.request("routing-calculation", **day_scope)["calculation"]["state"] == "needs_input"
    for visit in (extra, excluded):
        owner.request("routing-visit", dict(id=visit, latitude="56.84" if visit == extra else "56.86",
            longitude="60.63", urgent=(visit == extra)))
    replanned = owner.request("routing-calculation", **day_scope)["calculation"]
    next_job = owner.request("routing-calculate", day_scope)["id"]
    assert next_job == replanned["id"] and replanned["state"] == "queued"
    assert {"new", "urgent", "routing_delay", "shift_changed"} <= set(replanned["replan_reasons"])
    calculation_fixture(next_job, "claim-replan")
    next_answer = dict(routes=[
        dict(courier_id=driver["id"], tail_travel_seconds=300,
             stops=[dict(stop=later, arrival_seconds=55800, travel_seconds=1800)]),
        dict(courier_id=second_id, tail_travel_seconds=120,
             stops=[dict(stop=extra, arrival_seconds=57600, travel_seconds=600)]),
    ], excluded=[dict(stop=excluded, reason="time_window")])
    calculation_fixture(next_job, "finish", next_answer)
    comparison = owner.request("routing-calculation", **day_scope)["calculation"]["result"]["comparison"]
    first_comparison = next(row for row in comparison if row["courier_id"] == driver["id"])
    assert first_comparison["published"]["revision"] == 1 and first_comparison["published"]["travel_seconds"] is None
    assert first_comparison["proposed"]["travel_seconds"] == 2100
    assert second.request("courier-route", **day_scope)["points"] == []
    assert len(courier.request("courier-route", **day_scope)["points"]) == 1
    version = owner.request("routing-publish", dict(id=next_job))
    assert {row["courier_id"]: row["revision"] for row in version["revisions"]} == {driver["id"]: 2, second_id: 1}
    assert owner.request("routing-publish", dict(id=next_job)) == version
    assert owner.request("routing-calculation", **day_scope)["calculation"]["state"] == "published"
    first_plan = courier.request("courier-route", **day_scope)
    frozen, published = first_plan["points"]
    assert frozen["id"] == pickup and frozen["status"] == "on_way" and frozen["arrived_at"] and frozen["route_position"] == 1
    assert published["id"] == later and published["eta_seconds"] == 55800 and published["status"] == "scheduled"
    assert second.request("courier-route", **day_scope)["points"][0]["id"] == extra
    assert owner.request("logistics-item", id=excluded)["status"] == "new"
    for rev in (1, 2):
        url = ORIGIN + "/api.php?" + urlencode(dict(action="courier-route-pdf", version=rev, **scope))
        with owner.http.open(url, timeout=12) as receipt:
            assert receipt.read(5) == b"%PDF-"

    owner.request("routing-visit", dict(id=later, latitude="56.84", longitude="60.63", minutes=35))
    conflicting = owner.request("routing-calculate", day_scope)["id"]
    calculation_fixture(conflicting, "claim-replan")
    calculation_fixture(conflicting, "finish", dict(routes=next_answer["routes"][1:], excluded=[
        *next_answer["excluded"], dict(stop=later, reason="time_window"),
    ]))
    result = owner.request("routing-calculation", **day_scope)["calculation"]["result"]
    forbidden = result["published_exclusions"]
    assert [stop["visit_ids"] for stop in forbidden] == [[later]]
    first_comparison = next(row for row in result["comparison"] if row["courier_id"] == driver["id"])
    assert first_comparison["published"] == dict(revision=2, stops=1, covered_windows=1, window_violations=1, travel_seconds=2100)
    assert first_comparison["proposed"]["stops"] == 0 and first_comparison["proposed"]["travel_seconds"] is None
    owner.request("routing-publish", dict(id=conflicting), expect=409)
    assert courier.request("courier-route", **day_scope)["published"]["revision"] == 2
    assert second.request("courier-route", **day_scope)["published"]["revision"] == 1
    courier.request("courier-action", dict(id=pickup, step="collect",route_revision=2))
    owner.request("logistics-shipment-accept", dict(id=pickup))
    owner.request("logistics-reschedule", dict(id=excluded, visit_date=date, window_from="16:00", window_to="17:00", note="QA перенос"))
    owner.request("logistics-status", dict(id=excluded, status="canceled"))
    latest = owner.request("routing-calculation", **day_scope)["calculation"]
    assert {"picked_up", "completed", "rescheduled", "canceled"} <= set(latest["replan_reasons"])
    assert latest["state"] == "queued"
    assert courier.request("courier-route", **day_scope)["published"]["revision"] == 2
    check_combined_calculation(owner, courier, second_id, clinic)
    print("OK: routing, published versus proposed travel and windows, automatic replan, combined stop and independent handoff")


if __name__ == "__main__":
    main()
