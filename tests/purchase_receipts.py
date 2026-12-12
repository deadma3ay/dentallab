"""ST16 and ST18. All supplier steps are local records, no outgoing mail or payment."""
from datetime import datetime, timedelta, timezone
import uuid
from journal_shift import setup, toggle
from supply_roles import sign_in, invite


def prepare(owner,tag):
    material=owner.request("material",dict(name="Блок "+tag,sku="LOT-"+tag,unit="г",minimum="3",target="5"))["id"]
    supplier=owner.request("supplier",dict(name="Поставщик "+tag,email="qa@example.test"))["id"]
    owner.request("supplier-material",dict(supplier_id=supplier,material_id=material,supplier_sku=tag,preferred=True,unit_price="10"))
    batch=owner.request("purchase-prepare",dict(supplier_id=supplier))["id"]
    owner.request("purchase-sent",dict(id=batch))
    return material,batch


def check_split(owner,day):
    tag=uuid.uuid4().hex[:8]
    supplier=owner.request("supplier",dict(name="QA комплект "+tag,email="qa@example.test"))["id"]
    for i in ("A","B"):
        material=owner.request("material",dict(name="Позиция "+i,sku=i+tag,unit="шт.",minimum="1",target="2"))["id"]
        owner.request("supplier-material",dict(supplier_id=supplier,material_id=material,supplier_sku=i+tag,preferred=True,unit_price="10"))
    batch=owner.request("purchase-prepare",dict(supplier_id=supplier))["id"]
    owner.request("purchase-sent",dict(id=batch))
    read=lambda:owner.request("purchase-batch",id=batch)
    a,b=read()["items"]
    owner.request("supplier-invoice",dict(id=batch,invoice_number=tag,invoice_date=day,invoice_amount="60",
        invoice_prices={a["id"]:"10",b["id"]:"20"}))
    owner.request("purchase-paid",dict(id=batch,paid_on=day,payment_reference=tag))
    first=dict(id=batch,checked=True,quantities={a["id"]:"2",b["id"]:"2.5"},waybill_number="A-"+tag,waybill_date=day)
    owner.request("purchase-check",first,expect=409)
    first["quantities"][b["id"]]="1"
    parts=[dict(quantity="0.5",lot="К-1",unit_cost="20"),dict(quantity="0.5",lot="К-2",unit_cost="20")]
    first.update(expected={a["id"]:2000,b["id"]:2000},lots={b["id"]:dict(parts=parts)})
    owner.request("purchase-check",dict(first,lots={b["id"]:dict(parts=parts+[parts[0]])}),expect=422)
    assert not read()["receipts"] and all(item["received"]==0 for item in read()["items"])
    key=str(uuid.uuid4())
    ok=owner.request("purchase-check",first,key=key)
    assert ok==owner.request("purchase-check",first,key=key)
    owner.request("purchase-check",first,expect=409)
    second=dict(first,waybill_number="B-"+tag)
    owner.request("purchase-check",second,expect=409)
    partial=read()
    assert len(partial["receipts"])==1 and partial["items"][1]["received"]==1000
    body=partial["discrepancy"]["body"]
    assert "оплачено 60,00 ₽" in body and "разница 1 шт. на сумму 20,00 ₽" in body and a["item"]["name"] not in body
    line=partial["receipts"][0]["lines"][1]
    assert line["cost"]==2000 and [p["lot"] for p in line["parts"]]==["К-1","К-2"]
    remaining=dict(second,quantities={b["id"]:"1"},expected={b["id"]:1000})
    owner.request("purchase-check",dict(remaining,expected={b["id"]:2000}),expect=409)
    owner.request("purchase-check",remaining)
    assert read()["status"]=="received"
    print("OK stale item set, corrected waybill after rollback, paid amount and missing value at invoice cost")


def exercise(f):
    day=datetime.now(timezone(timedelta(hours=5))).date().isoformat()
    owner=sign_in(f["email"],f["password"])
    tag=uuid.uuid4().hex[:8]
    receiver,_=invite(owner,"storekeeper",f["password"],tag)
    material,batch=prepare(owner,tag)
    read=lambda:owner.request("purchase-batch",id=batch)
    stock=lambda:owner.request("material",id=material)
    line=read()["items"][0]["id"]
    invoice=dict(id=batch,invoice_number=tag,invoice_date=day,invoice_amount="60",invoice_prices={line:"11.25"},invoice_extra="3.75")
    owner.request("supplier-invoice",dict(invoice,invoice_amount="60.01"),expect=422)
    owner.request("supplier-invoice",dict(invoice,invoice_prices={str(uuid.uuid4()):"11.25"}),expect=422)
    assert read()["items"][0]["invoice_unit_cost"] is None
    owner.request("supplier-invoice",invoice)
    owner.request("purchase-paid",dict(id=batch,paid_on=day,payment_reference=tag))
    assert int(read()["items"][0]["invoice_unit_cost"])==1125 and read()["invoice_extra"]==375
    receipt=dict(id=batch,checked=True,quantities={line:"1"},lots={line:dict(lot="QA-A",unit_cost="11.25",expires_on="2031-01-02")})
    receiver.request("purchase-check",receipt,expect=422)
    receipt.update(waybill_number="№ АБ-001",waybill_date=day)
    key=str(uuid.uuid4())
    result=receiver.request("purchase-check",receipt,key=key)
    assert result==receiver.request("purchase-check",receipt,key=key)
    owner.request("purchase-check",dict(receipt,waybill_number="аб- 001"),expect=409)
    owner.request("purchase-check",dict(receipt,waybill_number="\u00a0№ аБ-0\u202f01"),expect=409)
    receiver.request("purchase-check",dict(receipt,quantities={line:"0.5"}),expect=409)
    assert len(read()["receipts"])==1 and stock()["stock"]==1000
    second=dict(receipt,waybill_number="АБ-002",lots={line:dict(lot="QA-B",unit_cost="12")})
    owner.request("purchase-check",second,expect=409)
    owner.request("purchase-check",dict(second,reviewed=True),expect=422)
    approved=dict(second,reviewed=True,cost_review="Согласование QA")
    receiver.request("purchase-check",approved,expect=409)
    assert len(read()["receipts"])==1 and stock()["stock"]==1000 and len(stock()["lots"])==1
    owner.request("purchase-check",approved)
    history=read()["receipts"][0]
    assert history["waybill_number"]=="АБ-002" and history["cost_review"]==approved["cost_review"]
    assert history["lines"][0]["agreed_cost"]==1125 and history["lines"][0]["unit_cost"]==1200
    storage=receiver.request("purchase-batch",id=batch)
    assert "cost_review" not in storage["receipts"][0] and "invoice_amount" not in storage
    assert {lot["label"]:int(lot["unit_cost"]) for lot in stock()["lots"]}=={"QA-A":1125,"QA-B":1200}
    receiver.request("purchase-check",dict(receipt,waybill_number="АБ-003",quantities={line:"3"}))
    assert read()["status"]=="received" and stock()["stock"]==5000 and len(read()["receipts"])==3
    assert any("АБ-002" in row["note"] for row in stock()["movements"])
    # The original single-material purchasing path has no supplier directory ID.
    legacy=owner.request("material",dict(name="Гипс "+tag,sku="OLD-"+tag,unit="г",minimum="1",target="4"))["id"]
    single=next(row for row in owner.request("purchases") if row["material_id"]==legacy and row["status"]=="draft")
    owner.request("purchase-order",dict(id=single["id"],supplier="QA"))
    data=dict(id=single["id"],quantity="1",waybill_number="0001",waybill_date=day)
    receiver.request("purchase-receive",data)
    owner.request("purchase-receive",data,expect=409)
    assert owner.request("material",id=legacy)["stock"]==1000
    tiny=dict(data,waybill_number="0002",expected=3000,parts=[
        dict(lot="А",quantity="0,5",unit_cost="0.01"),dict(lot="Б",quantity="0.5",unit_cost="0.01")])
    receiver.request("purchase-receive",dict(tiny,lot="mixed"),expect=422)
    receiver.request("purchase-receive",tiny)
    inventory=owner.request("material",id=legacy)
    assert inventory["stock"]==2000 and len(inventory["lots"])==3
    assert sorted(x["cost"] for x in inventory["movements"][0]["lots"])==[0,1]
    print("OK ST16/18 · same or different request keys, supplier number, legacy purchase, price check, rollback, roles, 3 lots and 5 g")
    check_split(owner,day)


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
