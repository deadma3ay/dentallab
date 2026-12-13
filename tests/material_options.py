"""Approved alternatives are frozen on each production line. Disposable labs only."""
from datetime import datetime
import uuid
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from supply_roles import sign_in
from production_lots import receive


def exercise(f, other):
    owner, tech, admin = [sign_in(f[k], f["password"]) for k in ("email","technician","administrator")]
    outsider = sign_in(other["email"],other["password"])
    tag = uuid.uuid4().hex[:6]

    def material(sku, unit="г", client=owner):
        return client.request("material",dict(name="Тест "+sku, sku=sku+"-"+tag, unit=unit))["id"]

    a, b, c, d, x = [material(s) for s in "ABCDX"]
    foreign, ml = material("B",client=outsider), material("Liquid","мл")
    owner.request("stock-expiry-policy",dict(material=b,block_expired=True))
    receive(owner,a,"Original","1","5")
    receive(owner,b,"Valid","2","20")
    receive(owner,b,"Hold","4","15")
    receive(owner,b,"Expired","3","10","2021-01-01")
    receive(owner,d,"Limited","0.25","10")
    stock = lambda m: owner.request("material",id=m)
    hold = next(l["id"] for l in stock(b)["lots"] if l["label"]=="Hold")
    owner.request("stock-lot-quarantine",dict(material=b,lot_id=hold,quarantined=True,revision=0,reason="QA"))
    catalog = owner.request("catalog-item",dict(name="Модель "+tag,sku="M-"+tag,unit="шт.",price="4500"))["id"]
    step = dict(name="Обработка",technician_id=tech.session()["id"],minutes=8,material_id=a,quantity="2",
                replacement_ids=[b],extra_materials=[dict(material_id=c,quantity="0.5",replacement_ids=[d])])
    save = "production-template"
    plan = dict(id=catalog,steps=[step],production_revision=owner.request("catalog",id=catalog)["production_revision"])
    for ids in ([a],[b,b],[ml],[foreign],False):
        owner.request(save,dict(plan,steps=[dict(step,replacement_ids=ids)]),expect=422)
    owner.request(save,dict(plan,steps=[dict(step,extra_materials=[dict(step["extra_materials"][0],replacement_ids=[ml])])]),expect=422)
    version = owner.request(save,plan)["production_revision"]
    owner.request(save,dict(id=catalog,steps=[]),expect=409)
    saved = owner.request("catalog",id=catalog)["production_template"][0]
    assert saved["replacement_ids"]==[b] and saved["extra_materials"][0]["replacement_ids"]==[d]
    scope = dict(clinic=f["clinic"],catalog_id=catalog,doctor_id=f["doctors"][0])
    def create(tooth):
        quote = owner.request("journal-quote",**scope)
        req = dict(scope,version=quote["version"],kind="single",branch=f["branch"],shade="A2",teeth=[tooth],
                   due_on=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat(),handover_mode="self",input_kinds=["digital"])
        return admin.request("journal-create",req)["id"]
    first = create("11")
    owner.request(save,dict(plan,production_revision=version,steps=[dict(step,replacement_ids=[])]))
    waiting = create("12")
    order = lambda oid=first: owner.request("order",id=oid)
    task = lambda oid=first: order(oid)["tasks"][0]
    row = task()
    card = owner.request("journal",id=first)
    assert card["active"] and card["shortage"] and not card["paused"]
    assert owner.request("production-queue",order=first)[0]["material_options"]==row["material_options"]
    assert row["reserved_quantity"]==1000 and task(waiting)["reserved_quantity"]==0
    assert [(m["id"],m["available"]) for m in row["material_options"]]==[(a,0),(b,2000)]
    assert [m["id"] for m in task(waiting)["material_options"]]==[a]
    assert [m["id"] for m in row["extra_materials"][0]["material_options"]]==[c,d]
    assert "material_options" not in str(tech.request("production-queue",order=first))
    change = "production-material-change"
    payload = dict(order_id=first,id=row["id"],previous_material_id=a,material_id=b,material_revision=0,
                   quantity="2",reason="Утверждено по шаблону",expected_reserve=2000)
    for client in (tech,admin):
        client.request(change,payload,expect=403)
    owner.request(change,dict(payload,material_id=""),expect=422)
    owner.request(change,dict(payload,previous_material_id=c,material_id=""),expect=409)
    for mid in (x,d):
        owner.request(change,dict(payload,material_id=mid),expect=409)
    owner.request(change,dict(payload,id=task(waiting)["id"],order_id=waiting),expect=409)
    owner.request(change,dict(payload,reason=""),expect=422)
    print("PASS per-line rules, other lab, units, frozen choices, roles, expiry and quarantine")
    extra = dict(payload,material_id=d,previous_material_id=c,quantity="0.5",expected_reserve=500)
    owner.request(change,extra,expect=409)
    assert task()["extra_materials"][0]["material_id"]==c and stock(d)["reserved"]==0
    assert not order()["material_change_history"]
    owner.request(change,dict(extra,expected_reserve=250),expect=409)
    # A shortage observed at the last moment also rolls back the release to a waiting task.
    owner.request(change,dict(payload,quantity="2.1",expected_reserve=2100),expect=409)
    assert task()["reserved_quantity"]==1000 and task(waiting)["reserved_quantity"]==0 and stock(b)["reserved"]==0
    key = str(uuid.uuid4())
    result = owner.request(change,payload,key=key)
    assert result==owner.request(change,payload,key=key)
    owner.request(change,payload,expect=409)
    assert task()["reserved_quantity"]==2000 and task(waiting)["reserved_quantity"]==1000
    assert task()["material_options"][0]["id"]==a
    event = order()["material_change_history"][0]
    assert event["after_change"]["approved_replacement"] and event["before_change"]["reserved"]==1000
    assert event["after_change"]["id"]==b and event["after_change"]["reserved"]==2000
    owner.request(change,dict(extra,material_revision=1,expected_reserve=250,accept_shortage=True))
    assert task()["extra_materials"][0]["reserved_quantity"]==250
    assert owner.request("journal",id=first)["shortage"]
    owner.request("production-source",dict(order_id=first,reference="QA"))
    args=dict(id=row["id"],order_id=first,material_revision=2)
    tech.request("production-start",args,expect=409)
    receive(owner,d,"Rest","0.25","10")
    updated = task()["extra_materials"][0]
    assert not owner.request("journal",id=first)["shortage"]
    assert updated["reserved_quantity"]==500 and len(updated["available_lots"])==2
    usage=[dict(lot_id=lot["id"],quantity="0.25") for lot in updated["available_lots"]]
    tech.request("production-finish",dict(args,quantity="2",minutes=8,extra_materials=[dict(material_id=d,quantity="0.5",lot_usage=usage)]))
    assert int(order()["total"])==450000 and stock(d)["stock"]==0 and stock(b)["stock"]==7000
    assert stock(a)["reserved"]==1000
    print("PASS shortage consent, rollback, single release to next order, replay, two lots, auto-resume, no price change")
    item=owner.request("journal",id=first)["items"][0]
    reject=dict(order_id=first,item_id=item["id"],review_task=item["review_task"],checked_at=item["quality_checked_at"],
                review_version=item["review_version"],reason="Повтор",step_id=row["id"],minutes=5,quantity="0")
    repeat=owner.request("production-rework",dict(reject,**{"repeat_"+d:"0.25"}))["id"]
    repeated=next(t for t in order()["tasks"] if t["id"]==repeat)
    assert repeated["material_id"]==d and [m["id"] for m in repeated["material_options"]]==[c,d]
    owner.request(change,dict(payload,id=repeat,previous_material_id=d),expect=409)
    print("PASS rework keeps the original alternatives even for an extra promoted to primary")
    return first


if __name__=="__main__":
    f,other=setup(),setup()
    try:
        exercise(f,other)
    finally:
        for lab in (f,other):
            toggle(lab["lab"],False)
