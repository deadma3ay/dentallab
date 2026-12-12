"""Batch print and final assembly cannot impersonate the recipient."""
import json
import uuid
from datetime import datetime, timedelta, timezone
from journal_shift import setup, toggle
from smoke import Client, owner_token
from supply_roles import sign_in


def seed(f):
    day=(datetime.now(timezone(timedelta(hours=5)))+timedelta(days=1)).date().isoformat()
    owner,admin,tech=[sign_in(f[k],f["password"]) for k in ("email","administrator","technician")]
    scope=dict(clinic=f["clinic"],doctor_id=f["doctors"][0],catalog_id=f["catalog"])
    def new(mode,partial):
        if partial!=owner.request("journal-quote",**scope)["allow_partial_handoff"]:
            owner.request("journal-policy",dict(clinic=f["clinic"],allow_partial_handoff=partial))
        quote=admin.request("journal-quote",**scope)
        return admin.request("journal-create",dict(scope,teeth=["11","12"],shade="A2",due_on=day,kind="single",
            source="digital",handover_mode=mode,branch=f["branch"],version=quote["version"]))["id"]
    def work(oid,limit):
        owner.request("production-source",dict(order_id=oid,reference="QA-BATCH"))
        for task in tech.request("production-queue",order=oid)[:limit]:
            payload=dict(order_id=oid,id=task["id"])
            tech.request("production-start",payload)
            tech.request("production-finish",payload)
            owner.request("production-quality",dict(order_id=oid,item_id=str(task["item_id"]),checked=True))
    orders=[new("self",False),new("delivery",True),new("self",True)]
    for oid,n in zip(orders,[2,1,1]): work(oid,n)
    f.update(orders=orders,day=day)
    return owner,admin,tech


def exercise(f):
    owner,admin,tech=seed(f)
    orders=f["orders"]
    a,b,c=orders
    batch=lambda: admin.request("journal-batch",orders=",".join(orders))
    card=lambda oid: owner.request("journal",id=oid)
    initial=batch()
    read=lambda key: [i["id"] for i in key["items"] if not i["block"]]
    all_a,part_b,part_c=map(read,initial["orders"])
    assert [len(x) for x in (all_a,part_b,part_c)]==[2,1,1],initial
    papers=admin.request("journal-batch",orders=",".join(orders),papers="1")["orders"]
    assert len(papers)==3 and all(len(o["paper"]["items"])==2 for o in papers)
    assert all(x not in json.dumps(papers) for x in ["unit_price","payment","balance","billing_rate"])
    assert all(not card(oid)["documents"] for oid in orders)
    tech.request("journal-batch",orders=a,expect=403)
    admin.request("journal-batch",orders=a+","+a,expect=422)
    other=Client()
    other.register("Отдельная лаборатория",owner_token(),f["password"])
    toggle(other.session()["lab_id"],True)
    try:
        other.request("journal-batch",orders=a,expect=404)
        selected=all_a+part_b+part_c
        when=dict(visit_date=initial["today"],window_from="10:00",window_to="15:00",contact="Регистратура")
        payload=dict(orders=orders,items=selected,version=initial["version"],windows={b:when})
        review="journal-batch-review"
        confirm="journal-batch-create"
        admin.request(review,dict(payload,items=selected[1:]),expect=422)
        admin.request(review,dict(payload,items=selected+[selected[0]]),expect=422)
        admin.request(review,dict(payload,items=selected+["9999999"]),expect=422)
        missing=next(i for i in initial["orders"][1]["items"] if i["block"])
        admin.request(review,dict(payload,items=selected+[missing["id"]]),expect=409)
        admin.request(review,dict(payload,windows={b:dict(when,window_to="09:00")}),expect=422)
        preview=admin.request(review,payload)
        assert [preview[k] for k in ("count","items","places")]==[3,4,4] and len(preview["excluded"])==2
        assert not owner.request("journal-packing")["rows"]
        submit=dict(payload,preview_hash=preview["preview_hash"],checked=True)
        admin.request(confirm,dict(submit,checked=False),expect=422)
        admin.request(confirm,dict(submit,windows={b:dict(when,window_to="16:00")}),expect=409)
        admin.request(confirm,dict(submit,items=selected[:-1]),expect=409)
        assert not owner.request("journal-packing")["rows"]
        key=str(uuid.uuid4())
        result=admin.request(confirm,submit,key=key)
        assert admin.request(confirm,submit,key=key)==result
        owner.request(confirm,submit,expect=409)
        assert len(owner.request("journal-packing")["rows"])==1
        other.request("journal-packing",id=result["id"],expect=404)
        tech.request("journal-packing",id=result["id"],expect=403)
        packed=lambda: owner.request("journal-packing",id=result["id"])["rows"]
        places=packed()
        assert len(places)==len(set(x["id"] for x in places))==4
        assert [x["state"] for x in places]==["pickup","pickup","delivery","pickup"]
        assert all(not row["handoffs"] and row["charged"] is None and not row["first_charged_on"] for row in map(card,orders))
        assert all(i["block"] for row in batch()["orders"] for i in row["items"])
        visit=admin.request("logistics-item",id=places[2]["request_id"])
        assert visit["status"]=="new" and [s["id"] for s in visit["shipments"]]==[places[2]["id"]]
        assert "Коронка" not in visit["shipments"][0]["contents"]
        print("Batch OK. Three work orders, six units, four places, two exceptions. No duplicate, custody event or charge.")
        today=initial["today"]
        hand=dict(id=a,item_ids=all_a,recipient="Получатель",handed_on=today)
        codes=[p["id"] for p in places[:2]]
        for wrong in [[],codes[:1],[codes[0],places[-1]["id"]],codes[:1]*2]:
            admin.request("journal-handoff",dict(hand,place_ids=wrong),expect=409)
        admin.request("journal-handoff",dict(hand,recipient="",place_ids=codes),expect=422)
        assert not card(a)["handoffs"]
        admin.request("journal-handoff",dict(hand,place_ids=codes[::-1]))
        assert card(a)["charged"]==900000 and all(p["state"]=="handed" for p in packed()[:2])
        unpack=dict(list=result["id"],place=places[-1]["id"],checked=True)
        for place in [places[0],places[2]]:
            admin.request("journal-unpack",dict(unpack,place=place["id"]),expect=409)
        admin.request("journal-unpack",unpack)
        admin.request("journal-unpack",unpack,expect=409)
        assert packed()[-1]["state"]=="removed" and read(batch()["orders"][-1])==part_c
        fresh=dict(orders=orders,items=part_c,windows={},version=batch()["version"])
        saved=admin.request(confirm,dict(fresh,preview_hash=admin.request(review,fresh)["preview_hash"],checked=True))
        replacement=admin.request("journal-packing",id=saved["id"])["rows"][0]
        assert replacement["id"]!=unpack["place"]
        admin.request("journal-handoff",dict(hand,id=c,item_ids=part_c,place_ids=[unpack["place"]]),expect=409)
        assert not card(c)["charged"]
        print("Pickup OK. Wrong, reused and stale labels rejected. Two checked places, 9000 RUB once. Repacking issued a fresh label.")
        driver=Client()
        driver.register("Тестовый курьер",owner.request("invite-courier",{})["token"],f["password"])
        courier=driver.session()["id"]
        request=places[2]["request_id"]
        owner.request("logistics-status",dict(id=request,status="scheduled",courier_id=courier))
        route=dict(date=today,courier=courier)
        plan=owner.request("courier-route",**route)
        owner.request("courier-publish",dict(route,points=[request],validator=plan["validator"]))
        driver.request("courier-action",dict(id=request,step="depart"),expect=409)
        contact=owner.request("logistics-item",id=request)["courier"]
        ids=[places[2]["id"]]
        owner.request("logistics-shipment-dispatch",dict(id=request,courier_id=courier,courier=contact,shipment_ids=ids))
        for step in ["depart","arrive"]: driver.request("courier-action",dict(id=request,step=step))
        assert packed()[2]["state"]=="courier" and not card(b)["charged"]
        deliver=dict(id=request,step="deliver",shipment_ids=ids)
        driver.request("courier-action",deliver,expect=422)
        key=str(uuid.uuid4())
        for _ in range(2): driver.request("courier-action",dict(deliver,recipient="Регистратор"),key=key)
        assert packed()[2]["state"]=="handed" and card(b)["charged"]==450000 and len(card(b)["handoffs"])==1
        print("Delivery OK. Exact package, route and pickup validated. No charge on arrival, 4500 once after confirmed receipt.")
    finally:
        toggle(other.session()["lab_id"],False)


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
