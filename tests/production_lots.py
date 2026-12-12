"""PR15 / ST02. Explicit material lots, traceability per item, quarantine, race and rollback."""
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime
import uuid
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from supply_roles import sign_in


def receive(owner,material,label,quantity,unit_cost,expires="2032-01-01"):
    owner.request("stock-receipt",dict(material=material,quantity=quantity,unit_cost=unit_cost,
        lot=label,expires_on=expires,note="Проверка партий"))


def prepare(f,owner,tech):
    tag=uuid.uuid4().hex[:6]
    material=owner.request("material",dict(name="Цирконий "+tag,sku="Z-"+tag,unit="г",minimum="0",target="0"))["id"]
    owner.request("stock-expiry-policy",dict(material=material,block_expired=True))
    receive(owner,material,"Z-A","3","10.01","2030-01-01")
    receive(owner,material,"Z-B","1.5","30")
    receive(owner,material,"Z-OLD","5","90","2020-01-01")
    catalog=owner.request("catalog-item",dict(name="Коронка "+tag,sku="C-"+tag,unit="шт.",price="4500"))["id"]
    owner.request("production-template",dict(id=catalog,steps=[dict(name="Фрезеровка",minutes=10,
        technician_id=tech.session()["id"],material_id=material,quantity="2")]))
    scope=dict(clinic=f["clinic"],catalog_id=catalog,doctor_id=f["doctors"][0])
    quote=owner.request("journal-quote",**scope)
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    created=owner.request("journal-create",dict(scope,version=quote["version"],kind="single",teeth=["11","12"],
        branch=f["branch"],shade="A2",due_on=day,handover_mode="self",input_kinds=["digital","digital"]))
    order=created["id"]
    owner.request("production-source",dict(order_id=order,reference="QA-"+tag))
    return order,material


def exercise(f):
    owner,tech,admin=[sign_in(f[k],f["password"]) for k in ("email","technician","administrator")]
    order,material=prepare(f,owner,tech)
    tasks=lambda:tech.request("production-queue",order=order)
    stock=lambda:owner.request("material",id=material)
    lots=lambda:{r["label"]:r for r in stock()["lots"]}
    card=lambda:owner.request("journal",id=order)
    a,b=[dict(id=t["id"],order_id=order) for t in tasks()]
    x,y=[i["id"] for i in card()["items"]]
    ids={key:row["id"] for key,row in lots().items()}
    assert [r["label"] for r in tasks()[0]["available_lots"]]==["Z-A","Z-B"]
    assert all("unit_cost" not in l and "supplier" not in l for t in tasks() for l in t["available_lots"])
    assert stock()["reserved"]==4000 and int(stock()["blocked_quantity"])==5000
    hold=dict(material=material,lot_id=ids["Z-B"],quarantined=True,revision=0,reason="Проверить упаковку")
    tech.request("stock-lot-quarantine",hold,expect=403)
    owner.request("stock-lot-quarantine",dict(hold,reason=""),expect=422)
    owner.request("stock-lot-quarantine",hold)
    owner.request("stock-lot-quarantine",hold,expect=409)
    assert [t["reserved_quantity"] for t in tasks()]==[2000,1000]
    assert stock()["stock"]==9500 and int(stock()["blocked_quantity"])==6500 and stock()["reserved"]==3000
    tech.request("production-start",b,expect=409)
    tech.request("production-start",a)
    use=lambda name,qty:dict(lot_id=ids[name],quantity=qty)
    first=dict(a,quantity="1.5",lot_usage=[use("Z-B","1.5")])
    tech.request("production-finish",first,expect=409)
    tech.request("production-finish",dict(first,lot_usage=[use("Z-OLD","1.5")]),expect=409)
    owner.request("stock-lot-quarantine",dict(hold,quarantined=False,revision=1,reason="Упаковка проверена"))
    assert [t["reserved_quantity"] for t in tasks()]==[2000,2000] and len(stock()["lot_reviews"])==2
    tech.request("production-finish",dict(a,quantity="1.5"),expect=409)
    tech.request("production-finish",dict(first,quantity="1.4"),expect=422)
    tech.request("production-finish",dict(first,lot_usage=[use("Z-B","1"),use("Z-B","0.5")]),expect=422)
    assert stock()["stock"]==9500 and not card()["items"][0]["used_lots"]
    key=str(uuid.uuid4())
    result=tech.request("production-finish",first,key=key)
    assert result==tech.request("production-finish",first,key=key)
    assert lots()["Z-A"]["remaining"]==3000 and lots()["Z-B"]["remaining"]==0 and stock()["reserved"]==2000
    receive(owner,material,"Z-D","1","50.33")
    ids["Z-D"]=lots()["Z-D"]["id"]
    tech.request("production-start",b)
    second=dict(b,quantity="2",lot_usage=[use("Z-A","1.5"),use("Z-D","0.5")])
    tech.request("production-finish",dict(second,lot_usage=[use("Z-A","1.5"),use("Z-B","0.5")]),expect=409)
    assert stock()["reserved"]==2000 and lots()["Z-A"]["remaining"]==3000
    tech.request("production-finish",second)
    expected={x:{"Z-B":(1500,4500)},y:{"Z-A":(1500,1502),"Z-D":(500,2517)}}
    assert {i["id"]:{l["label"]:(l["quantity"],l["cost"]) for l in i["used_lots"]} for i in card()["items"]}==expected
    for i in admin.request("journal",id=order)["items"]:
        assert all("cost" not in l for l in i["used_lots"])
    detail=owner.request("order",id=order)
    assert int(detail["material_costs"][0]["known_cost"])==8519
    assert [len(t["used_lots"]) for t in detail["tasks"]]==[1,2]
    movements=[m for m in stock()["movements"] if m["kind"]=="consume"]
    assert {(m["item_id"],m["item_teeth"]) for m in movements}=={(x,"11"),(y,"12")}
    assert stock()["reserved"]==0 and stock()["stock"]==7000
    print("OK PR15/ST02 · 11 uses Z-B, 12 uses Z-A + Z-D, 85.19, expired excluded, holds reallocate, no duplicates or hidden prices")


def compete(f):
    owner,tech=[sign_in(f[k],f["password"]) for k in ("email","technician")]
    order,material=prepare(f,owner,tech)
    tasks=tech.request("production-queue",order=order)
    lot=tasks[0]["available_lots"][1]
    def finish(client,task):
        try:
            client.request("production-finish",dict(id=task["id"],order_id=order,minutes=12,quantity="1.5",
                lot_usage=[dict(lot_id=lot["id"],quantity="1.5")]))
            return True
        except AssertionError as error:
            assert error.args[0][2]==409, error
            return False
    with ThreadPoolExecutor(2) as pool:
        results=list(pool.map(finish,[owner,tech],tasks))
    assert sorted(results)==[False,True]
    last,=tech.request("production-queue",order=order)
    assert len(last["available_lots"])==1 and last["reserved_quantity"]==2000
    tech.request("production-finish",dict(id=last["id"],order_id=order,minutes=10,quantity="2"))
    detail=owner.request("order",id=order)
    assert sorted(t["used_lots"][0]["label"] for t in detail["tasks"])==["Z-A","Z-B"]
    assert owner.request("material",id=material)["reserved"]==0
    print("OK only one simultaneous finish consumed last lot, single remaining lot assigned automatically")


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
        compete(f)
    finally:
        toggle(f["lab"],False)
