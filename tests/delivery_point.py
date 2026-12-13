"""One origin for samples, a separately agreed place to hand over the result."""
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo
import uuid
from journal_shift import setup, toggle
from supply_roles import sign_in
from smoke import Client
from portal_intake import send


def fixture():
    f=setup()
    owner=sign_in(f["email"],f["password"])
    f["due"]=(datetime.now(ZoneInfo("Asia/Yekaterinburg")).date()+timedelta(days=2)).isoformat()
    f["other"]=owner.request("clinic-branch",dict(clinic=f["clinic"],name="Северный",address="Тестовая, 2",
        contact="Стойка 2",opens_at="09:00",closes_at="17:00"))["id"]
    return f


def exercise():
    f=fixture()
    owner,admin,tech=[sign_in(f[k],f["password"]) for k in ("email","administrator","technician")]
    day=f["due"]
    origin,other=f["branch"],f["other"]
    branch=dict(kind="branch",id=other,revision=1,confirmed=True)
    custom=dict(kind="custom",address="Тестовая, 7",contact="Регистратор",confirmed=True)
    original=owner.request("clinic-branch",dict(clinic=f["clinic"],id=origin,revision=1,name="Центральный",
        address="Тестовая, 1",opens_at="09:00",closes_at="17:00"))
    owner.request("journal-calendar-save",dict(enabled=True,qc=5,revision=0,closures=[],
        weekly=[dict(tech="",start="09:00",end="17:00",days=list(range(1,8)))],
        roads=[dict(branch=origin,revision=original["revision"],inbound=60,outbound=30),
               dict(branch=other,revision=1,inbound=10,outbound=45)]))
    draft=dict(clinic=f["clinic"],branch=origin,handover_mode="delivery",sample_mode="collect",visit_date=day,
        window_to="11:00",works=[dict(catalog_id=f["catalog"],kind="single",quantity=1,input_kinds=["physical"])])
    forecast=lambda to: admin.request("journal-forecast",dict(draft,delivery_to=to))
    a=forecast(branch)
    assert a["inputs_at"]==day+"T12:00" and a["ready_at"]==day+"T12:15" and a["delivery_at"]==day+"T13:00",a
    b=forecast(custom)
    assert b["ready_at"]==a["ready_at"] and "delivery_at" not in b and "разового" in b["reason"]
    print("Forecast OK. Origin +60, work and QC +15, destination +45. No invented custom driving time.")
    owner.request("journal-policy",dict(clinic=f["clinic"],allow_partial_handoff=True))
    scope=dict(clinic=f["clinic"],doctor_id=f["doctors"][0],catalog_id=f["catalog"])
    quote=admin.request("journal-quote",**scope)
    create=dict(scope,branch=origin,teeth=["11"],shade="A2",due_on=day,kind="single",source="digital",
        handover_mode="delivery",version=quote["version"],delivery_to=branch)
    other_clinic=owner.request("clinic",dict(name="Соседняя клиника"))["id"]
    foreign=owner.request("clinic-branch",dict(clinic=other_clinic,name="Северный",address="Тестовая, 3"))["id"]
    for to,status in [(dict(branch,confirmed=False),422),(dict(branch,revision=0),409),(dict(branch,id=origin),422),
                      (dict(branch,id=foreign),404),(dict(custom,id=other),422),(dict(custom,address=""),422),
                      (dict(custom,contact=" "),422),(dict(custom,confirmed=1),422)]:
        admin.request("journal-create",dict(create,delivery_to=to),expect=status)
    admin.request("journal-create",dict(create,handover_mode="self"),expect=422)
    print("Foreign clinic, stale revision, same branch, unconfirmed, empty contact/address and self pickup rejected.")
    card=lambda oid: owner.request("journal",id=oid)
    visit=lambda rid: owner.request("logistics-item",id=rid)
    when=dict(visit_date=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat(),
              window_from="10:00",window_to="15:00",contact="Стойка")
    pickup=dict(when,mode="collect",shipment_count=1)
    first=admin.request("journal-create",dict(create,source="physical",samples=pickup))["id"]
    sample=card(first)["samples"][0]
    rid,box=sample["request_id"],sample["id"]
    assert visit(rid)["branch"]["id"]==origin and visit(rid)["address"]=="Тестовая, 1"
    owner.request("logistics-status",dict(id=rid,status="scheduled",courier="Тестовый курьер"))
    owner.request("logistics-status",dict(id=rid,status="on_way"))
    owner.request("logistics-status",dict(id=rid,status="picked_up",shipment_ids=[box]))
    admin.request("journal-sample-accept",dict(id=first,shipment_id=box))
    admin.request("journal-sample-review",dict(id=first,shipment_id=box,decision="approved",checked=True))
    second=admin.request("journal-create",dict(create,delivery_to=custom))["id"]
    owner.request("production-source",dict(order_id=second,reference="QA-DEST"))
    for oid,address in [(first,"Тестовая, 2"),(second,custom["address"])]:
        task,=tech.request("production-queue",order=oid)
        data=dict(order_id=oid,id=task["id"])
        tech.request("production-start",data)
        tech.request("production-finish",data)
        owner.request("production-quality",dict(order_id=oid,item_id=str(task["item_id"]),checked=True))
        order=owner.request("order",id=oid)
        assert order["branch"]["id"]==origin and "result_destination" not in order
        assert order["result_point"]["address"]==address==order["delivery_draft"]["address"]
        assert card(oid)["delivery_point"]==order["result_point"] and card(oid)["alternate_delivery"]
    print("Physical collection at original branch. Physical and digital QC created correct outbound drafts.")
    batch=admin.request("journal-batch",orders=first+","+second)
    x,y=batch["orders"]
    assert x["address"]=="Тестовая, 2" and not x["custom_point"] and y["custom_point"] and y["address"]==custom["address"]
    payload=dict(orders=[first,second],items=[o["items"][0]["id"] for o in (x,y)],version=batch["version"],
        windows={first:dict(when,contact=x["contact"]),second:when})
    admin.request("journal-batch-review",payload,expect=409)
    payload["windows"][second]=dict(when,contact=custom["contact"])
    admin.request("journal-batch-review",payload)
    direct=dict(when,kind="delivery",order_id=second,item_ids=[y["items"][0]["id"]],
                contact=custom["contact"],address=custom["address"])
    for patch in [dict(branch=origin),dict(address="Тестовая, 1"),dict(contact="Подмена")]:
        admin.request("logistics-new",dict(direct,**patch),expect=409)
    custom_visit=admin.request("logistics-new",direct)["id"]
    item=visit(custom_visit)
    assert item["branch"] is None and item["address"]==custom["address"] and item["contact"]==custom["contact"]
    f.update(delivery_point_order=second,delivery_point_visit=custom_visit)
    batch=admin.request("journal-batch",orders=first)
    payload=dict(orders=[first],items=[x["items"][0]["id"]],version=batch["version"],windows={first:payload["windows"][first]})
    review=admin.request("journal-batch-review",payload)
    packed=admin.request("journal-batch-create",dict(payload,preview_hash=review["preview_hash"],checked=True))
    place,=owner.request("journal-packing",id=packed["id"])["rows"]
    request=place["request_id"]
    assert visit(request)["branch"]["id"]==other and visit(request)["address"]=="Тестовая, 2"
    driver=Client()
    driver.register("Тестовый курьер",owner.request("invite-courier",{})["token"],f["password"])
    courier=driver.session()["id"]
    owner.request("logistics-status",dict(id=request,status="scheduled",courier_id=courier))
    route=dict(date=when["visit_date"],courier=courier)
    plan=owner.request("courier-route",**route)
    owner.request("courier-publish",dict(route,points=[request],validator=plan["validator"]))
    ids=[place["id"]]
    owner.request("logistics-shipment-dispatch",dict(id=request,courier_id=courier,courier=visit(request)["courier"],shipment_ids=ids))
    for step in ["depart","arrive"]: driver.request("courier-action",dict(id=request,step=step))
    assert not card(first)["charged"]
    key=str(uuid.uuid4())
    for _ in range(2):
        driver.request("courier-action",dict(id=request,step="deliver",shipment_ids=ids,recipient="Регистратор"),key=key)
    assert card(first)["charged"]==450000 and len(card(first)["handoffs"])==1
    assert all(not row["previous_mode"] for row in admin.request("clinic-branches",clinic=f["clinic"],suggest_handover=1))
    print("Custom address and contact locked. Alternative branch packed, published, received and charged 4500 once. No reuse.")
    doctor=Client()
    doctor.register("Врач",owner.request("invite",dict(id=f["clinic"],clinic_doctor_id=f["doctors"][0]))["token"],f["password"])
    oid=send(f,doctor,[dict(catalog_id=f["catalog"],teeth="14",quantity=1,shade="A2")])
    info=card(oid)["intake"]
    assert not info["requires_handover"]
    admin.request("status",dict(id=oid,status="accepted",handover_mode="delivery",intake_version=info["version"],delivery_to=custom),expect=409)
    owner.request("journal-accrual",dict(clinic=f["clinic"],revision=0,basis="handoff",confirmed=True))
    info=card(oid)["intake"]
    assert info["requires_handover"]
    admin.request("status",dict(id=oid,status="accepted",handover_mode="delivery",intake_version=info["version"],delivery_to=custom))
    assert card(oid)["delivery_point"]["address"]==custom["address"]
    print("Doctor portal intake OK. Separate destination confirmed by lab.")
    return f


if __name__=="__main__":
    f=exercise()
    toggle(f["lab"],False)
