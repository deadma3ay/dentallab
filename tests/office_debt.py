"""Ordinary invoices, including one payment on a non-anchor period order."""
from datetime import datetime
from uuid import uuid4
from zoneinfo import ZoneInfo

from journal_shift import setup,toggle
from smoke import Client,owner_token,ready_one_off
from supply_roles import sign_in


def fixture(f):
    toggle(f["lab"],False)
    users={k:sign_in(f[k],f["password"]) for k in ("email","administrator")}
    owner=users["email"]
    def create(title,price,doctor=0):
        order=owner.request("new-order",dict(title=title,clinic=f["clinic"],branch=f["branch"],
            doctor_id=f["doctors"][doctor],source="digital",priority="normal",due_on="2031-02-01",
            items=[dict(name="Коронка",teeth="21",shade="A2",quantity=1,price=price)]))["id"]
        ready_one_off(owner,order)
        return order
    single=create("Отдельная работа","9000")
    assert owner.request("orders",status="debt")["count"]==0
    preview=owner.request("document-preview",id=single)
    doc=owner.request("issue",dict(id=single,kind="invoice",with_act=True,with_detail=True,
        preview_hash=preview["preview_hash"]))["id"]
    owner.request("clinic-billing",dict(id=f["clinic"],mode="monthly"))
    a,b=create("Первая работа","4000"),create("Вторая работа","5000",1)
    period=next(r["period"] for r in owner.request("billing-preparations") if r["order_id"]==a)
    data=dict(clinic=f["clinic"],period=period,orders=a+","+b)
    preview=owner.request("period-document-preview",**data)
    bill=owner.request("period-document-issue",dict(data,preview_hash=preview["preview_hash"]))["id"]
    return users,dict(single=single,doc=doc,a=a,b=b,bill=bill)


def exercise():
    f=setup()
    users,c=fixture(f)
    owner,admin=users["email"],users["administrator"]
    single,a,b=c["single"],c["a"],c["b"]
    def debt(**params):
        return owner.request("orders",status="debt",**params)
    def check(expected):
        result=debt()
        current={r["id"]:r["office_action"] for r in owner.request("orders",status="all")["rows"]}
        assert all(row["office_action"]==current[row["id"]] and "draft_ready" not in row for row in result["rows"])
        amounts={row["id"]:row["settlement"]["balance"] for row in result["rows"]}
        assert amounts==expected,(amounts,expected)
        assert result["count"]==len(expected)
        assert result["debt"]==sum(expected.values())==int(owner.request("documents",finance=1)["totals"]["due"])
    def payload(oid,amount,ref):
        info=owner.request("order",id=oid)["settlement"]
        assert info==next(r["settlement"] for r in debt()["rows"] if r["id"]==oid)
        return dict(id=oid,invoice_id=info["invoice_id"],version=info["version"],amount=amount,
            received_on=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat(),
            reference=ref,method="card",note="Внутренняя отметка",confirmed=True)
    pay="office-order-payment"
    check({single:900000,a:400000,b:500000})
    assert debt(page=2)["debt"]==1800000 and not debt(page=2)["rows"]
    assert debt(doctor_id=f["doctors"][1])["debt"]==500000
    assert debt(q="Первая")["debt"]==400000
    assert debt(q="зуб 21")["debt"]==1800000 and debt(q="зуб 11")["debt"]==0
    assert debt(q="Коронка")["count"]==3 and debt(q="№ 2")["debt"]==400000
    assert debt(q="2")["rows"][0]["id"]==a
    clinic=Client()
    clinic.register("Клиника",owner.request("invite",dict(id=f["clinic"]))["token"],f["password"])
    part=payload(single,"3000","П001")
    for who in (admin,clinic):
        who.request("orders",status="debt",expect=403)
        who.request(pay,part,expect=403)
        assert "settlement" not in str(who.request("orders"))
        assert "settlement" not in who.request("order",id=single)
    other=Client()
    other.register("Другая лаборатория",owner_token(),f["password"])
    assert other.request("orders",status="debt")["debt"]==0
    other.request(pay,part,expect=404)
    for changes,code in ((dict(confirmed=False),422),(dict(amount="9000.01"),409),(dict(invoice_id=c["bill"]),409),
            (dict(received_on="2099-12-10"),422),(dict(method="unknown"),422),(dict(version="stale"),409)):
        owner.request(pay,dict(part,**changes),expect=code)
    key=str(uuid4())
    ok=owner.request(pay,part,key=key)
    assert owner.request(pay,part,key=key)==owner.request(pay,part)==ok
    owner.request(pay,dict(part,reference="П002"),expect=409)
    owner.request(pay,dict(part,note="Другой"),expect=409)
    check({single:600000,a:400000,b:500000})
    assert "Внутренняя отметка" not in str(clinic.request("document",id=c["doc"]))
    receipt,=owner.request("document",id=c["doc"])["payments"]
    assert receipt["office_note"]==part["note"] and receipt["office_method"]=="card"
    print("PASS ordinary 9000 minus 3000, receipt, roles, duplicate, overage and stale dialog",flush=True)
    # The second doctor's designated payment must not settle the earlier work.
    designated=payload(b,"2300.15","П003")
    owner.request(pay,designated)
    check({single:600000,a:400000,b:269985})
    assert debt(doctor_id=f["doctors"][1])["debt"]==269985
    owner.request(pay,dict(designated,id=a),expect=409)
    owner.request("payment",dict(id=c["bill"],amount="1000",reference="П004"))
    check({single:600000,a:300000,b:269985})
    old=payload(b,"100","П005")
    owner.request("invoice-correction",dict(id=c["bill"],order_id=b,amount="100",direction="decrease",
        reason="Уточнение",correction_count=0))
    owner.request(pay,old,expect=409)
    check({single:600000,a:300000,b:259985})
    owner.request(pay,payload(b,"2599.85","П006"))
    check({single:600000,a:300000})
    assert debt(q="Вторая")["debt"]==0
    print("PASS grouped share, direct payment on second order, untargeted funds and correction",flush=True)
    old=payload(single,"6000","П007")
    owner.request("document-revise",dict(id=c["doc"],revision=1,discount="10",delivery="100",
        items=[dict(original_index=0,name="Коронка",price="9000",unit="шт.",quantity=1)]))
    owner.request(pay,old,expect=409)
    check({single:520000,a:300000})
    owner.request("payment",dict(id=c["doc"],amount="5500",reference="П008",overpayment_confirmed=True,expected_balance=520000,invoice_revision=2,confirmed_excess=30000))
    check({a:300000})
    assert owner.request("order",id=single)["settlement"]["balance"]==-30000
    owner.request("payment-refund",dict(id=c["doc"],amount="300",reference="В001",reason="Переплата"))
    check({a:300000})
    print("PASS original amount, discount, delivery, overpayment kept separate and refund",flush=True)
    credit=owner.request("advance-receive",dict(clinic=f["clinic"],amount="300",reference="Аванс П009"))["id"]
    owner.request("advance-allocate",dict(invoice=c["bill"],advance=credit,amount="300"))
    check({a:270000})
    assert debt(q="Первая")["debt"]==270000
    print("PASS clinic advance reduces the remaining period balance once",flush=True)

    from finance_shift import delivered
    toggle(f["lab"],True)
    tech=sign_in(f["technician"],f["password"])
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    handed=delivered(f,owner,tech,day)
    summary=debt()
    item=next(r for r in summary["rows"] if r["id"]==handed)
    assert item["settlement"]["by_work"] and item["settlement"]["invoice_id"] is None
    assert summary["debt"]==1170000==int(owner.request("journal",filter="debt")["debt"])
    matched=debt(q="zr-crown")
    assert matched["count"]==1 and matched["debt"]==900000
    assert matched["rows"][0]["id"]==handed and matched["rows"][0]["work"]["others"]==1
    assert debt(q="Коронка")["debt"]==1170000
    print("PASS two matching crowns on one order count as one debt",flush=True)
    owner.request(pay,dict(part,id=handed,reference="П010"),expect=409)
    print("PASS unbilled handoff matches the journal and rejects ordinary payment",flush=True)


if __name__=="__main__":
    exercise()
