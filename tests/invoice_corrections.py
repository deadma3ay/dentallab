import json
import os
import urllib.parse
import uuid
from datetime import datetime
from pathlib import Path
from zoneinfo import ZoneInfo

from smoke import Client, ORIGIN, has_notification
from supply_roles import sign_in


def main():
    with open("server/private/browser-fixture.json",encoding="utf-8") as file:
        fixture=json.load(file)
    owner=sign_in(fixture["email"],fixture["password"])
    buyer=sign_in(fixture["clinic_email"],fixture["password"])
    invoice=fixture["period_invoice"]
    original=owner.request("document",id=invoice)
    selected=original["snapshot"]["orders"][0]
    original_charge=int(selected["total"])
    original_total=int(original["total"])
    originally_paid=sum(int(row["amount"]) for row in original["payments"])
    assert original_total-originally_paid==1 and original_charge>=5000
    today=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    scope={"clinic":original["clinic_id"],"from":today,"to":today}
    before=owner.request("reconciliation",**scope)
    finance_before=owner.request("documents",finance="1",clinic=original["clinic_id"])["totals"]
    payload=dict(id=invoice,order_id=selected["id"],direction="increase",amount="500.00",reason="QA доплата за работы")
    buyer.request("invoice-correction",payload,expect=403)
    owner.request("invoice-correction",dict(payload,order_id=fixture["order_id"]),expect=409)
    request_key=str(uuid.uuid4())
    added=owner.request("invoice-correction",payload,key=request_key)
    assert owner.request("invoice-correction",payload,key=request_key)==added
    with_addition=owner.request("document",id=invoice)
    assert len(with_addition["corrections"])==1 and int(with_addition["effective_total"])==original_total+50000
    row=owner.request("order",id=selected["id"])
    assert row["invoice_id"]==invoice and int(row["invoice_total"])==original_charge+50000
    owner.request("payment",dict(id=invoice,amount="1.00",reference="QA-ADJUST-"+uuid.uuid4().hex[:6]))
    reduced=owner.request("invoice-correction",dict(payload,direction="decrease",amount="550.00",reason="QA снижение за работы"))
    assert reduced["id"]!=added["id"]
    owner.request("invoice-correction",dict(payload,direction="decrease",amount=f"{(original_charge-5000+1)/100:.2f}"),expect=409)
    owner.request("payment",dict(id=invoice,amount="0.01",reference="QA-ADJUST-OVERPAID"),expect=422)
    current=buyer.request("document",id=invoice)
    assert current["snapshot"]==original["snapshot"] and int(current["total"])==original_total
    assert [int(row["delta"]) for row in current["corrections"]]==[-55000,50000]
    assert int(current["effective_total"])==original_total-5000
    assert buyer.request("order",id=selected["id"])["invoice_total"]==original_charge-5000
    earlier=buyer.request("document",id=invoice,version="1")
    assert "corrections" not in earlier and int(earlier["total"])==original_total
    finance=owner.request("documents",finance="1",clinic=original["clinic_id"],payment="overpaid")
    assert finance["count"]==1 and finance["rows"][0]["id"]==invoice
    assert finance["rows"][0]["payment_state"]=="overpaid"
    assert int(finance["totals"]["overpaid"])==5099
    assert int(owner.request("documents",finance="1",clinic=original["clinic_id"])["totals"]["total"])==int(finance_before["total"])-5000
    after=owner.request("reconciliation",**scope)
    assert int(after["charged"])==int(before["charged"])-5000
    assert int(after["paid"])==int(before["paid"])+100
    assert int(after["closing"])==int(before["closing"])-5100
    assert [entry["charged"] for entry in after["rows"] if entry["kind"]=="correction" and entry["invoice_id"]==invoice]==[50000,-55000]
    assert has_notification(buyer,"invoice_correction",invoice)
    Client().request("correction-pdf",id=reduced["id"],expect=401)
    buyer.request("correction-pdf",id=str(uuid.uuid4()),expect=404)
    url=ORIGIN+"/api.php?"+urllib.parse.urlencode(dict(action="correction-pdf",id=reduced["id"]))
    with buyer.http.open(url,timeout=20) as result:
        assert result.headers["Content-Type"]=="application/pdf" and result.headers["Cache-Control"]=="no-store"
        assert "dental-invoice-correction" in result.headers["Content-Disposition"]
        pdf=result.read()
        assert pdf.startswith(b"%PDF-")
        if os.environ.get("DENTAL_CORRECTION_SAMPLE"):
            Path(os.environ["DENTAL_CORRECTION_SAMPLE"]).write_bytes(pdf)
    print("OK: numbered corrections, original invoice preserved, payments, overpayment, scoped PDF and reconciliation")


if __name__=="__main__":
    main()
