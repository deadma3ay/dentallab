"""One quote and draft for independent teeth, an intact bridge and a model."""
from datetime import datetime
import uuid
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from supply_roles import sign_in


def exercise(f):
    today=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    owner,admin,tech=[sign_in(f[k],f["password"]) for k in ("email","administrator","technician")]
    clinic=f["clinic"]
    first,second=f["doctors"]
    tag=uuid.uuid4().hex[:6]
    mat=owner.request("material",dict(name="QA блок "+tag,sku=tag,unit="г",minimum="0",target="0"))["id"]
    owner.request("stock-receipt",dict(material=mat,quantity="20",unit_cost="100",note="Проверка состава"))
    bridge=owner.request("catalog-item",dict(name="Мост лабораторный",sku="BR-"+tag,unit="зв.",price="4100",
        material="Цирконий",journal_kind="bridge",implant_required=True))["id"]
    model=owner.request("catalog-item",dict(name="Модель контрольная",sku="MD-"+tag,unit="шт.",price="1000",
        journal_kind="model"))["id"]
    worker=tech.session()["id"]
    for item,title,minutes,extra in [(bridge,"Фрезеровка",12,dict(material_id=mat,quantity="0.5")),(model,"Отливка",8,{})]:
        owner.request("production-template",dict(id=item,steps=[dict(name=title,technician_id=worker,minutes=minutes,**extra)]))
    scope=dict(clinic=clinic,doctor_id=first)
    if not owner.request("journal-quote",**scope,catalog_id=bridge)["allow_partial_handoff"]:
        owner.request("journal-policy",dict(clinic=clinic,allow_partial_handoff=True))
    owner.request("clinic-catalog-price",dict(clinic=clinic,item=bridge,price="4000"))
    for item,price in [(f["catalog"],"4200"),(bridge,"3900")]:
        revision=owner.request("journal-quote",clinic=clinic,doctor_id=second,catalog_id=item)["revision"]
        owner.request("journal-rate",dict(clinic=clinic,doctor_id=second,catalog_id=item,price=price,valid_from=today,revision=revision))
    ids=[f["catalog"],bridge,model]
    quotes=lambda d: admin.request("journal-quote",clinic=clinic,doctor_id=d,catalog_ids=",".join(ids))
    q=quotes(first)
    other=quotes(second)
    assert [q[i]["price"] for i in ids]==[450000,400000,100000]
    assert [other[i]["price"] for i in ids]==[420000,390000,100000]
    assert all(r["currency"]=="RUB" for r in q.values())
    instructions="Две отдельные\nПроверить маркировку"
    works=[
        dict(catalog_id=ids[0],teeth=["11","12"],kind="single",input_kinds=["digital","digital"],shade="A2",note=instructions),
        dict(catalog_id=bridge,teeth=["14","15","16"],kind="bridge",input_kinds=["both"],shade="B1",implant_system="QA 01",note="Целый мост"),
        dict(catalog_id=model,teeth=[],kind="model",input_kinds=["physical"],note="Только модель")]
    for work in works:
        work["version"]=q[work["catalog_id"]]["version"]
    plan=dict(mode="here",received_from="QA тест",shipment_count=2,shipment_contents=["Оттиск моста","Модель"],
              positions=[[],[],[0],[1]])
    create=dict(scope,branch=f["branch"],handover_mode="self",due_on=today,works=works,samples=plan)
    def invalid(index,expect=422,**values):
        rows=list(works)
        rows[index]=dict(rows[index],**values)
        admin.request("journal-create",dict(create,works=rows),expect=expect)
    invalid(0,teeth=["11","11"])
    invalid(0,teeth=["11","1"])
    invalid(0,teeth=["11","49"])
    invalid(1,teeth=["14","14","16"])
    invalid(1,implant_system="")
    invalid(1,teeth=["11","14","15"])
    invalid(1,kind="single")
    invalid(2,version=other[model]["version"],expect=409)
    invalid(0,input_kinds=["physical"])
    admin.request("journal-create",dict(create,works=works+[{}]),expect=422)
    owner.request("clinic-catalog-price",dict(clinic=clinic,item=model,price="0"))
    admin.request("journal-create",create,expect=409)
    free=quotes(first)[model]
    assert free["reason"] and free["price"]==0
    invalid(2,version=free["version"],expect=409)
    owner.request("clinic-catalog-price",dict(clinic=clinic,item=model,contract_revision=1,remove=True))
    # Returning to the original amount must not revive the initial quote.
    admin.request("journal-create",create,expect=409)
    restored=quotes(first)[model]
    assert restored["price"]==q[model]["price"] and restored["version"]!=q[model]["version"]
    works[2]["version"]=restored["version"]
    saved=[dict(item=dict(id=w["catalog_id"]),key=str(uuid.uuid4()),kind=w["kind"],teeth=w["teeth"],
                note=w["note"],implant_system=w.get("implant_system","")) for w in works]
    unfinished=dict(clinic=clinic,works=[dict(saved[0],fdi_entry="11, 1"),*saved[1:]])
    edit=admin.request("journal-draft-save",dict(body=unfinished))
    admin.request("journal-create",dict(create,draft_revision=edit["revision"]),expect=409)
    private=admin.request("journal-draft")
    assert private["revision"]==edit["revision"]
    assert private["body"]["works"][0]["fdi_entry"]=="11, 1"
    assert private["body"]["works"][0]["teeth"]==["11","12"]
    assert not owner.request("journal-draft")["body"]
    print("FDI draft OK. Duplicate, incomplete, out-of-range and stale acceptance refused. Previous selection retained.")
    draft=admin.request("journal-draft-save",dict(body=dict(clinic=clinic,works=saved),revision=edit["revision"]))
    read=admin.request("journal-draft")["body"]["works"]
    assert [w["item"]["id"] for w in read]==ids and read[1]["implant_system"]=="QA 01"
    create["draft_revision"]=draft["revision"]
    key=str(uuid.uuid4())
    created=admin.request("journal-create",create,key=key)
    assert admin.request("journal-create",create,key=key)==created
    order=created["id"]
    card=lambda: owner.request("journal",id=order)
    state=card()
    items=state["items"]
    assert state["total"]==created["total"]==2200000 and len(items)==4
    assert [i["work_number"] for i in items]==[1,1,2,3]
    assert [i["teeth"] for i in items]==["11","12","14 15 16",""]
    assert [i["quantity"] for i in items]==[1,1,3,1]
    assert items[2]["unit"]=="зв."
    assert [i["technical_note"] for i in items]==[instructions,instructions,"Целый мост","Только модель"]
    assert [i["price_source"] for i in items]==["catalog","catalog","contract","catalog"]
    assert items[2]["material"]=="Цирконий" and items[2]["implant_system"]=="QA 01"
    assert len(state["samples"])==2 and items[2]["sample_ids"]!=items[3]["sample_ids"]
    work=owner.request("document-preview",id=order,kind="work_order")["snapshot"]
    assert work["source"]=="mixed" and work["items"][2]["implant_system"]=="QA 01"
    tasks=lambda: tech.request("production-queue",order=order)
    assert [t["planned_minutes"] for t in tasks()]==[10,10,36,8]
    assert [t["technical_note"] for t in tasks()[:2]]==[instructions]*2
    assert [i["technical_note"] for i in work["items"][:2]]==[instructions]*2
    print("PASS multiline note in both crown tasks, journal card and work order preview.")
    assert tasks()[2]["implant_system"]=="QA 01" and tasks()[2]["required_quantity"]==1500
    owner.request("production-source",dict(order_id=order,reference="SCAN-TEST"))
    assert [t["source_ready"] for t in tasks()]==[True,True,False,False]
    admin.request("journal-sample-review",dict(id=order,shipment_id=items[2]["sample_ids"],decision="approved",checked=True))
    assert [t["source_ready"] for t in tasks()]==[True,True,True,False]
    task=tasks()[2]
    assert task["reserved_quantity"]==1500
    ref=dict(id=task["id"],order_id=order)
    tech.request("production-start",ref)
    tech.request("production-finish",dict(ref,quantity="1.5"))
    owner.request("production-quality",dict(order_id=order,item_id=items[2]["id"],checked=True))
    receipt=dict(id=order,item_ids=[items[2]["id"]],recipient="Представитель",handed_on=today)
    admin.request("journal-handoff",receipt)
    admin.request("journal-handoff",receipt,expect=409)
    assert card()["balance"]==1200000
    act=admin.request("document-preview",id=order,kind="act",handoff_id=card()["handoffs"][0]["id"])
    assert act["total"]==1200000 and len(act["snapshot"]["items"])==1 and act["snapshot"]["items"][0]["unit"]=="зв."
    print("OK 3 works, 4 units, 6 priced pieces · tariffs, notes, rejection, draft, 4 tasks, 1.5 g, separate inputs, intact bridge 12000/22000")
    check_repeat(f,admin,owner,tech,order)


def check_repeat(f,admin,owner,tech,order):
    clinic=f["clinic"]
    first,second=f["doctors"]
    tech.request("journal-suggestions",expect=403)
    tech.request("journal-repeat",dict(id=order),expect=403)
    card=owner.request("journal",id=order)
    items=card["items"]
    suggestions=admin.request("journal-suggestions")
    assert any(r["id"]==first for r in suggestions["doctors"])
    assert any(r["id"]==f["catalog"] for r in suggestions["works"])
    matches=admin.request("journal-suggestions",q="ким")
    assert [r["id"] for r in matches["doctors"]]==[second]
    price=admin.request("catalog",clinic=clinic,doctor_id=second,q="ZR-CROWN")["rows"][0]
    assert price["pricing_source"]=="doctor" and price["price"]==420000
    before=admin.request("journal")["count"]
    data=dict(id=order,item_ids=[items[i]["id"] for i in [2,0]])
    admin.request("journal-repeat",dict(data,item_ids=["99999999"]),expect=409)
    admin.request("journal-repeat",dict(data,item_ids=data["item_ids"]*2),expect=422)
    key=str(uuid.uuid4())
    draft=admin.request("journal-repeat",data,key=key)
    assert admin.request("journal-repeat",data,key=key)==draft
    admin.request("journal-repeat",data,expect=409)
    saved=admin.request("journal-draft")["body"]
    assert not saved.get("plan") and not set(saved)&{"case_code","due","mode","pickup","payments","files"}
    assert [r["teeth"] for r in saved["works"]]==[["11"],["14","15","16"]]
    assert saved["works"][1]["implant_system"]=="QA 01"
    assert all(not set(r)&{"price","version","note","technical_note","paid","sample_ids","source_snapshot"} for r in saved["works"])
    assert admin.request("journal")["count"]==before
    assert not owner.request("journal-draft")["body"]
    admin.request("journal-draft-clear",dict(revision=draft["revision"]))
    print("OK specific units only, intact bridge, no notes, files, payments or sources, isolated draft, recent jobs and doctor prices")


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
