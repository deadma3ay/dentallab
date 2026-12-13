"""UX 3.2. Run reports and CAD re-export in an isolated lab. No equipment connection."""
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime
import hashlib
import uuid
from zoneinfo import ZoneInfo
from production_lots import receive
from journal_shift import setup, toggle
from supply_roles import sign_in


def prepare(f,owner,tech,printing=False):
    tag=uuid.uuid4().hex[:6]
    material=owner.request("material",dict(name="Смола" if printing else "Цирконий",
        sku="M-"+tag,unit="мл" if printing else "г",minimum="0",target="0"))["id"]
    receive(owner,material,"P-A" if printing else "Z-A","4","650")
    receive(owner,material,"PLAN","1","600")
    catalog=owner.request("catalog-item",dict(name="Коронка "+tag,sku="C-"+tag,unit="шт.",price="4500"))["id"]
    owner.request("production-template",dict(id=catalog,steps=[dict(name="Печать" if printing else "Фрезеровка",minutes=10,
        technician_id=tech.session()["id"],material_id=material,quantity="1")]))
    scope=dict(clinic=f["clinic"],catalog_id=catalog,doctor_id=f["doctors"][0])
    quote=owner.request("journal-quote",**scope)
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    created=owner.request("journal-create",dict(scope,version=quote["version"],kind="single",teeth=["11","12"],
        branch=f["branch"],shade="A2",due_on=day,handover_mode="self",input_kinds=["digital","digital"]))
    order=created["id"]
    owner.request("production-source",dict(order_id=order,reference="QA-"+tag))
    return dict(order=order,material=material,catalog=catalog)


def fixture():
    f=setup()
    users={k:sign_in(f[k],f["password"]) for k in ("email","administrator","technician")}
    return users,prepare(f,users["email"],users["technician"])


def output(work,n=0):
    return dict(work,previous_revision=n,sha256=hashlib.sha256(bytes([n])).hexdigest(),
        format="stl",bytes=134,estimate="0.85",estimate_basis="software",estimate_program="CAM QA")


def mill(f,owner,tech,admin):
    ids=prepare(f,owner,tech)
    order,material=ids["order"],ids["material"]
    queue=lambda:tech.request("production-queue",order=order)
    detail=lambda:owner.request("order",id=order)
    stock=lambda:owner.request("material",id=material)
    lots={l["label"]:l["id"] for l in stock()["lots"]}
    a,b=[dict(id=t["id"],order_id=order) for t in queue()]
    tech.request("production-output",output(a),expect=409)
    tech.request("production-start",a)
    admin.request("production-output",output(a),expect=403)
    for values in [dict(estimate_basis=None),dict(estimate_basis="manual"),dict(estimate_basis="measured"),
                   dict(estimate=""),dict(estimate_program=" "),dict(estimate_program="x"*101)]:
        tech.request("production-output",dict(output(a),**values),expect=422)
    assert not queue()[0]["outputs"]
    result=tech.request("production-output",output(a))
    again=tech.request("production-output",output(a))
    assert not again["estimate_conflict"]
    different=tech.request("production-output",dict(output(a),estimate="1.25",estimate_program="Other"))
    assert different["estimate_conflict"] and different["id"]==result["id"]
    first=queue()[0]["outputs"][0]
    assert first["estimate_basis"]=="software" and first["estimate_program"]=="CAM QA" and first["estimate"]==850
    assert first["author"]==tech.session()["name"]
    assert again["id"]==result["id"] and again["duplicate"] and len(queue()[0]["outputs"])==1
    tech.request("production-output",dict(output(a,1),previous_revision=0),expect=409)
    version=tech.request("production-output",dict(output(a,1),estimate_basis="manual",estimate_program=""))
    latest=queue()[0]["outputs"][0]
    assert latest["estimate"]==850 and latest["estimate_basis"]=="manual" and latest["estimate_program"] is None
    assert not queue()[0]["runs"] and not any(m["kind"]=="consume" for m in stock()["movements"])
    assert version["revision"]==2
    assert stock()["stock"]==5000 and stock()["reserved"]==2000
    tech.request("production-finish",dict(a,quantity="1"),expect=409)
    report=dict(a,method="mill",basis="report",reference="CAM-52",job="job-a",run="01",blank="disk-1",
        quantity="1",outcome="done",lot_id=lots["Z-A"],output_id=version["id"],confirmed=True)
    admin.request("production-run",report,expect=403)
    tech.request("production-run",dict(report,output_id=result["id"]),expect=409)
    tech.request("production-run",dict(report,confirmed=False),expect=422)
    tech.request("production-run",dict(report,reference=""),expect=422)
    tech.request("production-run",dict(report,quantity="1.1"),expect=409)
    hold=dict(material=material,lot_id=lots["Z-A"],quarantined=True,revision=0,reason="Проверка")
    owner.request("stock-lot-quarantine",hold)
    tech.request("production-run",report,expect=409)
    owner.request("stock-lot-quarantine",dict(hold,quarantined=False,revision=1))
    second=sign_in(f["technician"],f["password"])
    with ThreadPoolExecutor(2) as pool:
        results=list(pool.map(lambda client:client.request("production-run",report),[tech,second]))
    assert sorted(r["duplicate"] for r in results)==[False,True] and results[0]["id"]==results[1]["id"]
    assert tech.request("production-run",dict(report,job="JOB-A",quantity="1.00"))["duplicate"]
    tech.request("production-run",dict(report,quantity="0.8"),expect=409)
    task=queue()[0]
    assert task["reserved_quantity"]==0 and task["run_quantity"]==1000
    assert "cost" not in task["runs"][0] and "remaining_cost" not in task["runs"][0]
    assert stock()["stock"]==4000 and stock()["reserved"]==1000
    assert detail()["tasks"][0]["runs"][0]["remaining_cost"]==195000
    finish=dict(a,minutes=10,run_id=results[0]["id"],material_revision=task["material_revision"])
    tech.request("production-finish",dict(finish,quantity="1"),expect=409)
    tech.request("production-finish",dict(finish,run_id=None),expect=409)
    tech.request("production-finish",finish)
    assert tech.request("production-run",report)["duplicate"]
    tech.request("production-start",b)
    version=tech.request("production-output",output(b))
    paired=dict(report,**b,output_id=version["id"])
    tech.request("production-run",dict(paired,blank="disk-2"),expect=409)
    tech.request("production-run",dict(paired,lot_id=lots["PLAN"]),expect=409)
    rid=tech.request("production-run",paired)["id"]
    tech.request("production-finish",dict(b,minutes=10,material_revision=queue()[0]["material_revision"],run_id=rid))
    card=detail()
    costs=card["costs"]
    assert int(card["total"])==int(costs["commercial"])==900000
    money=costs["categories"]["material"]
    assert int(money["planned"])==120000 and int(money["actual"])==130000,money
    assert [t["usage_origin"] for t in card["tasks"]]==["runs","runs"]
    assert sum(t["runs"][0]["cost"] for t in card["tasks"])+card["tasks"][0]["runs"][0]["remaining_cost"]==260000
    assert stock()["stock"]==3000 and stock()["reserved"]==0
    moves=[m for m in stock()["movements"] if m["kind"]=="consume"]
    assert {m["model_revision"] for m in moves}=={1,2} and all(m["blank"]=="DISK-1" and m["usage_basis"]=="report" for m in moves)
    assert next(l for l in stock()["lots"] if l["blank"]=="DISK-1")["remaining_cost"]==130000
    assert {m["estimate_basis"] for m in moves}=={"software","manual"}
    assert all(m["run_reference"]=="CAM-52" and m["estimate"]==850 and m["quantity"]==1000 for m in moves)
    assert all(m["estimate_author"]==first["author"] and not m["manual_origin"] for m in moves)
    assert len(moves)==2 and {m["item_teeth"] for m in moves}=={"11","12"}
    print("Mill OK. 2 versions, duplicate export, quarantine and concurrent replay, 2 allocations, 1200 / 1300, remaining 1300, billed 9000.")

    blank=dict(material=material,lot_id=lots["Z-A"])
    ledger=lambda:owner.request("blank-allocation",**blank)
    tech.request("blank-allocation",**blank,expect=403)
    admin.request("blank-allocation",**blank,expect=403)
    owner.request("blank-allocation",material=material,lot_id=lots["PLAN"],expect=404)
    owner.request("blank-allocation",**blank,page=0,expect=422)
    view=ledger()
    assert view["state"]=="balanced" and view["orders"]==1 and view["movements"]==2,view
    assert {e["teeth"] for e in view["entries"]}=={"11","12"}
    assert view["totals"]["received"]==dict(quantity=4000,cost=260000)
    assert view["totals"]["allocated"]==view["totals"]["remaining"]==dict(quantity=2000,cost=130000)
    scope=dict(clinic=f["clinic"],catalog_id=ids["catalog"],doctor_id=f["doctors"][0])
    quote=owner.request("journal-quote",**scope)
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    second=owner.request("journal-create",dict(scope,version=quote["version"],kind="single",teeth=["21"],
        branch=f["branch"],shade="A2",due_on=day,handover_mode="self",input_kinds=["digital"]))["id"]
    owner.request("production-source",dict(order_id=second,reference="QA-"+uuid.uuid4().hex[:6]))
    task=lambda:tech.request("production-queue",order=second)[0]
    work=dict(id=task()["id"],order_id=second)
    tech.request("production-start",work)
    v=tech.request("production-output",output(work))
    rid=tech.request("production-run",dict(report,**work,job="JOB-B",output_id=v["id"]))["id"]
    tech.request("production-finish",dict(work,minutes=10,material_revision=task()["material_revision"],run_id=rid))
    view=ledger()
    assert view["state"]=="balanced" and view["orders"]==2 and view["movements"]==3,view
    assert {e["order_id"] for e in view["entries"]}=={order,second} and view["entries"][0]["teeth"]=="21"
    assert view["totals"]["allocated"]==dict(quantity=3000,cost=195000)
    base=dict(order_id=second,task_id=work["id"])
    options=owner.request("usage-options",**base)
    owner.request("usage-correct",dict(base,version=options["version"],quantity="0.75",reason="Уточнение по отчёту",
        lot_usage=[dict(lot_id=blank["lot_id"],quantity="0.75")]))
    view=ledger()
    assert view["entries"][0]["kind"]=="usage_return" and view["entries"][0]["cost"]==-16250
    assert view["state"]=="balanced" and view["totals"]["allocated"]==dict(quantity=2750,cost=178750)
    assert int(owner.request("order",id=second)["total"])==450000
    for _ in range(4):
        audit=dict(blank,kind="waste",quantity="0.25",expected_remaining=1250,reason="Брак")
        waste=owner.request("stock-lot-audit",audit)
        view=ledger()
        assert view["state"]=="balanced" and view["totals"]["other"]==dict(quantity=250,cost=16250),view
        owner.request("stock-lot-audit",dict(audit,kind="reverse",audit_id=waste["id"],expected_remaining=1000,reason="Отмена списания"))
    view=ledger()
    tail=owner.request("blank-allocation",**blank,page=2)
    assert view["state"]==tail["state"]=="balanced" and view["movements"]==12 and view["pages"]==2
    assert len({e["id"] for e in view["entries"]+tail["entries"]})==12
    assert view["totals"]==tail["totals"] and view["totals"]["remaining"]==dict(quantity=1250,cost=81250)
    assert view["totals"]["other"]==dict(quantity=0,cost=0)
    print("Blank OK. 2 orders, 3 items, return, waste and reversal, 12 entries on 2 pages, 1787.50 + 812.50 = 2600.")


def unpriced(f,owner,tech):
    ids=prepare(f,owner,tech)
    order,material=ids["order"],ids["material"]
    receive(owner,material,"NO-PRICE","1","")
    stock=owner.request("material",id=material)
    lot=next(l["id"] for l in stock["lots"] if l["label"]=="NO-PRICE")
    task=tech.request("production-queue",order=order)[0]
    work=dict(id=task["id"],order_id=order)
    tech.request("production-start",work)
    v=tech.request("production-output",output(work))
    tech.request("production-run",dict(work,job="JOB-C",run="02",method="mill",basis="measured",blank="disk-x",
        output_id=v["id"],lot_id=lot,confirmed=True,quantity="0.5",outcome="done"))
    view=owner.request("blank-allocation",material=material,lot_id=lot)
    assert view["state"]=="unpriced" and view["entries"][0]["cost"] is None,view
    assert view["totals"]["remaining"]==view["totals"]["allocated"]==dict(quantity=500,cost=None)
    owner.request("blank-allocation",material=f["clinic"],lot_id=lot,expect=404)
    print("Blank OK. A missing unit cost remains unknown on both sides.")


def printing(f,owner,tech):
    ids=prepare(f,owner,tech,True)
    order,material=ids["order"],ids["material"]
    stock=lambda:owner.request("material",id=material)
    task=lambda:tech.request("production-queue",order=order)[0]
    work=dict(id=task()["id"],order_id=order)
    tech.request("production-start",work)
    model=tech.request("production-output",dict(output(work),estimate="",estimate_basis=None,estimate_program=""))
    assert task()["outputs"][0]["estimate"] is None and not task()["outputs"][0]["estimate_basis"]
    lot=next(l["id"] for l in stock()["lots"] if l["label"]=="P-A")
    report=dict(work,job="print-a",run="1",method="print",basis="measured",confirmed=True,quantity="1",
        output_id=model["id"],lot_id=lot,product_ml="0.6",supports_ml="0.2",outcome="failed")
    tech.request("production-run",report,expect=422)
    bad=dict(report,reason="Сбой подачи")
    rid=tech.request("production-run",bad)["id"]
    assert task()["runs"][0]["loss"]==1000
    cur=dict(work,material_revision=task()["material_revision"])
    tech.request("production-finish",dict(cur,run_id=rid),expect=409)
    request=tech.request("production-reserve-request",dict(cur,quantity="1",reason="Перепечатать"))
    if request["status"]=="pending":
        owner.request("production-reserve-review",dict(cur,request_id=request["id"],decision="approved"))
    assert task()["reserved_quantity"]==1000 and stock()["reserved"]==2000
    ok=dict(report,run="2",outcome="done",material_revision=task()["material_revision"])
    tech.request("production-run",ok,expect=422)
    ok.update(reason="Повтор после сбоя",loss="0.2")
    tech.request("production-run",dict(ok,loss="1"),expect=422)
    key=str(uuid.uuid4())
    good=tech.request("production-run",ok,key=key)
    assert good==tech.request("production-run",ok,key=key)
    assert tech.request("production-run",bad)["duplicate"]
    assert task()["runs"][0]["product_ml"]==600 and task()["run_quantity"]==2000
    tech.request("production-finish",dict(work,material_revision=task()["material_revision"],run_id=good["id"]))
    second=task()
    tech.request("production-finish",dict(id=second["id"],order_id=order,minutes=5,quantity="1",
        lot_usage=[dict(lot_id=lot,quantity="1")]))
    card=owner.request("order",id=order)
    one,two=card["tasks"]
    assert len(one["runs"])==2 and one["actual_quantity"]==2000 and two["usage_origin"]=="norm"
    assert stock()["stock"]==2000 and stock()["reserved"]==0 and int(card["total"])==900000
    assert len([m for m in stock()["movements"] if m["kind"]=="consume"])==3
    manual=[m for m in stock()["movements"] if m["kind"]=="consume" and not m["model_revision"]]
    assert len(manual)==1 and manual[0]["manual_origin"]=="norm"
    assert all(m["usage_basis"]=="measured" for m in stock()["movements"] if m["model_revision"])
    print("Print OK. Failed attempt and approved repeat, supports, scrap, no phantom shortage, manual norm, 3 withdrawals, 9000 unchanged.")


def variable(f,owner,tech):
    material=owner.request("material",dict(name="Смола тест",sku="VARIABLE",unit="мл"))["id"]
    receive(owner,material,"V-1","3","10")
    item=owner.request("catalog-item",dict(name="Тест печати",sku="VAR-1",unit="шт.",price="500"))["id"]
    owner.request("production-template",dict(id=item,steps=[dict(name="Печать",minutes=10,
        technician_id=tech.session()["id"],material_id=material,quantity="2",billing_unit="ml",
        billing_included=False,billing_rate="100")]))
    order=owner.request("new-order",dict(title="Повтор",clinic=f["clinic"],source="digital",branch=f["branch"],doctor_id=f["doctors"][0],
        due_on="2031-02-01",priority="normal",items=[dict(catalog_id=item,quantity=1)]))["id"]
    owner.request("status",dict(id=order,status="accepted"))
    owner.request("production-source",dict(order_id=order,reference="QA"))
    task=lambda:tech.request("production-queue",order=order)[0]
    work=dict(id=task()["id"],order_id=order)
    tech.request("production-start",work)
    v=tech.request("production-output",output(work))
    payload=dict(work,method="print",basis="measured",job="VAR",output_id=v["id"],quantity="0.8",
        lot_id=task()["available_lots"][0]["id"],product_ml="0.5",supports_ml="0.2",confirmed=True)
    tech.request("production-run",dict(payload,run="1",outcome="failed",reason="Брак"))
    current=dict(payload,run="2",outcome="done",reason="Повтор",loss="0.1")
    tech.request("production-run",current,expect=409)
    rid=tech.request("production-run",dict(current,material_revision=task()["material_revision"]))["id"]
    tech.request("production-finish",dict(work,run_id=rid,minutes=10,material_revision=task()["material_revision"]))
    owner.request("operation-time-correct",dict(id=order,task_id=work["id"],previous_minutes=10,minutes=11,reason="Тест"))
    details=owner.request("order",id=order)
    assert details["tasks"][0]["actual_quantity"]==1600 and details["operations"][0]["billing_quantity"]==700
    assert int(details["total"])==57000
    stock=owner.request("material",id=material)
    assert stock["reserved"]==0 and stock["stock"]==1400
    print("Variable OK. 1.6 ml withdrawn, 0.4 released, 0.7 billed after time correction. No charge for failed run or losses.")


if __name__=="__main__":
    f=setup()
    try:
        owner,tech,admin=[sign_in(f[k],f["password"]) for k in ("email","technician","administrator")]
        mill(f,owner,tech,admin)
        printing(f,owner,tech)
        unpriced(f,owner,tech)
        toggle(f["lab"],False)  # Legacy orders can bill a separate operation by volume.
        variable(f,owner,tech)
    finally:
        toggle(f["lab"],False)
