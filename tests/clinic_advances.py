import urllib.parse
import uuid
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime
from zoneinfo import ZoneInfo

from payment_transfers import issue
from smoke import Client, ORIGIN, has_notification, owner_token
from supply_roles import invite


def main():
    suffix = uuid.uuid4().hex[:8]
    password = uuid.uuid4().hex
    owner = Client()
    owner.register("QA авансы " + suffix, owner_token(), password)
    owner.fixture_bank()
    accountant, _ = invite(owner, "accountant", password, suffix)
    clinic = owner.request("clinic", dict(name="QA клиника " + suffix))["id"]
    foreign_clinic = owner.request("clinic", dict(name="QA другая клиника " + suffix))["id"]
    buyer = Client()
    buyer.register("QA клиника", owner.request("invite", dict(id=clinic))["token"], password)
    today = datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    scope = dict(clinic=clinic, **{"from": today, "to": today})

    receipt = dict(clinic=clinic, amount="180", reference="QA BANK-1")
    buyer.request("advance-receive", receipt, expect=403)
    buyer.request("clinic-advances", clinic=clinic, expect=403)
    advance = accountant.request("advance-receive", receipt)["id"]
    assert owner.request("advance-receive", receipt)["id"] == advance
    owner.request("advance-receive", dict(receipt, amount="179"), expect=409)
    initial = accountant.request("reconciliation", **scope)
    assert int(initial["closing"]) == -18000 and int(initial["paid"]) == 18000
    assert [row["kind"] for row in initial["rows"]] == ["advance_receive"]

    first = issue(owner, clinic, "100", suffix)
    second = issue(owner, clinic, "130", suffix)
    foreign = issue(owner, foreign_clinic, "200", suffix)
    owner.request("payment", dict(id=first, amount="60", reference=receipt["reference"]), expect=409)
    assert accountant.request("advance-options", id=foreign) == []
    buyer.request("advance-options", id=first, expect=403)
    apply = dict(invoice=first, advance=advance, amount="70")
    accountant.request("advance-allocate", dict(apply, invoice=foreign), expect=404)
    accountant.request("advance-allocate", dict(apply, amount="100.01"), expect=409)
    key = str(uuid.uuid4())
    transaction = accountant.request("advance-allocate", apply, key=key)
    assert accountant.request("advance-allocate", apply, key=key) == transaction
    assert has_notification(buyer, "advance_allocate", first)
    buyer_doc = buyer.request("document", id=first)
    assert int(buyer_doc["applied_paid"]) == 7000 and int(buyer_doc["refundable"]) == 0
    assert buyer_doc["payments"] == [] and [row["delta"] for row in buyer_doc["advance_moves"]] == [7000]
    assert int(owner.request("advance-options", id=first)[0]["available"]) == 11000

    def allocate(client, invoice):
        body = dict(apply, invoice=invoice, amount="110")
        try:
            return bool(client.request("advance-allocate", body)["id"])
        except AssertionError as error:
            assert error.args[0][:3] == ("advance-allocate", 200, 409), error
            return False

    third = issue(owner, clinic, "110", suffix)
    with ThreadPoolExecutor(max_workers=2) as pool:
        jobs = [pool.submit(allocate, client, invoice) for client, invoice in [(owner, second), (accountant, third)]]
        assert sorted(job.result() for job in jobs) == [False, True]
    assert int(accountant.request("clinic-advances", clinic=clinic)["available"]) == 0
    refund = dict(clinic=clinic, advance=advance, amount="15", reference="QA BANK-R1", reason="Возврат остатка")
    accountant.request("advance-refund",refund,expect=403)
    from supply_roles import grant_finance
    refund["finance_version"]=apply["finance_version"]=grant_finance(owner,accountant,"refund","reversal")
    accountant.request("advance-refund", refund, expect=409)
    accountant.request("advance-release", dict(apply, amount="70.01", reason="QA"), expect=409)
    accountant.request("advance-release", dict(apply, amount="20", reason="Перераспределение"))
    operation = accountant.request("advance-refund", refund)
    assert owner.request("advance-refund", refund) == operation
    owner.request("advance-refund", dict(refund, amount="14"), expect=409)
    assert int(accountant.request("clinic-advances", clinic=clinic)["available"]) == 500
    assert int(owner.request("document", id=first)["applied_paid"]) == 5000
    moves = accountant.request("advance-moves", clinic=clinic, id=advance)
    assert [row["kind"] for row in moves] == ["refund", "release", "allocate", "allocate"]

    report = accountant.request("reconciliation", **scope)
    assert [int(report[key]) for key in ("opening", "charged", "paid", "refunded", "closing")] == [
        0, 34000, 18000, 1500, 17500
    ]
    assert next(row for row in report["rows"] if row["kind"] == "advance_refund")["refunded"] == 1500
    assert all(row["paid"] == row["refunded"] == 0 for row in report["rows"]
               if row["kind"] in {"advance_allocate", "advance_release"})
    totals = accountant.request("documents", finance="1", clinic=clinic)["totals"]
    assert [int(totals[key]) for key in ("paid", "applied", "due")] == [0, 16000, 18000]
    url = ORIGIN + "/api.php?" + urllib.parse.urlencode(dict(action="reconciliation-pdf", **scope))
    with accountant.http.open(url, timeout=20) as result:
        assert result.headers["Content-Type"] == "application/pdf"
        assert result.read().startswith(b"%PDF-")
    print("OK clinic advance before invoice, concurrent allocations, release, refund, and reconciliation")


if __name__ == "__main__":
    main()
