"""UX-39, UX-40. Two sessions, one disposable invoice, no real payments."""
from datetime import datetime,timedelta
from zoneinfo import ZoneInfo
from uuid import uuid4
from journal_shift import setup
from office_debt import fixture
from supply_roles import sign_in
from smoke import ORIGIN

def exercise(before=False):
    assert ORIGIN=="https://dental.invalid"
    f=setup()
    users,c=fixture(f)
    first,second=users["email"],sign_in(f["email"],f["password"])
    doc=c["doc"]
    day=(datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().replace(day=1)-timedelta(days=1)).isoformat()
    def read():
        return first.request("document",id=doc)
    def pay(ref,amount,balance,extra=0):
        return dict(id=doc,reference=ref,amount=amount,received_on=day,method="cash",note="Учебный пример",
            expected_balance=balance,invoice_revision=int(read()["revision"]),confirmed_excess=extra,overpayment_confirmed=extra>0)
    first.request("payment",pay("UX39","8000",900000))
    row=read()["payments"][0]
    print("UX-39",row.get("received_on"),row.get("office_method"),"expected",day,"cash",flush=True)
    old=pay("UX40","1200",100000,20000)
    second.request("payment",pay("Коллега","500",100000))
    if before:
        first.request("payment",old)
        print("BEFORE UX-40 confirmed 200, recorded excess", (read()["applied_paid"]-900000)/100,flush=True)
        return
    assert row["received_on"]==day and row["office_method"]=="cash" and row["office_note"]=="Учебный пример"
    assert row["created_at"][:10]!=day
    order=first.request("order",id=c["a"])["settlement"]
    first.request("office-order-payment",dict(id=c["a"],invoice_id=order["invoice_id"],version=order["version"],
        amount="100",received_on=day,reference="UX39-order",method="card",confirmed=True))
    report=first.request("reconciliation",clinic=f["clinic"],**{"from":day,"to":day})
    assert int(report["paid"])==860000,report["paid"]
    print("PASS invoice and order payments fall on the same business day",flush=True)
    res=first.request("payment",old,expect=409)
    assert res["invoice_state"]["balance"]==50000 and len(read()["payments"])==2,res
    first.request("payment",dict(old,expected_balance=50000),expect=409)
    first.request("payment",dict(old,invoice_revision=0),expect=409)
    first.request("payment",dict(id=doc,reference="UX40",amount="1200",overpayment_confirmed=True),expect=409)
    current=pay("UX40","1200",50000,70000)
    first.request("payment",dict(current,received_on="2099-12-01"),expect=422)
    first.request("payment",dict(current,method="unknown"),expect=422)
    key=str(uuid4())
    result=first.request("payment",current,key=key)
    assert first.request("payment",current,key=key)==first.request("payment",current)==result
    first.request("payment",dict(current,method="card"),expect=409)
    assert read()["applied_paid"]==970000 and len(read()["payments"])==3
    print("PASS UX-39/40 date, method, 2 sessions, new approval, duplicate, 700 excess")
if __name__=="__main__":
    exercise()
