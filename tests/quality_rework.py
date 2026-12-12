"""One rejected unit, repeat a selected operation, preserve real costs and require fresh QC."""
from datetime import datetime
import uuid
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from supply_roles import sign_in


def exercise(f):
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    owner,admin,tech=[sign_in(f[k],f["password"]) for k in ("email","administrator","technician")]
    tag=uuid.uuid4().hex[:6]
    mat=owner.request("material",dict(name="QA заготовка "+tag,sku="MAT-"+tag,unit="г",minimum="0",target="0"))["id"]
    owner.request("stock-receipt",dict(material=mat,quantity="4",unit_cost="100",lot="A-"+tag,note="Тест ОТК"))
    catalog=owner.request("catalog-item",dict(name="Коронка "+tag,sku="OTK-"+tag,unit="шт.",price="4500"))["id"]
    worker=tech.session()["id"]
    owner.request("production-template",dict(id=catalog,steps=[
        dict(name="Обработка",technician_id=worker,minutes=15,material_id=mat,quantity="1"),
        dict(name="Проверка формы",technician_id=worker,minutes=5)]))
    scope=dict(clinic=f["clinic"],catalog_id=catalog,doctor_id=f["doctors"][0])
    if not owner.request("journal-quote",**scope)["allow_partial_handoff"]:
        owner.request("journal-policy",dict(clinic=f["clinic"],allow_partial_handoff=True))
    quote=owner.request("journal-quote",**scope)
    order=admin.request("journal-create",dict(scope,branch=f["branch"],version=quote["version"],kind="single",
        handover_mode="self",due_on=day,teeth=["11","12"],shade="A2",input_kinds=["digital","digital"]))["id"]
    owner.request("production-source",dict(order_id=order,reference="SCAN-"+tag))
    queue=lambda:tech.request("production-queue",order=order)
    card=lambda:owner.request("journal",id=order)
    detail=lambda:owner.request("order",id=order)
    inventory=lambda:owner.request("material",id=mat)
    jobs=queue()
    assert len(jobs)==4
    a,b=[row["id"] for row in card()["items"]]
    for task in jobs:
        tech.request("production-finish",dict(id=task["id"],order_id=order,minutes=10,quantity="1"))
    review=lambda item:dict(order_id=order,checked=True,item_id=item["id"],review_tasks={item["id"]:item["review_task"]},
        review_versions={item["id"]:item["review_version"]})
    def reject(item):
        return dict(order_id=order,item_id=item["id"],review_task=item["review_task"],checked_at=item["quality_checked_at"],review_version=item["review_version"],
            reason="Уточнить форму",step_id=item["review_steps"][0]["id"],minutes=8,quantity="0.5")
    first,second=card()["items"]
    assert card()["status"]=="quality" and len(second["review_steps"])==2 and inventory()["stock"]==2000
    assert "review_steps" not in admin.request("journal",id=order)["items"][0]
    owner.request("production-source",dict(order_id=order,reference="SCAN-2-"+tag))
    owner.request("production-quality",review(first),expect=409)
    owner.request("production-rework",reject(second),expect=409)
    first,second=card()["items"]
    owner.request("production-quality",review(first))
    assert card()["items"][0]["quality_history"][0]["source_snapshot"]["reference"]=="SCAN-2-"+tag
    old=review(second)
    request=reject(second)
    tech.request("production-rework",request,expect=403)
    admin.request("production-rework",request,expect=403)
    owner.request("production-rework",dict(request,step_id=first["review_steps"][0]["id"]),expect=409)
    owner.request("production-rework",dict(request,reason=""),expect=422)
    key=str(uuid.uuid4())
    returned=owner.request("production-rework",request,key=key)
    assert returned==owner.request("production-rework",request,key=key)
    owner.request("production-rework",request,expect=409)
    assert card()["status"]=="production" and card()["items"][0]["quality_checked_at"]
    assert inventory()["reserved"]==500 and inventory()["stock"]==2000
    repair,=queue()
    assert repair["id"]==returned["id"] and repair["rework_of"]==jobs[2]["id"] and repair["item_teeth"]=="12"
    assert repair["rework_reason"]==request["reason"] and repair["name"]=="Обработка"
    receipt=lambda item:dict(id=order,item_ids=[item],recipient="Представитель",handed_on=day)
    owner.request("production-quality",old,expect=409)
    admin.request("journal-handoff",receipt(b),expect=409)
    admin.request("journal-handoff",receipt(a))
    handed=card()["items"][0]
    assert card()["balance"]==450000 and not handed.get("review_steps")
    owner.request("production-rework",dict(reject(first),checked_at=handed["quality_checked_at"]),expect=409)
    tech.request("production-finish",dict(order_id=order,id=returned["id"],minutes=7,quantity="0.4"))
    assert not queue() and inventory()["stock"]==1600 and inventory()["reserved"]==0
    assert card()["items"][1]["needs_check"] and card()["status"]=="quality"
    owner.request("production-quality",old,expect=409)
    owner.request("production-quality",dict(order_id=order,checked=True),expect=409)
    assert card()["items"][1]["quality_checked_at"] is None
    owner.request("production-quality",review(card()["items"][1]))
    assert card()["status"]=="ready" and card()["total"]==900000
    # An issue noticed just before final handoff invalidates only this unit's earlier decision.
    again=card()["items"][1]
    correction=reject(again)
    correction.update(step_id=again["review_steps"][1]["id"],quantity="0",reason="Уточнить перед передачей")
    owner.request("production-rework",dict(correction,checked_at=None),expect=409)
    step=owner.request("production-rework",correction)["id"]
    assert card()["status"]=="production" and not card()["items"][1]["quality_checked_at"]
    assert card()["items"][0]["handoff_id"]==handed["handoff_id"]
    assert card()["items"][1]["quality_history"][0]["prior_check"]
    tech.request("production-finish",dict(order_id=order,id=step,minutes=3))
    owner.request("production-quality",review(card()["items"][1]))
    admin.request("journal-handoff",receipt(b))
    end=card()
    assert end["status"]=="delivered" and end["balance"]==900000 and len(end["handoffs"])==2
    assert len(end["items"][1]["quality_history"])==4
    assert len(detail()["tasks"])==6 and int(detail()["material_costs"][0]["known_cost"])==24000
    assert len([r for r in inventory()["movements"] if r["kind"]=="consume"])==3
    owner.request("production-rework",correction,expect=409)
    print("OK PR02 · selected step, two rechecks on 12, 11 stays handed over, source history, material 240, two charges 9000")


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
