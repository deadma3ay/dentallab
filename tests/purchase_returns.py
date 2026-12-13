"""Only isolated CGI and PostgreSQL. All stock and supplier records are synthetic."""
from datetime import datetime, timedelta, timezone
import os
import uuid
from purchase_receipts import prepare
from purchase_replies import lab
from smoke import has_notification, ORIGIN
from supply_roles import invite


def exercise():
    assert ORIGIN=="https://dental.invalid" and os.environ["PGHOST"].startswith("/tmp/dental-check-")
    owner,lab_id,secret=lab()
    other,_,_=lab()
    keeper,_=invite(owner,"storekeeper",secret,uuid.uuid4().hex[:8])
    buyer,_=invite(owner,"purchaser",secret,uuid.uuid4().hex[:8])
    day=datetime.now(timezone(timedelta(hours=5))).date().isoformat()
    material,batch=prepare(owner,uuid.uuid4().hex[:8])
    read=lambda who=owner:who.request("purchase-batch",id=batch)
    stock=lambda:keeper.request("material",id=material)
    queue=lambda who=owner:who.request("purchase-workspace")["open_returns"]
    line=read()["items"][0]["id"]
    owner.request("supplier-invoice",dict(id=batch,invoice_number="INV-A",invoice_date=day,invoice_amount="50",invoice_prices={line:"10"}))
    owner.request("purchase-paid",dict(id=batch,paid_on=day,payment_reference="Bank test"))
    def arrive(number,quantity,lots):
        keeper.request("purchase-check",dict(id=batch,waybill_number=number,waybill_date=day,checked=True,
            quantities={line:quantity},lots={line:lots}))
    arrive("A-1","3",dict(parts=[dict(quantity="2",lot="Same",unit_cost="10"),dict(quantity="1",lot="Second",unit_cost="10")]))
    arrive("A-2","1",dict(lot="Same",unit_cost="10"))
    lots={(v["waybill_number"],v["label"]):v for v in stock()["lots"]}
    assert len(lots)==3 and read()["status"]=="partial"
    primary=lots["A-1","Same"]["id"]
    audit="stock-lot-audit"
    close="purchase-return-close"
    def base(lot_id):
        return dict(material=material,lot_id=lot_id,reason="Брак в упаковке",
            expected_remaining=next(x["remaining"] for x in stock()["lots"] if x["id"]==lot_id))
    def movement(lot):
        return next(v["last_movement"] for v in read(keeper)["items"][0]["return_lots"] if v["id"]==lot)
    assert "return_lots" not in read(buyer)["items"][0]
    assert movement(primary)==lots["A-1","Same"]["last_movement"]
    payload=dict(base(primary),kind="supplier_return",quantity="0.5",expected_movement=movement(primary))
    keeper.request(audit,payload,expect=422)
    key=str(uuid.uuid4())
    payload["return_number"]="№ ВоЗ-1"
    buyer.request(audit,payload,expect=403)
    other.request(audit,payload,expect=404)
    result=keeper.request(audit,payload,key=key)
    assert keeper.request(audit,payload,key=key)==result
    keeper.request(audit,payload,expect=409)
    keeper.request(audit,dict(payload,quantity="0.6"),key=key,expect=409)
    keeper.request(audit,dict(payload,return_number="воз-1",expected_remaining=1500,expected_movement=movement(primary)),expect=409)
    b=read()
    item,=b["items"]
    r,=b["returns"]
    assert item["received"]==4000 and item["returned"]==500 and stock()["stock"]==3500
    assert "разница 1 г" in b["discrepancy"]["body"] and len(b["receipts"])==2 and b["status"]=="partial"
    assert r["id"]==result["id"] and r["waybill_number"]=="A-1" and r["cost"]==500 and r["status"]=="pending"
    assert "INV-A" in r["letter"]["body"] and "0,5 г" in r["letter"]["body"] and "A-2" not in r["letter"]["body"]
    assert queue()["rows"][0]["id"]==batch and queue(buyer)["count"]==1 and queue(keeper) is None and not queue(other)["count"]
    posted=stock()["movements"][0]
    assert posted["return_number"]=="ВоЗ-1" and posted["return_batch"]==batch and posted["return_supplier"]==b["supplier_name"]
    assert all(has_notification(w,"purchase_return",batch) for w in (owner,buyer))
    print("PASS 2 deliveries, 3 lots with repeated labels. Return 0.5 g out of 4 g received, 1 g still short, only one stock movement.")
    def settle(audit_id,limit=5000,method="refund",amount="5"):
        return dict(id=batch,audit_id=audit_id,method=method,amount=amount,expected_limit=limit,reference="REF",settled_on=day,note="Bank")
    reverse=dict(base(primary),kind="reverse",audit_id=r["id"])
    keeper.request(audit,reverse)
    assert not queue()["count"] and stock()["stock"]==4000
    assert not has_notification(owner,"purchase_return",batch)
    assert read()["returns"][0]["status"]=="reversed" and read()["items"][0]["returned"]==0
    owner.request(close,settle(r["id"]),expect=409)
    keeper.request(audit,payload,expect=409)  # unchanged balance after reversal, different movement
    updated=keeper.request(audit,dict(payload,expected_movement=movement(primary)))
    other_lot=lots["A-2","Same"]["id"]
    another=keeper.request(audit,dict(payload,expected_movement=movement(other_lot),**base(other_lot)))
    assert queue()["rows"][0]["pending"]==2
    assert read()["returns"][0]["waybill_number"]=="A-2"
    assert read()["items"][0]["returned"]==1000
    confirm=settle(updated["id"])
    buyer.request(close,confirm,expect=403)
    keeper.request(close,confirm,expect=403)
    other.request(close,confirm,expect=404)
    another_material,another_batch=prepare(owner,uuid.uuid4().hex[:8])
    owner.request(close,dict(confirm,id=another_batch),expect=404)
    owner.request(close,dict(confirm,settled_on="2020-12-01"),expect=422)
    owner.request(close,dict(confirm,method="no_compensation"),expect=422)
    owner.request(close,dict(confirm,amount="50.01"),expect=422)
    key=str(uuid.uuid4())
    ok=owner.request(close,confirm,key=key)
    assert owner.request(close,confirm,key=key)==ok
    owner.request(close,confirm,expect=409)
    second=settle(another["id"],method="credit")
    owner.request(close,second,expect=409)
    keeper.request(audit,dict(reverse,audit_id=updated["id"]),expect=409)
    owner.request(close,dict(second,expected_limit=4500))
    assert stock()["stock"]==3000 and not queue()["count"] and read()["compensation_limit"]==4000
    assert all("settlement" not in r and "letter" not in r and "cost" not in r for r in read(keeper)["returns"])
    assert read(buyer)["returns"][0]["settlement"]["method"]=="credit" and has_notification(keeper,"purchase_return_closed",batch)
    shortage=dict(id=batch,method="refund",reference="SHORT",settled_on=day,amount="40.01")
    owner.request("purchase-short-close",shortage,expect=422)
    owner.request("purchase-short-close",dict(shortage,amount="10"))
    assert read()["status"]=="short_closed" and read()["compensation_limit"]==3000
    print("PASS reversal and corrected number, two rows per return document, owner-only settlement, concurrent edits, shared invoice cap, roles and history.")
    lot=lots["A-1","Second"]["id"]
    keeper.request(audit,dict(base(lot),kind="count",quantity="3"))
    keeper.request(audit,dict(base(lot),kind="supplier_return",quantity="1.001",return_number="B-1",expected_movement=movement(lot)),expect=409)
    last=keeper.request(audit,dict(base(lot),kind="supplier_return",quantity="1",return_number="B-1",expected_movement=movement(lot)))
    owner.request(close,settle(last["id"],3000,"refund","30.01"),expect=422)
    owner.request(close,settle(last["id"],3000,"no_compensation","0"))
    assert read()["items"][0]["returned"]==2000 and len(read()["returns"])==4 and not queue()["count"]
    print("PASS shortage and returns separate even after closure, inventory gain cannot inflate supplier returns.")
    return lab_id


if __name__=="__main__":
    exercise()
