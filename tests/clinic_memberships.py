import json
import urllib.error
import urllib.request
import uuid

from smoke import Client, ORIGIN, owner_token
from supply_roles import sign_in


def main():
    with open("server/private/browser-fixture.json", encoding="utf-8") as file:
        fixture = json.load(file)
    buyer = sign_in(fixture["clinic_email"], fixture["password"])
    primary = buyer.session()
    existing_workspaces = {row["id"] for row in buyer.request("session")["workspaces"]}
    primary_order = fixture["order_id"]
    buyer.request("order", id=primary_order)
    other_owner = Client()
    suffix = uuid.uuid4().hex[:8]
    other_owner.register("QA лаборатория " + suffix, owner_token(), fixture["password"])
    peer_lab = other_owner.session()
    allowed = other_owner.request("clinic", dict(name="QA подключённая клиника " + suffix))["id"]
    neighbor = other_owner.request("clinic", dict(name="QA другая клиника " + suffix))["id"]
    base = dict(title="QA многолабораторный заказ", source="digital", priority="normal", due_on="2031-02-01",
                items=[dict(name="QA позиция", price="100", quantity=1)])
    second_order = other_owner.request("new-order", dict(base, clinic=allowed))["id"]
    neighboring_order = other_owner.request("new-order", dict(base, clinic=neighbor))["id"]

    buyer.request("order", id=second_order, expect=404)
    buyer.request("clinic-workspace-members", id=allowed, expect=403)
    buyer.request("workspace-select", dict(id=peer_lab["id"]), expect=404)
    wrong = other_owner.request("clinic-workspace-invite", dict(clinic=allowed, email="wrong@example.test"))["token"]
    buyer.request("workspace-invite", token=wrong, expect=404)
    buyer.request("workspace-accept", dict(token=wrong), expect=404)
    pending = other_owner.request("clinic-workspace-members", id=allowed)["pending"]
    other_owner.request("clinic-workspace-invite-revoke", dict(clinic=allowed, id=pending[0]["id"]))
    assert other_owner.request("clinic-workspace-members", id=allowed)["pending"] == []

    invited = other_owner.request("clinic-workspace-invite", dict(clinic=allowed, email=primary["email"]))["token"]
    assert buyer.request("workspace-invite", token=invited)["lab_name"] == peer_lab["lab_name"]
    other_owner.request("workspace-accept", dict(token=invited), expect=403)
    buyer.request("workspace-accept", dict(token=invited))
    buyer.request("new-order", base, expect=403)  # CSRF token from the previous workspace
    member = buyer.session()
    assert member["lab_id"] == peer_lab["lab_id"] and member["clinic_id"] == allowed and member["email"] == primary["email"]
    assert member["id"] != primary["id"]
    assert {row["id"] for row in buyer.request("session")["workspaces"]} == existing_workspaces | {member["id"]}
    buyer.request("workspace-accept", dict(token=invited), expect=404)
    buyer.request("order", id=second_order)
    buyer.request("order", id=neighboring_order, expect=404)
    buyer.request("order", id=primary_order, expect=404)
    created = buyer.request("new-order", base)["id"]
    assert other_owner.request("order", id=created)["clinic_id"] == allowed

    buyer.request("workspace-select", dict(id=primary["id"]))
    assert buyer.session()["id"] == primary["id"]
    buyer.request("order", id=primary_order)
    stale = urllib.request.Request(ORIGIN + "/api.php?action=orders", headers={"X-Dental-Workspace": member["id"]})
    try:
        buyer.http.open(stale)
    except urllib.error.HTTPError as error:
        assert error.code == 409
    else:
        raise AssertionError("Requests from an old workspace can read the new workspace")

    buyer.request("workspace-select", dict(id=member["id"]))
    assert buyer.session()["id"] == member["id"]
    other_owner.request("clinic-workspace-revoke", dict(clinic=allowed, id=member["id"]))
    buyer.request("order", id=second_order, expect=409)
    assert buyer.session()["id"] == primary["id"]
    buyer.request("workspace-select", dict(id=member["id"]), expect=404)
    buyer.request("order", id=primary_order)
    print("OK: email-bound join, distinct workspace session, scoped orders, stale tab and revocation")


if __name__ == "__main__":
    main()
