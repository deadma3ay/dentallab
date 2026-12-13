"""One pickup, three marked boxes and two cases. Only in a private v3 cluster."""
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime
import os
import uuid
from zoneinfo import ZoneInfo
from journal_shift import setup
from smoke import Client, ORIGIN
from supply_roles import sign_in


READ="journal-sample-distribution"
WRITE="journal-sample-distribute"


def fixture():
    assert ORIGIN=="https://dental.invalid" and os.environ["PGHOST"].startswith("/tmp/dental-check-")
    f=setup()
    owner,admin,tech=[sign_in(f[k],f["password"]) for k in ("email","administrator","technician")]
    doctor=Client()
    token=owner.request("invite",dict(id=f["clinic"],clinic_doctor_id=f["doctors"][0]))["token"]
    doctor.register("Врач",token,f["password"])
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    def create(teeth,inputs,index=0,branch=None):
        scope=dict(clinic=f["clinic"],catalog_id=f["catalog"],doctor_id=f["doctors"][index])
        return admin.request("journal-create",dict(scope,branch=branch or f["branch"],teeth=teeth,
            shade="A2",due_on=day,kind="single",input_kinds=inputs,handover_mode="self",
            version=admin.request("journal-quote",**scope)["version"],samples=dict(mode="pending")))["id"]
    a=create(["11","12","13"],["physical","physical","digital"])
    b=create(["21"],["physical"])
    c=create(["31"],["physical"],1)
    branch=owner.request("clinic-branch",dict(clinic=f["clinic"],name="Второй",address="Тестовая, 1"))["id"]
    d=create(["41"],["physical"],branch=branch)
    plan=dict(kind="pickup",branch=f["branch"],visit_date=day,contact="Приёмная",
        window_from="14:00",window_to="16:00",shipment_count=3,
        shipment_contents=["Слепок для 11","Модель для 21","Слепок для 12"])
    pickup=doctor.request("logistics-new",plan)["id"]
    return dict(owner=owner,admin=admin,tech=tech,doctor=doctor),dict(pickup=pickup,a=a,b=b,c=c,d=d)


def exercise():
    users,f=fixture()
    owner,admin,tech,doctor=(users[k] for k in ("owner","admin","tech","doctor"))
    pickup=f["pickup"]
    def read(who=admin,**kw):
        return who.request(READ,pickup=pickup,**kw)
    visit=lambda:admin.request("logistics-item",id=pickup)
    card=lambda order:admin.request("journal",id=order)
    queue=lambda order:[t["source_ready"] for t in tech.request("production-queue",order=order)]
    def draft(user=admin):
        state=read(user)
        a,b=state["orders"]
        x,y,z=state["places"]
        def link(box,order,i):
            return dict(shipment_id=box["id"],order_id=order["id"],order_version=order["version"],
                        item_ids=[order["items"][i]["id"]])
        return dict(pickup=pickup,version=state["version"],links=[link(x,a,0),link(y,b,0),link(z,a,1)])
    state=read()
    a,b=state["orders"]
    assert [a["id"],b["id"]]==[f["a"],f["b"]] and len(a["items"])==2 and len(b["items"])==1
    assert [x["teeth"] for x in a["items"]]==["11","12"] and "price" not in str(a)
    assert read(q="№ 2")["orders"]==[b] and read(q=b["case_code"])["orders"]==[b]
    assert not read(q="Ким")["orders"] and len(read(q="смир")["orders"])==2
    assert len(state["places"])==3 and not state["more"]
    for user in tech,doctor:
        user.request(READ,pickup=pickup,expect=403)
        user.request(WRITE,draft(),expect=403)
    assert "linked_samples" not in doctor.request("logistics-item",id=pickup)
    cmd=draft()
    x,y,z=cmd["links"]
    for bad,status in [
        ([x,y],422),([x,z,y,y],409),([x,z,dict(y,order_id=f["c"])],409),
        ([x,z,dict(y,order_id=f["d"])],409),([x,z,dict(y,order_version="old")],409),
        ([x,z,dict(y,item_ids=x["item_ids"])],422),([x,z,dict(y,item_ids=[])],422),
        ([x,y,dict(z,item_ids=[card(f["a"])["items"][2]["id"]])],422),
        ([x,z,dict(y,shipment_id=str(uuid.uuid4()))],409)]:
        admin.request(WRITE,dict(cmd,links=bad),expect=status)
    assert not visit()["linked_samples"] and read()==state
    owner.request("logistics-status",dict(id=pickup,status="scheduled",courier="Тестовый курьер"))
    admin.request(WRITE,cmd,expect=409)
    owner.request("logistics-status",dict(id=pickup,status="on_way"))
    boxes=[p["id"] for p in state["places"]]
    owner.request("logistics-status",dict(id=pickup,status="picked_up",shipment_ids=boxes))
    assert not visit()["linked_samples"]
    print("PASS wrong branch, doctor, digital item, reused or missing box, stale order, changed custody, role separation and rollback")
    def submit(client):
        payload=draft(client)
        return client,payload,str(uuid.uuid4())
    proposals=[submit(admin),submit(owner)]
    def compete(job):
        client,body,key=job
        try:
            return client.request(WRITE,body,key=key)
        except AssertionError as error:
            assert error.args[0][2]==409,error
            return None
    with ThreadPoolExecutor(2) as pool:
        results=list(pool.map(compete,proposals))
    assert results.count(None)==1
    winner=1-results.index(None)
    winner_result=results[winner]
    assert compete(proposals[winner])==winner_result and winner_result["remaining"]==0
    admin.request(WRITE,cmd,expect=409)
    assert not read()["places"] and not read()["orders"]
    linked=visit()["linked_samples"]
    assert [(s["place"],s["number"]) for s in linked]==[(1,1),(2,2),(3,1)]
    assert all(teeth in s["units"] for s,teeth in zip(linked,["11","21","12"]))
    assert all(card(f[o])["unassigned_samples"] for o in ("c","d"))
    assert queue(f["a"])==[False]*3 and queue(f["b"])==[False]
    for n,label,flags in [(0,"a",[True,False,False]),(1,"b",[True]),(2,"a",[True,True,False])]:
        data=dict(id=f[label],shipment_id=boxes[n])
        admin.request("journal-sample-accept",data)
        assert not queue(f[label])[int(n==2)]
        admin.request("journal-sample-review",dict(data,checked=True,decision="approved"))
        assert queue(f[label])==flags
    assert visit()["status"]=="completed"
    for oid in [f["a"],f["b"]]:
        assert "charged" not in card(oid) and not owner.request("journal",id=oid)["charged"]
    print("PASS two simultaneous decisions, one allocation, idempotent retry, three separate receipts and reviews, digital task still blocked, no charge")
    # Another trip before collection. A single shared
    # box belongs to two items. Leave the other box for a different case.
    origin=owner.request("journal",id=f["a"])
    item=origin["items"][0]
    scope=dict(clinic=origin["clinic_id"],catalog_id=item["catalog_item_id"],doctor_id=origin["doctor_id"])
    def pending(teeth):
        return admin.request("journal-create",dict(scope,branch=origin["branch_id"],teeth=teeth,
            shade="A2",due_on=origin["due_on"],kind="single",source="physical",handover_mode="self",
            version=admin.request("journal-quote",**scope)["version"],samples=dict(mode="pending")))["id"]
    first=pending(["14","15"])
    second=pending(["16"])
    pickup=doctor.request("logistics-new",dict(kind="pickup",branch=origin["branch_id"],visit_date=origin["due_on"],
        contact="Приёмная",window_from="15:00",window_to="16:00",shipment_count=2))["id"]
    initial=read()
    common=initial["places"][0]["id"]
    for oid,remainder in [(first,1),(second,0)]:
        current=read()
        case=next(x for x in current["orders"] if x["id"]==oid)
        link=dict(shipment_id=current["places"][0]["id"],order_id=oid,
            order_version=case["version"],item_ids=[i["id"] for i in case["items"]])
        payload=dict(pickup=pickup,version=current["version"],links=[link])
        if oid==second:
            admin.request(WRITE,dict(payload,version=initial["version"]),expect=409)
        assert admin.request(WRITE,payload)["remaining"]==remainder
    assert [i["sample_ids"] for i in card(first)["items"]]==[common,common]
    assert len(visit()["linked_samples"])==2 and len(card(second)["samples"])==1
    print("PASS shared model, partial distribution, fresh remainder, prior snapshot rejected")


if __name__=="__main__":
    exercise()
