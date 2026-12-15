import io
import subprocess
import urllib.parse
import uuid
import zipfile

from payment_transfers import issue
from smoke import Client, ORIGIN, owner_token


def main():
    suffix = uuid.uuid4().hex[:8]
    password = uuid.uuid4().hex
    owner = Client()
    email = owner.register("QA подписка " + suffix, owner_token(), password)
    owner.fixture_bank()
    assert owner.request("session")["subscription_state"] == "trial"
    assert owner.request("subscription")["state"] == "trial"
    clinic = owner.request("clinic", dict(name="QA клиника"))["id"]
    buyer = Client()
    buyer.register("QA сотрудник", owner.request("invite", dict(id=clinic))["token"], password)
    assert buyer.request("session")["subscription_state"] == "trial"
    buyer.request("subscription", expect=403)
    invoice = issue(owner, clinic, "100", suffix)
    order = owner.request("document", id=invoice)["order_id"]
    visit = dict(clinic=clinic, order_id=order, kind="delivery", address="QA улица, 73",
                 contact="QA контакт", visit_date="2031-02-01", window_from="10:00", window_to="11:00")
    pending = owner.request("logistics-new", dict(visit, kind="pickup", order_id=None))["id"]
    transit = owner.request("logistics-new", visit)["id"]
    owner.request("logistics-status", dict(id=transit, status="scheduled", courier="QA курьер"))
    owner.request("logistics-status", dict(id=transit, status="on_way"))
    assert owner.request("order", id=order)["status"] == "transferred"

    subprocess.run(["php8.5", "tests/subscription_gate_fixture.php", email], check=True)
    assert buyer.request("session")["subscription_state"] == "expired"
    assert owner.request("subscription")["state"] == "expired"
    owner.request("clinic", dict(name="QA закрыто"), expect=403)
    owner.request("payment", dict(id=invoice, amount="1", reference="QA-BLOCKED"), expect=403)
    buyer.request("logistics-new", dict(visit, kind="pickup"), expect=403)
    owner.request("logistics-status", dict(id=pending, status="scheduled", courier="QA курьер"), expect=403)
    key = str(uuid.uuid4())
    handoff = dict(id=transit, status="completed")
    receipt = owner.request("logistics-status", handoff, key=key)
    assert owner.request("logistics-status", handoff, key=key) == receipt
    assert buyer.request("logistics-item", id=transit)["status"] == "completed"
    assert buyer.request("order", id=order)["status"] == "delivered"
    assert buyer.request("document", id=invoice)["id"] == invoice
    for action, client, args, expected in [("pdf", buyer, {"id": invoice}, "application/pdf"),
                                           ("lab-export", owner, {}, "application/zip")]:
        url = ORIGIN + "/api.php?" + urllib.parse.urlencode(dict(action=action, **args))
        with client.http.open(url, timeout=20) as result:
            assert result.headers["Content-Type"] == expected
            data = result.read()
        if action == "lab-export":
            with zipfile.ZipFile(io.BytesIO(data)) as archive:
                assert "data/lab_subscriptions.jsonl" in archive.namelist()
        else:
            assert data.startswith(b"%PDF-")
    print("OK subscription expiry, read-only finance, export, delivery and replay")


if __name__ == "__main__":
    main()
