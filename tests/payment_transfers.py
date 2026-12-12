import json
import os
import urllib.parse
import uuid
from datetime import datetime
from pathlib import Path
from zoneinfo import ZoneInfo

from smoke import ORIGIN,has_notification
from supply_roles import invite,sign_in


def issue(owner,clinic,price,suffix):
    order=owner.request("new-order",dict(clinic=clinic,title="QA перераспределение "+suffix,
        due_on="2031-02-02",source="digital",priority="normal",items=[dict(name="QA работа",quantity=1,price=price)]))["id"]
    for status in ("accepted","production","quality","ready"):
        owner.request("status",dict(id=order,status=status))
    preview=owner.request("document-preview",id=order)
    return owner.request("issue",dict(id=order,kind="invoice",preview_hash=preview["preview_hash"]))["id"]


def main():
    with open("server/private/browser-fixture.json",encoding="utf-8") as file:
        fixture=json.load(file)
    owner=sign_in(fixture["email"],fixture["password"])
    buyer=sign_in(fixture["clinic_email"],fixture["password"])
    suffix=uuid.uuid4().hex[:8]
    accountant,_=invite(owner,"accountant",fixture["password"],suffix)
    source_id=fixture["period_invoice"]
    main_target_id=fixture["invoice"]
    source=owner.request("document",id=source_id)
    assert int(source["total"])-int(source["applied_paid"])==1
    clinic=source["clinic_id"]
    other_clinic=owner.request("clinic",dict(name="QA другая клиника "+suffix))["id"]
    foreign_id=issue(owner,other_clinic,"500.00",suffix)
    small_target_id=issue(owner,clinic,"100.00",suffix)
    owner.request("payment",dict(id=small_target_id,amount="99.00",reference="QA-TRANSFER-"+suffix))
    owner.request("invoice-correction",dict(id=source_id,order_id=source["snapshot"]["orders"][0]["id"],
        direction="decrease",amount="50.00",reason="QA переплата "+suffix))
    targets=accountant.request("payment-transfer-targets",id=source_id)
    assert foreign_id not in {row["id"] for row in targets}
    small=next(row for row in targets if row["id"]==small_target_id)
    assert int(small["balance"])==100
    assert small_target_id in {row["id"] for row in accountant.request("payment-transfer-targets",id=source_id,q=str(small["number"]))}
    buyer.request("payment-transfer-targets",id=source_id,expect=403)
    today=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    scope={"clinic":clinic,"from":today,"to":today}
    before=owner.request("reconciliation",**scope)
    finance_before=owner.request("documents",finance="1",clinic=clinic)["totals"]
    small_before=owner.request("document",id=small_target_id)
    main_before=owner.request("document",id=main_target_id)

    shift=dict(id=source_id,target_id=small_target_id,amount="1.00",reason="QA основание "+suffix)
    buyer.request("payment-transfer",shift,expect=403)
    accountant.request("payment-transfer",dict(shift,target_id=foreign_id),expect=409)
    accountant.request("payment-transfer",dict(shift,target_id=source_id),expect=409)
    accountant.request("payment-transfer",dict(shift,amount="1.01"),expect=409)
    key=str(uuid.uuid4())
    first=accountant.request("payment-transfer",shift,key=key)
    assert accountant.request("payment-transfer",shift,key=key)==first
    owner.request("payment-transfer",dict(shift,target_id=main_target_id,amount="49.00"),expect=409)
    second=owner.request("payment-transfer",dict(shift,target_id=main_target_id,amount="48.99"))
    assert second["id"]!=first["id"]
    assert accountant.request("payment-transfer-targets",id=source_id)==[]
    assert has_notification(buyer,"payment_transfer",main_target_id)

    final_source=buyer.request("document",id=source_id)
    final_small=buyer.request("document",id=small_target_id)
    final_main=buyer.request("document",id=main_target_id)
    assert int(final_source["applied_paid"])==int(final_source["effective_total"])
    assert [row["delta"] for row in final_source["payment_transfers"]]==[-4899,-100]
    assert int(final_small["applied_paid"])==10000
    assert int(final_main["applied_paid"])==int(main_before["applied_paid"])+4899
    assert final_source["payments"]==source["payments"] and final_small["payments"]==small_before["payments"]
    assert final_main["payments"]==main_before["payments"]
    owner.request("payment",dict(id=small_target_id,amount="0.01",reference="QA-OVERBALANCE-"+suffix),expect=422)
    owner.request("document-revise",dict(id=small_target_id,revision=final_small["revision"],
        items=[dict(original_index=0,quantity=1,name="QA работа",unit="шт.",price="99")]),expect=409)

    finance_after=owner.request("documents",finance="1",clinic=clinic)["totals"]
    assert int(finance_after["paid"])==int(finance_before["paid"])
    assert int(finance_after["applied"])==int(finance_before["applied"])
    assert int(finance_after["due"])==int(finance_before["due"])-4999
    assert int(finance_after["overpaid"])==int(finance_before["overpaid"])-4999
    after=owner.request("reconciliation",**scope)
    compare=("opening","charged","paid","closing")
    assert all(int(before[name])==int(after[name]) for name in compare)
    movements=[row for row in after["rows"] if row["kind"]=="transfer" and row["invoice_id"]==source_id]
    assert [row["transferred"] for row in movements]==[100,4899]
    assert all(row["paid"]==0 and row["charged"]==0 for row in movements)
    url=ORIGIN+"/api.php?"+urllib.parse.urlencode(dict(action="reconciliation-pdf",**scope))
    with accountant.http.open(url,timeout=20) as result:
        assert result.headers["Content-Type"]=="application/pdf"
        pdf=result.read()
        assert pdf.startswith(b"%PDF-")
        if os.environ.get("DENTAL_TRANSFER_SAMPLE"):
            Path(os.environ["DENTAL_TRANSFER_SAMPLE"]).write_bytes(pdf)
    print("OK: partial allocation, same-clinic enforcement, invoice limits, idempotency, unchanged cash receipts and reconciliation")


if __name__=="__main__":
    main()
