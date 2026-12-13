"""A new billable order uses the selected delivered item, not the old price or receipt."""
from datetime import datetime
from uuid import uuid4
from concurrent.futures import ThreadPoolExecutor
from zoneinfo import ZoneInfo
import quality_checks as qc
from supply_roles import sign_in
from smoke import Client
from portal_intake import send


def today():
    return datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()


def hand(owner,order):
    card=owner.request("journal",id=order)
    return owner.request("journal-handoff",dict(id=order,item_ids=[i["id"] for i in card["items"]],
        recipient="Клиника",handed_on=today()))


def report(order,item):
    return dict(order=order,reason="Требуется переделка",items=[dict(item_id=item["id"],quantity=item["quantity"])])


def set_rate(f,owner,price):
    quote=owner.request("journal-quote",**f["scope"])
    owner.request("journal-rate",dict(f["scope"],price=price,valid_from=today(),revision=quote["revision"]))


def prepare(f):
    owner,admin,tech=qc.prepare(f)
    order=qc.create(f,owner,tech,["11","12"])
    owner.request("production-quality",dict(order_id=order,checked=True))
    hand(admin,order)
    owner.request("journal-payment",dict(id=order,amount="3000",reference="TEST-"+order[:8],received_on=today()))
    a,b=owner.request("journal",id=order)["items"]
    claim=owner.request("warranty-report",report(order,b))["id"]
    set_rate(f,owner,"4200")
    f.update(order=order,claim=claim)
    return owner,admin,tech


def decision(f,quote):
    return dict(id=f["claim"],decision="billable",responsibility="clinic",note="Согласована новая работа",
        version=quote["version"],due_on=f["due"],input_kinds=[r["input_kind"] for r in quote["rows"]],
        confirmed=True,confirmed_total=quote["subtotal"],branch=f["branch"],handover_mode="self")


def exercise(f):
    owner,admin,tech=prepare(f)
    order,claim=f["order"],f["claim"]
    quote=lambda:owner.request("warranty-quote",id=claim)
    card=lambda n:owner.request("journal",id=n)
    original=card(order)
    a,b=original["items"]
    assert original["balance"]==600000 and original["charged"]==900000
    q=quote()
    assert q["subtotal"]==420000 and len(q["rows"])==1
    assert q["rows"][0]["teeth"]=="12" and q["rows"][0]["source"]=="doctor"
    issue="warranty-decision"
    body=decision(f,q)
    for actor in (admin,tech):
        actor.request("warranty-quote",id=claim,expect=403)
        actor.request(issue,body,expect=403)
    for values,code in [({"confirmed":False},422),({"note":""},422),({"manual_prices":{b["id"]:"10"}},422),
                        ({"confirmed_total":1},409),({"input_kinds":[]},422),({"branch":None},422),
                        ({"version":"old"},409),({"due_on":"2019-01-01"},422)]:
        owner.request(issue,dict(body,**values),expect=code)
    set_rate(f,owner,"4150")
    owner.request(issue,body,expect=409)
    set_rate(f,owner,"4200")
    owner.request(issue,body,expect=409)
    assert owner.request("warranty-claims",order=order)[0]["state"]=="reported"
    key=str(uuid4())
    current=decision(f,quote())
    created=owner.request(issue,current,key=key)
    assert owner.request(issue,current,key=key)==created
    owner.request(issue,current,expect=409)
    owner.request("warranty-report",report(order,b),expect=409)
    child=created["order_id"]
    next_card=card(child)
    assert not next_card["warranty"] and next_card["total"]==420000 and not next_card["charged"]
    assert next_card["case_code"]!=original["case_code"] and next_card["status"]=="accepted"
    assert next_card["original_order"]["id"]==order and next_card["original_order"]["decision"]=="billable"
    claims=owner.request("warranty-claims",order=order)
    assert len(claims)==1 and claims[0]["child_order_id"] is None and claims[0]["billable_order_id"]==child
    item,=next_card["items"]
    assert str(claims[0]["items"][0]["billable_item_id"])==str(item["id"]) and item["teeth"]=="12"
    assert not item["quality_checked_at"] and not next_card["handoffs"]
    task,=tech.request("production-queue",order=child)
    complete=dict(order_id=child,id=task["id"],minutes=8)
    tech.request("production-finish",complete,expect=409)
    owner.request("production-source",dict(order_id=child,reference="SCAN-NEW"))
    tech.request("production-finish",complete)
    owner.request("production-quality",dict(order_id=child,checked=True))
    assert not card(child)["charged"]
    assert hand(admin,child)["charged"]==420000
    assert owner.request("document-preview",id=child,kind="invoice")["total"]==420000
    assert card(order)["charged"]==900000 and card(order)["balance"]==600000
    assert card(child)["balance"]==420000
    print("Billable claim OK. 12 only, new case and input, doctor rate 4200, stale price and replays, original 9000/3000/6000 untouched, separate handoff and invoice.")
    claim=owner.request("warranty-report",report(order,a))["id"]
    f["claim"]=claim
    current=decision(f,quote())
    other=sign_in(f["email"],f["password"])
    def run(pair):
        actor,payload=pair
        try:
            return actor.request(issue,payload)
        except AssertionError as e:
            assert e.args[0][2]==409,e
            return None
    with ThreadPoolExecutor(max_workers=2) as pool:
        results=list(pool.map(run,[(owner,current),(other,dict(current,decision="approved",source="digital"))]))
    assert sum(bool(r) for r in results)==1
    history=owner.request("warranty-claims",order=order)
    row=next(i for i in history if i["id"]==claim)
    assert bool(row["child_order_id"])!=bool(row["billable_order_id"])
    print("Race OK. One winner between paid work and warranty for 11, one link only.")
    owner.request("journal-accrual",dict(clinic=f["clinic"],revision=0,basis="handoff",confirmed=True))
    doctor=Client()
    token=owner.request("invite",dict(clinic_doctor_id=f["doctors"][0],id=f["clinic"]))["token"]
    doctor.register("Врач",token,f["password"])
    separate=Client()
    token=owner.request("invite",dict(clinic_doctor_id=f["doctors"][1],id=f["clinic"]))["token"]
    separate.register("Другой врач",token,f["password"])
    manual=send(f,doctor,[dict(name="По заявке",quantity=1,teeth="21",shade="B2")])
    owner.request("order-price-override",dict(id=manual,prices=["1500"],reason="Оценка",
        intake_version=card(manual)["intake"]["version"]))
    admin.request("status",dict(id=manual,status="accepted",handover_mode="self",
        intake_version=card(manual)["intake"]["version"]))
    line=card(manual)["items"][0]
    owner.request("production-plan-position",dict(order_id=manual,item_id=str(line["id"]),steps=f["steps"]))
    def finish(n):
        owner.request("production-source",dict(order_id=n,reference="SCAN-"+n[:8]))
        for task in tech.request("production-queue",order=n):
            tech.request("production-finish",dict(id=task["id"],order_id=n,minutes=5))
        owner.request("production-quality",dict(order_id=n,checked=True))
    finish(manual)
    hand(admin,manual)
    claim=doctor.request("warranty-report",report(manual,line))["id"]
    f["claim"]=claim
    q=quote()
    assert q["subtotal"]==0 and q["rows"][0]["manual"] and q["rows"][0]["needs_plan"]
    current=decision(f,q)
    doctor.request("warranty-quote",id=claim,expect=403)
    doctor.request(issue,current,expect=403)
    owner.request(issue,current,expect=422)
    manual_price={str(line["id"]):"2625,75"}
    extra=owner.request(issue,dict(current,manual_prices=manual_price,confirmed_total=262575))["order_id"]
    assert card(extra)["command"]=="plan" and card(extra)["total"]==262575
    assert doctor.request("order",id=extra)["original_order"]["id"]==manual
    assert doctor.request("warranty-claims",order=manual)[0]["items"][0]["amount"]==262575
    separate.request("order",id=extra,expect=404)
    separate.request("warranty-claims",order=manual,expect=404)
    owner.request("status",dict(id=extra,status="ready"),expect=409)
    owner.request("production-plan-position",dict(order_id=extra,item_id=str(card(extra)["items"][0]["id"]),steps=f["steps"]))
    finish(extra)
    assert hand(admin,extra)["charged"]==262575 and card(manual)["charged"]==150000
    print("Manual line OK. Doctor report, different doctor isolated. New price 2625.75 and own plan, prior 1500 unchanged.")
    other_scope=dict(f["scope"],doctor_id=f["doctors"][1])
    rate=owner.request("journal-quote",**other_scope)
    bridge=owner.request("journal-create",dict(other_scope,kind="bridge",teeth=["14","15","16"],shade="A2",source="digital",
        branch=f["branch"],version=rate["version"],due_on=f["due"],handover_mode="self"))["id"]
    finish(bridge)
    hand(owner,bridge)
    line,=card(bridge)["items"]
    claim=owner.request("warranty-report",report(bridge,line))["id"]
    f["claim"]=claim
    owner.request("clinic-discount",dict(clinic=f["clinic"],discount="10"))
    q=quote()
    assert q["subtotal"]==1215000 and q["rows"][0]["adjustment"]==-135000
    current=decision(f,q)
    owner.request("journal-accrual",dict(clinic=f["clinic"],revision=1,basis="ready",confirmed=True))
    owner.request(issue,current,expect=409)
    renewal=owner.request(issue,decision(f,quote()))["order_id"]
    unit,=card(renewal)["items"]
    assert unit["kind"]=="bridge" and unit["quantity"]==3 and unit["teeth"]=="14 15 16"
    finish(renewal)
    assert card(renewal)["charged"]==1215000 and not card(renewal)["handoffs"]
    hand(admin,renewal)
    assert card(renewal)["charged"]==1215000 and card(bridge)["charged"]==1350000
    print("Bridge OK. All 3 links, 10 percent discount applied once. New agreement invalidated preview. Single 12150 ready accrual.")


if __name__=="__main__":
    f=qc.setup()
    try:
        exercise(f)
    finally:
        qc.toggle(f["lab"],False)
