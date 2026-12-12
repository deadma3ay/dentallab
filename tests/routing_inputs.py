import json
import subprocess

from smoke import Client, owner_token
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
    branch = owner.request("clinic-branch", point)["id"]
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
    owner.request("clinic-branch", dict(point, id=branch, latitude="56.84", longitude="60.63"))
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
    owner.request("clinic-branch", dict(point, id=branch, address="Другой адрес", latitude="56.84", longitude="60.63"))
    assert owner.request("clinic-branches", clinic=clinic)[0]["latitude"] is None
    assert next(item for item in owner.request("routing-inputs", date=date)["pending"] if item["id"] == later)["point_source"] == "snapshot"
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
    point = dict(node=dict(value={"id": "visit-1"}), arrival_time_s=37800)
    dropped = dict(id="visit-2", detailed_drop_reason=[dict(reason="hard_time_window")])
    reply = dict(id=provider_id, result=dict(routes=[dict(vehicle_id="courier-1", route=[point])], dropped_locations=[dropped]))
    transport_fixture(retry, 4, [dict(path=poll, reply=[202, {}]), dict(path=poll, reply=[200, reply])], "ready")
    proposal = owner.request("routing-calculation", **day_scope)["calculation"]
    assert proposal["state"] == "ready"
    assert proposal["result"]["routes"][0]["stops"][0]["arrival_seconds"] == 37800
    assert proposal["result"]["excluded"][0]["visit_ids"] == [later]
    assert owner.request("courier-route", **scope)["validator"] == plan["validator"]
    uncertain = owner.request("routing-calculate", scope)["id"]
    transport_fixture(uncertain, 3, [dict(path="/add/svrp", payload=True, reply=[0, None])], "submission_unknown")
    assert owner.request("routing-calculate", scope)["id"] == uncertain
    transport_fixture(uncertain, 3, [], "unavailable")
    owner.request("routing-visit", dict(id=pickup, latitude="56.85", longitude="60.64", minutes=14, urgent=True))
    late = owner.request("routing-calculate", scope)["id"]
    assert late != uncertain
    calculation_fixture(late, "claim")
    owner.request("courier-publish", dict(scope, validator=plan["validator"], points=[pickup]))
    courier.request("courier-action", dict(id=pickup, step="depart"))
    courier.request("courier-action", dict(id=pickup, step="arrive"))
    calculation_fixture(late, "finish", dict(answer, excluded=[]))
    for query_scope in (scope, day_scope):
        stale = owner.request("routing-calculation", **query_scope)["calculation"]
        assert stale["state"] == "stale" and stale["result"] is None
    underway = owner.request("routing-inputs", date=date)
    assert [item["id"] for item in underway["fixed"]] == [pickup]
    assert [item["id"] for item in underway["pending"]] == [later]
    assert underway["vehicles"][0]["last_confirmed"]["visit_id"] == pickup
    assert underway["vehicles"][0]["start"] == {"lat": 56.85, "lon": 60.64}
    owner.request("routing-visit", dict(id=pickup, latitude="", longitude="", minutes=10), expect=409)
    print("OK: route inputs, queue, deduplication, ETA, exclusions, failed and stale calculations, published route unchanged")


if __name__ == "__main__":
    main()
