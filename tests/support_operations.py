import subprocess
import uuid

from smoke import Client, owner_token


def main():
    suffix = uuid.uuid4().hex[:8]
    password = uuid.uuid4().hex
    owner = Client()
    lab_name = "QA сводка " + suffix
    owner.register(lab_name, owner_token(), password)
    home_lab = owner.session()["lab_id"]
    clinic = owner.request("clinic", dict(name="QA clinic " + suffix))["id"]
    clinic_user = Client()
    email = clinic_user.register("QA operator " + suffix, owner.request("invite", dict(id=clinic))["token"], password)
    order = owner.request("new-order", dict(clinic=clinic, title="QA confidential " + suffix,
        due_on="2031-02-02", source="digital", priority="normal", items=[dict(name="QA", quantity=1, price="100")]))["id"]
    other_owner = Client()
    other_owner.register("QA другой кабинет " + suffix, owner_token(), password)
    other_clinic = other_owner.request("clinic", dict(name="QA другая клиника"))["id"]
    other_order = other_owner.request("new-order", dict(clinic=other_clinic, title="QA other confidential " + suffix,
        due_on="2031-02-02", source="digital", priority="normal", items=[dict(name="QA", quantity=1, price="100")]))["id"]

    actions = ("support-operations", "support-operations-labs", "support-operations-audit")
    for action in actions:
        Client().request(action, expect=401)
        owner.request(action, expect=403)
        clinic_user.request(action, expect=403)

    admin = ["php8.5", "server/admin.php"]
    subprocess.run([*admin, "support-grant", email], check=True, capture_output=True)
    try:
        overview = clinic_user.request(actions[0])
        assert set(overview) == {"as_of", "subscriptions", "plan", "queues", "integrations"}
        assert int(overview["subscriptions"]["trial"]) >= 2
        assert set(overview["integrations"]) == {"routing", "cad", "telegram", "max", "purchase_mail", "purchase_inbox", "cloudpayments"}
        assert set(overview["integrations"].values()) <= {"configured", "unavailable", "missing"}
        assert {row["queue"] for row in overview["queues"]} == {"purchase_mail", "purchase_inbox", "routing", "bot_replies", "support"}
        assert all(set(row) == {"queue", "pending", "processing", "failed", "review", "oldest"} for row in overview["queues"])
        lab = clinic_user.request(actions[1], q=lab_name, state="trial")
        one, = lab["rows"]
        assert one["id"] == home_lab and one["name"] == lab_name
        assert set(one) == {"id", "name", "state", "trial_until", "paid_until", "grace_until", "renewal_stopped_at",
                            "last_event", "last_event_at"}
        assert clinic_user.request(actions[1], q=lab_name, state="expired")["rows"] == []
        clinic_user.request(actions[1], state="invalid", expect=422)
        assert not clinic_user.request(actions[1], q="QA confidential " + suffix)["rows"]
        history = clinic_user.request(actions[2])
        actor = clinic_user.session()["name"]
        events = {row["action"] for row in history["rows"] if row["operator"] == actor}
        assert {"operations_overview", "operations_labs", "operations_audit"} <= events
        assert all(set(row) == {"id", "action", "occurred_at", "ticket_id", "operator"} for row in history["rows"])
        clinic_user.request("order", id=order)
        clinic_user.request("order", id=other_order, expect=404)
        clinic_user.request("cad-files", order=other_order, expect=404)
        clinic_user.request("lab-export", expect=403)
        clinic_user.request("subscription", expect=403)
    finally:
        subprocess.run([*admin, "support-revoke", email], check=True, capture_output=True)
    for action in actions:
        clinic_user.request(action, expect=403)
    print("OK operator overview, queue aggregates, filtered subscriptions, audit, tenant isolation, and immediate revocation")


if __name__ == "__main__":
    main()
