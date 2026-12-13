"""Separate tariff quantity, FDI scope and handover for grouped work."""
from journal_shift import setup, toggle
from portal_pricing import configure
from supply_roles import sign_in
import uuid


def setup_tariff():
    f=configure(setup())
    owner=sign_in(f["email"],f["password"])
    worker=sign_in(f["technician"],f["password"]).session()["id"]
    mat=owner.request("material",dict(name="Полимер",sku="PL01",unit="г",minimum="0",target="0"))["id"]
    owner.request("stock-receipt",dict(material=mat,quantity="20",unit_cost="100",note="Контрольный приход"))
    for kind,name,unit,price,minutes in [("kit","Комплект кап","компл.","3200",30),("repair","Ремонт протеза","ед.","900",15)]:
        item=owner.request("catalog-item",dict(name=name,sku=kind.upper(),unit=unit,price=price,journal_kind=kind))["id"]
        owner.request("production-template",dict(id=item,steps=[dict(name="Обработка",technician_id=worker,minutes=minutes,
            material_id=mat,quantity="0.5")]))
        f[kind]=item
    return f


def exercise():
    f=setup_tariff()
    owner,admin,tech,doctor=[sign_in(f[k],f["password"]) for k in ("email","administrator","technician","doctor")]
    kit,repair=f["kit"],f["repair"]
    scope=dict(clinic=f["clinic"],doctor_id=f["doctors"][0])
    if not owner.request("journal-quote",**scope,catalog_id=kit)["allow_partial_handoff"]:
        owner.request("journal-policy",dict(clinic=f["clinic"],allow_partial_handoff=True))
    rates=admin.request("journal-quote",**scope,catalog_ids=kit+","+repair)
    works=[dict(kind="kit",catalog_id=kit,teeth=["11","12","13"],quantity=1,work_content="Две капы и футляр"),
           dict(kind="repair",catalog_id=repair,teeth=[],quantity=2,work_content="Восстановить два элемента")]
    for work in works:
        work.update(version=rates[work["catalog_id"]]["version"],note="Только для техника",input_kinds=["physical"])
    plan=dict(mode="here",received_from="QA тест",shipment_count=2,shipment_contents=["Оттиск","Протез"],positions=[[0],[1]])
    create=dict(scope,branch=f["branch"],handover_mode="self",due_on=f["due"],works=works,samples=plan)
    def invalid(**change):
        admin.request("journal-create",dict(create,works=[works[0],dict(works[1],**change)]),expect=422)
    for count in (0,-1,None,"1.5",101,True):
        invalid(quantity=count)
    invalid(teeth=["11"])
    invalid(teeth=["55"])
    invalid(work_content="Я"*301)
    invalid(input_kinds=["physical","physical"])
    invalid(kind="kit")
    saved=[dict(item=dict(id=w["catalog_id"]),key=str(uuid.uuid4()),kind=w["kind"],teeth=w["teeth"],
                quantity=str(w["quantity"]),work_content=w["work_content"]) for w in works]
    draft=admin.request("journal-draft-save",dict(body=dict(clinic=f["clinic"],works=saved)))
    read=admin.request("journal-draft")["body"]["works"]
    assert read[1]["quantity"]=="2" and read[1]["work_content"]==works[1]["work_content"]
    create["draft_revision"]=draft["revision"]
    key=str(uuid.uuid4())
    result=admin.request("journal-create",create,key=key)
    assert admin.request("journal-create",create,key=key)==result
    oid=result["id"]
    card=lambda: owner.request("journal",id=oid)
    view=card()
    items=view["items"]
    assert view["total"]==500000 and len(view["samples"])==2 and len(items)==2
    assert [(i["kind"],i["quantity"],i["teeth"],i["unit"]) for i in items]==[("kit",1,"11 12 13","компл."),("repair",2,"","ед.")]
    assert items[0]["sample_ids"]!=items[1]["sample_ids"]
    work=owner.request("document-preview",id=oid,kind="work_order")["snapshot"]
    tasks=tech.request("production-queue",order=oid)
    for rows in [work["items"],tasks,items]:
        assert [i["work_content"] for i in rows]==[w["work_content"] for w in works]
    assert [(t["planned_minutes"],t["required_quantity"],t["reserved_quantity"]) for t in tasks]==[(30,500,500),(30,1000,1000)]
    admin.request("journal-sample-review",dict(id=oid,shipment_id=items[1]["sample_ids"],decision="approved",checked=True))
    assert [t["source_ready"] for t in tech.request("production-queue",order=oid)]==[False,True]
    ref=dict(id=tasks[1]["id"],order_id=oid)
    tech.request("production-start",ref)
    tech.request("production-finish",dict(ref,quantity="1"))
    owner.request("production-quality",dict(order_id=oid,item_id=items[1]["id"],checked=True))
    admin.request("journal-handoff",dict(id=oid,item_ids=[items[1]["id"]],recipient="Представитель",handed_on=f["day"]))
    assert card()["balance"]==180000
    act=admin.request("document-preview",id=oid,kind="act",handoff_id=card()["handoffs"][0]["id"])
    assert act["total"]==180000 and act["snapshot"]["items"][0]["quantity"]==2
    assert works[1]["work_content"] not in str(act)
    print("PASS grouped tariff: 1 kit (3 teeth), 2 repairs (no FDI), 5000 RUB, 60 min, 1.5 g, two sources and tasks, repair act 1800")
    review=admin.request("journal-repeat-preview",id=oid)
    assert "Только для техника" not in str(review)
    a,b=[i["id"] for i in review["items"]]
    admin.request("journal-repeat",dict(id=oid,item_ids=[a,b],version=review["version"],keep_doctor=True,
                  parameters={a:[],b:["work_content"]}))
    rows=admin.request("journal-draft")["body"]["works"]
    assert [w["quantity"] for w in rows]==["1","2"] and [w["work_content"] for w in rows]==["",works[1]["work_content"]]
    assert all(not w.get("note") for w in rows)
    quote=doctor.request("catalog",basket=kit+":1,"+repair+":2")
    assert quote["total"]==500000
    data=dict(title="Два вида работ",priority="normal",source="digital",branch=f["branch"],due_on=f["due"],
        basket_version=quote["version"],items=[dict(catalog_id=kit,teeth="14, 15, 16",quantity=1,work_content="Пара кап"),
            dict(catalog_id=repair,quantity=2,work_content="Замена креплений")])
    for teeth in ("99","14 14","14, 15, 15"):
        doctor.request("new-order",dict(data,items=[dict(data["items"][0],teeth=teeth),data["items"][1]]),expect=422)
    portal=doctor.request("new-order",data)["id"]
    view=owner.request("order",id=portal)
    assert view["total"]==500000 and [(i["quantity"],i["teeth"],i["work_content"]) for i in view["items"]]==[
        (1,"14 15 16","Пара кап"),(2,"","Замена креплений")]
    admin.request("status",dict(id=portal,status="accepted",intake_version=admin.request("journal",id=portal)["intake"]["version"]))
    assert len(tech.request("production-queue",order=portal))==2
    print("PASS explicit repeat, private notes omitted, unchanged portal quantity, FDI and amount checked, 2 production tasks")
    owner.request("journal-accrual",dict(clinic=f["clinic"],revision=0,basis="handoff",confirmed=True))
    owner.request("journal-auto-intake",dict(clinic=f["clinic"],mode="delivery",confirmed=True,revision=0,accrual=1,partial=True))
    single=dict(data,items=[dict(catalog_id=repair,quantity=2)],basket_version=doctor.request("catalog",basket=repair+":2")["version"])
    pending=owner.request("order",id=doctor.request("new-order",single)["id"])
    assert pending["status"]=="new" and pending["intake_decision"]["outcome"]=="composition"
    single["items"][0]["work_content"]="Вернуть два крепления"
    resolved=owner.request("order",id=doctor.request("new-order",single)["id"])
    assert resolved["status"]=="accepted" and resolved["total"]==180000 and len(resolved["tasks"])==1
    owner.request("catalog-item",dict(id=kit,name="Комплект кап",unit="пара",sku="KIT",price="3200",journal_kind="kit"))
    assert "единица" in admin.request("journal-repeat-preview",id=oid)["items"][0]["reason"]
    assert card()["items"][0]["unit"]=="компл."
    print("PASS clinic opt-in: empty scope held, explicit content accepted, new unit blocks reuse of old count")
    return f


if __name__=="__main__":
    f=exercise()
    toggle(f["lab"],False)
