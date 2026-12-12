import json
import urllib.parse
import uuid

from smoke import ORIGIN
from supply_roles import sign_in


def register_short_purchase(owner,supplier,suffix,method):
    material=owner.request("material",dict(name="QA заготовка",sku=f"SHORT-{method}-{suffix}",
        unit="г",minimum="3",target="4"))["id"]
    owner.request("supplier-material",dict(supplier_id=supplier,material_id=material,supplier_sku=f"S-{method}-{suffix}",
        preferred=True,unit_price="25"))
    batch=owner.request("purchase-prepare",dict(supplier_id=supplier))["id"]
    owner.request("purchase-sent",dict(id=batch))
    owner.request("supplier-invoice",dict(id=batch,invoice_number=f"QA-{method}-{suffix}",
        invoice_date="2026-12-01",invoice_amount="105"))
    owner.request("purchase-paid",dict(id=batch,paid_on="2026-12-02",payment_reference=f"PAY-{method}-{suffix}"))
    line=owner.request("purchase-batch",id=batch)["items"][0]
    assert int(line["quantity"])==4000
    owner.request("purchase-check",dict(id=batch,checked=True,quantities={line["id"]:"1"},lots={line["id"]:dict(lot="QA принятая партия")}))
    partial=owner.request("purchase-batch",id=batch)
    assert partial["status"]=="partial" and int(partial["items"][0]["received"])==1000
    assert not any(row["material_id"]==material and row["status"]=="draft" for row in owner.request("purchases"))
    return batch,material,line["id"]


def main():
    with open("server/private/browser-fixture.json",encoding="utf-8") as file:
        fixture=json.load(file)
    owner=sign_in(fixture["email"],fixture["password"])
    clinic=sign_in(fixture["clinic_email"],fixture["password"])
    suffix=uuid.uuid4().hex[:8]
    for method,amount,cents in [("refund","75.00",7500),("credit","50.00",5000),("no_compensation","0",0)]:
        supplier=owner.request("supplier",dict(name=f"QA недопоставка {method} {suffix}",email="short@example.test"))["id"]
        batch,material,line=register_short_purchase(owner,supplier,suffix,method)
        payload=dict(id=batch,method=method,amount=amount,settled_on="2026-12-03",reference="QA соглашение "+suffix)
        if method=="refund":
            clinic.request("purchase-short-close",payload,expect=403)
            owner.request("purchase-short-close",dict(payload,amount="105.01"),expect=422)
            owner.request("purchase-short-close",dict(payload,settled_on="2026-12-01"),expect=422)
            owner.request("purchase-short-close",dict(payload,settled_on="2099-12-01"),expect=422)
        else:
            owner.request("purchase-short-close",dict(payload,
                amount="0" if method=="credit" else "0.01"),expect=422)
        before=owner.request("material",id=material)
        key=str(uuid.uuid4())
        assert owner.request("purchase-short-close",payload,key=key)=={"id":batch}
        assert owner.request("purchase-short-close",payload,key=key)=={"id":batch}
        owner.request("purchase-short-close",payload,expect=409)
        owner.request("purchase-check",dict(id=batch,checked=True,quantities={line:"1"}),expect=409)
        closed=owner.request("purchase-batch",id=batch)
        assert closed["status"]=="short_closed" and int(closed["invoice_amount"])==10500
        assert closed["settlement"]["method"]==method and int(closed["settlement"]["amount"])==cents
        assert closed["settlement"]["reference"]==payload["reference"]
        assert len(closed["receipts"])==1 and int(closed["items"][0]["received"])==1000
        assert closed["waiting_orders"]==[]
        after=owner.request("material",id=material)
        assert int(after["stock"])==1000 and after["movements"]==before["movements"] and after["lots"]==before["lots"]
        draft=next(row for row in owner.request("purchases") if row["material_id"]==material and row["status"]=="draft")
        assert int(draft["quantity"])==3000
        with owner.http.open(ORIGIN+"/api.php?"+urllib.parse.urlencode(dict(action="purchase-pdf",id=batch)),timeout=15) as result:
            assert result.headers["Content-Type"]=="application/pdf" and result.read().startswith(b"%PDF-")
    print("OK: refund credit and no-compensation closure, preserved receipts and stock, regenerated demand, idempotency")


if __name__=="__main__":
    main()
