"""Consume opening stock and finish the carried PO in the dedicated browser fixture."""
import json
import sys
import uuid
from supply_roles import sign_in


def run(f):
    assert f.get("opening") and all(f[k].endswith("@example.test") for k in ("email","administrator","technician"))
    o, admin, tech = [sign_in(f[k],f["password"]) for k in ("email","administrator","technician")]
    assert all(c.session()["lab_id"]==f["lab"] for c in (o,admin,tech))
    status = lambda: o.request("trial-stock",batch=f["batch"])
    state = status()
    plan = state["decision"]
    assert plan and plan["items"][0]["material_id"]==f["supply"]
    for c in (tech,admin):
        c.request("trial-stock",batch=f["batch"],expect=403)
        c.request("trial-stock-apply",dict(batch=f["batch"],revision=1),expect=403)
    o.request("trial-stock-apply",dict(batch=f["batch"],revision=1,verified=True,version=plan["version"],
                                     reason=plan["reason"]),expect=409)
    material = lambda: o.request("material",id=f["supply"])
    lot = lambda label: next(l for l in material()["lots"] if l["label"]==label)
    purchase = lambda: next(x for x in o.request("purchases") if x["material_id"]==f["supply"] and x["legacy_reference"]=="З-013")
    task = plan["items"][0]["allocations"][0]
    oid = task["order_id"]
    assert o.request("journal",id=oid)["clinic_reference"]=="0018"
    if not any(r["kind"]=="consume" for r in material()["movements"]):
        assert material()["reserved"]==1500 and material()["stock"]==5250
        active, = tech.request("production-queue",order=oid)
        assert [x["label"] for x in active["available_lots"]]==["ZR-A"]
        if not active["source_ready"]:
            o.request("production-source",dict(order_id=oid,reference="SCAN-TEST018"))
        job=dict(order_id=oid,id=task["id"],minutes=22,quantity="1.25")
        use=lambda label: dict(job,lot_usage=[dict(lot_id=str(lot(label)["id"]),quantity="1.25")])
        tech.request("production-finish",use("ZR-B"),expect=409)
        key=str(uuid.uuid4())
        answer=tech.request("production-finish",use("ZR-A"),key=key)
        assert answer==tech.request("production-finish",use("ZR-A"),key=key)
    assert lot("ZR-A")["remaining"]==3250 and lot("ZR-B")["remaining"]==750
    assert int(o.request("order",id=oid)["material_costs"][0]["known_cost"])==15063
    assert material()["reserved"]==0 and not o.request("journal",id=oid)["charged"]
    receipts = lambda: len([r for r in material()["movements"] if r["kind"]=="purchase"])
    if not receipts():
        assert material()["stock"]==4000 and purchase()["received"]==750
        delivery=dict(id=purchase()["id"],waybill_number="TEST-001",waybill_date=plan["today"],
                      quantity="1",lot="NEW-1",unit_cost="130.50")
        o.request("purchase-receive",delivery)
        o.request("purchase-receive",delivery,expect=409)
    if purchase()["status"]=="ordered":
        assert purchase()["received"]==1750 and material()["stock"]==5000
        o.request("purchase-receive",dict(id=purchase()["id"],waybill_number="TEST-002",waybill_date=plan["today"],
                                         quantity="1.25",lot="NEW-2",unit_cost="128"))
    assert purchase()["status"]=="received" and purchase()["received"]==3000
    assert material()["stock"]==6250 and int(material()["blocked_quantity"])==750 and receipts()==2
    if not status()["batch"]["reverted_at"]:
        o.request("trial-rollback",dict(number=f["batch"]))
    assert status()["decision"]==plan and material()["stock"]==6250
    print("OK roles, replay, 1.25 g from ZR-A = 150.63, quarantine blocked, 1 + 1.25 g received, duplicate waybill denied, final 6.25 g, rollback preserved.")


if __name__=="__main__":
    run(json.load(sys.stdin))
