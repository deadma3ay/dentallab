"""L6 server checks on disposable lab records, including failure after an attempted move."""
import hashlib
import json
import urllib.error
import urllib.parse
import uuid
from datetime import datetime
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from smoke import Client, ORIGIN
from supply_roles import sign_in


def exercise(f):
    owner,admin,tech=[sign_in(f[k],f["password"]) for k in ("email","administrator","technician")]
    assert owner.session()["lab_id"]==f["lab"] and owner.session()["journal"]
    def create_driver(name):
        client=Client()
        client.register(name,owner.request("invite-courier",{})["token"],f["password"])
        return client
    driver=create_driver("Курьер")
    other=create_driver("Другой курьер")
    courier=driver.session()["id"]
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    query=dict(clinic=f["clinic"],doctor_id=f["doctors"][0],catalog_id=f["catalog"])
    order=admin.request("journal-create",dict(query,version=owner.request("journal-quote",**query)["version"],
        branch=f["branch"],kind="single",teeth=["11"],shade="A2",due_on=day,handover_mode="delivery",source="digital"))["id"]
    card=lambda:owner.request("journal",id=order)
    owner.request("production-source",dict(order_id=order,reference="Скан"))
    task,=tech.request("production-queue",order=order)
    tech.request("production-finish",dict(id=task["id"],order_id=order,minutes=7))
    owner.request("production-quality",dict(order_id=order,checked=True))
    item,=card()["items"]
    visit=admin.request("logistics-new",dict(kind="delivery",order_id=order,item_ids=[item["id"]],visit_date=day,
        branch=f["branch"],contact="Стойка",window_from="08:00",window_to="20:00"))["id"]
    owner.request("logistics-status",dict(id=visit,status="scheduled",courier_id=courier))
    scope=dict(courier=courier,date=day)
    owner.request("courier-publish",dict(scope,validator=owner.request("courier-route",**scope)["validator"],points=[visit]))
    state=lambda:owner.request("logistics-item",id=visit)
    box,=state()["shipments"]
    owner.request("logistics-shipment-dispatch",dict(id=visit,courier_id=courier,courier=state()["courier"],shipment_ids=[box["id"]]))
    for step in ("depart","arrive"):
        driver.request("courier-action",dict(id=visit,step=step))
    plan=driver.request("courier-route",date=day)
    now=plan["synced_at"]
    offline=dict(date=day,revision=plan["published"]["revision"],synced_at=now,marked_at=now)
    payload=dict(id=visit,step="deliver",offline=offline,shipment_ids=[box["id"]],recipient="Врач")
    marks=lambda: [row for row in owner.request("courier-reviews") if row["visit_id"]==visit]
    def receipt(client,key,data,expect=200):
        digest=hashlib.sha256(("courier-action\n"+json.dumps(data)).encode()).hexdigest()
        url=ORIGIN+"/api.php?"+urllib.parse.urlencode(dict(action="courier-receipt",key=key,digest=digest))
        try:
            res=client.http.open(url,timeout=12)
        except urllib.error.HTTPError as error:
            res=error
        with res:
            assert res.status==expect,(res.status,expect)
            return json.loads(res.read()).get("state")
    old=now-13*60*60*1000
    expired=dict(payload,offline=dict(offline,marked_at=old,synced_at=old))
    key=str(uuid.uuid4())
    other.request("courier-action",payload,expect=404)
    admin.request("courier-reviews",expect=403)
    assert not marks() and receipt(driver,key,expired)=="missing"
    for _ in range(2):
        assert driver.request("courier-action",expired,key=key)["review"]
    assert receipt(driver,key,expired)=="review" and receipt(other,key,expired)=="missing"
    receipt(driver,key,payload,409)
    driver.request("courier-action",payload,key=key,expect=409)
    assert len(marks())==1 and "12 часов" in marks()[0]["conflict"]
    before=state()
    assert before["shipments"][0]["state"]=="courier" and not card()["charged"]
    # Recipient is checked after moving the shipment. Both changes must roll back together.
    refused=driver.request("courier-action",dict(payload,recipient=""))
    assert refused["review"] and len(marks())==2
    assert state()["shipment_events"]==before["shipment_events"] and not card()["handoffs"]
    assert state()["shipments"][0]["state"]=="courier" and not card()["charged"]
    print("Expired mark and missing recipient: two reviews, no transfer or charge. Foreign key lookup isolated.")
    key=str(uuid.uuid4())
    first=driver.request("courier-action",payload,key=key)
    assert first["status"]=="completed" and receipt(driver,key,payload)=="received"
    assert driver.request("courier-action",payload,key=key)==first
    assert card()["charged"]==450000 and len(card()["handoffs"])==1
    assert driver.request("courier-action",payload)["review"] and len(marks())==3
    for row in marks():
        resolution=dict(request_key=row["request_key"],courier_id=courier,resolution="Тест сверки")
        driver.request("courier-review-close",resolution,expect=403)
        owner.request("courier-review-close",resolution)
    assert not marks() and card()["charged"]==450000 and len(card()["handoffs"])==1
    log=state()["courier_handoffs"]
    assert len(log)==4 and sum(bool(r["closed_at"]) for r in log)==3
    accepted,=[r for r in log if not r["disputed"]]
    assert accepted["recipient"]=="Врач" and accepted["packages"]==[box["id"]] and accepted["marked_at"] and accepted["received_at"]
    assert admin.request("logistics-item",id=visit)["courier_handoffs"]==log
    print("Same-key replay, new-key conflict, owner-only resolution. One delivery and one 4500 RUB charge.")


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
