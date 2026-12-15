import urllib.parse
import uuid
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime
from zoneinfo import ZoneInfo

from payment_transfers import issue
from smoke import Client, ORIGIN, has_notification, owner_token
from supply_roles import invite, sign_in


def main():
    suffix = uuid.uuid4().hex[:8]
    password = uuid.uuid4().hex
    owner = Client()
    owner_email = owner.register("QA возвраты " + suffix, owner_token(), password)
    owner.fixture_bank()
    accountant, _ = invite(owner, "accountant", password, suffix)
    clinic = owner.request("clinic", dict(name="QA клиника " + suffix))["id"]
    buyer = Client()
    buyer.register("QA клиника " + suffix, owner.request("invite", dict(id=clinic))["token"], password)
    source = issue(owner, clinic, "100.00", suffix)
    target = issue(owner, clinic, "100.00", suffix)

    receipt = dict(id=source, amount="60", reference="Входящий 1")
    accountant.request("payment", receipt)
    refund = dict(id=source, amount="20", reference="Возврат 1", reason="Частичный возврат")
    buyer.request("payment-refund", refund, expect=403)
    accountant.request("payment-refund",refund,expect=403)
    from supply_roles import grant_finance
    refund["finance_version"]=grant_finance(owner,accountant,"refund")
    accountant.request("payment-refund", dict(refund, amount="60.01"), expect=409)
    key = str(uuid.uuid4())
    registered = accountant.request("payment-refund", refund, key=key)
    assert accountant.request("payment-refund", refund, key=key) == registered
    assert owner.request("payment-refund", refund) == registered
    owner.request("payment-refund", dict(refund, reason="Другая причина"), expect=409)
    assert has_notification(buyer, "payment_refund", source)
    assert has_notification(owner, "payment_refund", source)
    document = buyer.request("document", id=source)
    assert document["applied_paid"] == document["refundable"] == 4000
    assert document["payment_refunds"][0]["reference"] == refund["reference"]
    assert sum(int(row["amount"]) for row in document["payments"]) == 6000

    overpayment = dict(id=source, amount="100", reference="Входящий 2")
    owner.request("payment", overpayment, expect=422)
    owner.request("payment", dict(overpayment, overpayment_confirmed=True,expected_balance=6000,invoice_revision=1,confirmed_excess=4000))
    owner.request("payment-transfer", dict(id=source, target_id=target, amount="30", reason="Перенос переплаты"))
    assert owner.request("document", id=source)["refundable"] == 11000
    assert owner.request("document", id=target)["refundable"] == 0
    owner.request("payment-refund", dict(refund, id=target, amount="1"), expect=409)
    owner.request("payment-refund", dict(refund, reference="Возврат 2", amount="110.01"), expect=409)
    owner.request("payment-refund", dict(refund, reference="Возврат 2", amount="15"))
    assert owner.request("document", id=source)["applied_paid"] == 9500
    assert owner.request("document", id=target)["applied_paid"] == 3000
    register = accountant.request("documents", finance="1", clinic=clinic)
    totals = register["totals"]
    assert [int(totals[key]) for key in ("total", "paid", "refunded", "applied", "due", "overpaid")] == [
        20000, 16000, 3500, 12500, 7500, 0
    ]
    assert {row["payment_state"] for row in register["rows"]} == {"partial"}
    today = datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    scope = dict(clinic=clinic, **{"from": today, "to": today})
    report = accountant.request("reconciliation", **scope)
    assert [int(report[key]) for key in ("opening", "charged", "paid", "refunded", "closing")] == [
        0, 20000, 16000, 3500, 7500
    ]
    assert sorted(row["refunded"] for row in report["rows"] if row["kind"] == "refund") == [1500, 2000]
    url = ORIGIN + "/api.php?" + urllib.parse.urlencode(dict(action="reconciliation-pdf", **scope))
    with accountant.http.open(url, timeout=20) as result:
        assert result.headers["Content-Type"] == "application/pdf"
        assert result.read().startswith(b"%PDF-")

    second_session = sign_in(owner_email, password)

    def try_refund(client, reference):
        body = dict(refund, reference=reference, amount="60")
        try:
            return bool(client.request("payment-refund", body)["id"])
        except AssertionError as error:
            assert error.args[0][:3] == ("payment-refund", 200, 409), error
            return False

    with ThreadPoolExecutor(max_workers=2) as pool:
        attempts = [pool.submit(try_refund, client, "QA конкурентный " + str(index))
                    for index, client in enumerate((owner, second_session))]
        assert sorted(attempt.result() for attempt in attempts) == [False, True]
    assert owner.request("document", id=source)["applied_paid"] == 3500
    print("OK payment refunds, overpayments, transfers, reconciliation, and concurrent writes")


if __name__ == "__main__":
    main()
