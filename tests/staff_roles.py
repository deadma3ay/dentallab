import json
import urllib.error
import urllib.request
import uuid

from smoke import Client, ORIGIN
from supply_roles import sign_in


def main():
    with open("server/private/browser-fixture.json", encoding="utf-8") as file:
        fixture = json.load(file)
    owner = sign_in(fixture["email"], fixture["password"])
    owner_id = owner.session()["id"]
    suffix = uuid.uuid4().hex[:8]
    password = uuid.uuid4().hex
    member = Client()
    email = member.register("QA совместитель " + suffix, owner.request("invite-technician", {})["token"], password)
    technician = member.session()["id"]
    grant = dict(id=technician, role="accountant")
    member.request("staff-role-add", grant, expect=403)
    owner.request("staff-role-add", dict(grant, role="owner"), expect=422)
    accountant = owner.request("staff-role-add", grant)["id"]
    courier = owner.request("staff-role-add", dict(grant, role="courier"))["id"]
    owner.request("staff-role-add", grant, expect=409)
    accounts = {row["role"]: row for row in owner.request("staff")["accounts"] if row["account_id"] == technician}
    assert set(accounts) == {"technician", "accountant", "courier"}
    assert {row["email"] for row in accounts.values()} == {email}
    profiles = member.request("session")["staff_workspaces"]
    assert {row["id"]: row["role"] for row in profiles} == {technician: "technician", accountant: "accountant", courier: "courier"}
    member.request("workspace-select", dict(id=owner_id), expect=404)

    clinic = owner.request("clinic", dict(name="QA совмещение " + suffix))["id"]
    catalog = owner.request("catalog-item", dict(name="QA конструкция", sku="ROLE-" + suffix, unit="шт.", price="120"))["id"]
    owner.request("production-template", dict(id=catalog,
        steps=[dict(name="QA операция", technician_id=technician, minutes=10)]))
    day = "2038-10-24"
    order = owner.request("new-order", dict(title="QA работа " + suffix, clinic=clinic, source="digital",
        due_on=day, priority="normal", items=[dict(catalog_id=catalog, quantity=1)]))["id"]
    owner.request("status", dict(id=order, status="accepted"))
    queue = member.request("production-queue")
    assert [row["order_id"] for row in queue] == [order]
    member.request("documents", expect=403)
    member.request("workspace-select", dict(id=accountant))
    member.request("payment", {}, expect=403)  # Previous role's CSRF is invalid.
    person = member.session()
    assert person["id"] == accountant and person["role"] == "accountant" and person["email"] == email
    member.request("documents", finance="1")
    member.request("production-queue", expect=403)
    stale = urllib.request.Request(ORIGIN + "/api.php?action=production-queue", headers={"X-Dental-Workspace": technician})
    try:
        member.http.open(stale, timeout=15)
    except urllib.error.HTTPError as error:
        assert error.code == 409
    else:
        raise AssertionError("Previous role's request header was accepted.")

    visit = owner.request("logistics-new", dict(clinic=clinic, kind="pickup", visit_date=day,
        window_from="10:00", window_to="11:00", address="QA адрес", contact="QA контакт"))["id"]
    owner.request("logistics-status", dict(id=visit, status="scheduled", courier_id=courier))
    schedule = dict(courier=courier, date=day)
    plan = owner.request("courier-route", **schedule)
    owner.request("courier-publish", dict(schedule, validator=plan["validator"], points=[visit]))
    member.request("workspace-select", dict(id=courier))
    assert member.session()["id"] == courier
    assert [point["id"] for point in member.request("courier-route", date=day)["points"]] == [visit]
    member.request("documents", expect=403)
    member.request("workspace-select", dict(id=accountant))
    assert member.session()["id"] == accountant
    owner.request("staff-access", dict(id=accountant, enabled=False))
    member.request("documents", expect=409)
    assert member.session()["id"] == technician
    member.request("workspace-select", dict(id=accountant), expect=404)
    assert [row["order_id"] for row in member.request("production-queue")] == [order]

    owner.request("staff-access", dict(id=technician, enabled=False))
    assert member.session() is None
    member = sign_in(email, password)
    person = member.session()
    assert person["id"] == courier and person["role"] == "courier"
    member.request("production-queue", expect=403)
    later = owner.request("new-order", dict(title="QA без активного техника " + suffix, clinic=clinic, source="digital",
        due_on=day, priority="normal", items=[dict(catalog_id=catalog, quantity=1)]))["id"]
    owner.request("status", dict(id=later, status="accepted"))
    assert owner.request("order", id=later)["tasks"][0]["technician_id"] is None
    owner.request("staff-access", dict(id=accountant, enabled=True))
    member.request("workspace-select", dict(id=accountant))
    assert member.session()["id"] == accountant
    owner.request("staff-access", dict(id=accountant, enabled=False))
    owner.request("staff-access", dict(id=courier, enabled=False))
    assert member.session() is None
    member.request("login", dict(email=email, password=password), expect=401)
    print("OK shared staff login, distinct role assignments, stale requests, and independent suspension")


if __name__ == "__main__":
    main()
