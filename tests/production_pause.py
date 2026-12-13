import json
import time
import uuid

from smoke import has_notification, plan_one_off
from supply_roles import sign_in


def main():
    with open("server/private/browser-fixture.json",encoding="utf-8") as file:
        fixture=json.load(file)
    owner=sign_in(fixture["email"],fixture["password"])
    buyer=sign_in(fixture["clinic_email"],fixture["password"])
    clinic=buyer.session()["clinic_id"]
    suffix=uuid.uuid4().hex[:8]
    material=owner.request("material",dict(name="QA резерв паузы",sku="PAUSE-"+suffix,unit="г"))["id"]
    owner.request("stock-receipt",dict(material=material,quantity="4",unit_cost="33.00",note="QA приход"))
    catalog=owner.request("catalog-item",dict(name="QA конструкция",sku="PAUSE-WORK-"+suffix,unit="шт.",price="500"))["id"]
    owner.request("production-template",dict(id=catalog,steps=[
        dict(name="QA моделирование",assignee="QA техник",minutes="10",material_id=material,quantity="1"),
        dict(name="QA обработка",assignee="QA техник",minutes="10"),
    ]))
    template=dict(clinic=clinic,source="digital",priority="normal",due_on="2031-02-02",title="QA пауза "+suffix)
    order=owner.request("new-order",dict(template,items=[dict(catalog_id=catalog,quantity=2)]))["id"]
    owner.request("production-pause",dict(id=order,reason="QA раньше приёмки"),expect=409)
    owner.request("status",dict(id=order,status="accepted"))
    owner.request("production-source",dict(order_id=order,reference="QA"))
    tasks=owner.request("order",id=order)["tasks"]
    first,second=[dict(id=row["id"],order_id=order) for row in tasks]
    owner.request("production-start",first)
    time.sleep(1.05)
    marked=dict(id=order,reason="QA ожидание подтверждения")
    buyer.request("production-pause",marked,expect=403)
    key=str(uuid.uuid4())
    assert owner.request("production-pause",marked,key=key)==owner.request("production-pause",marked,key=key)
    assert has_notification(buyer,"order_paused",order)
    initial=owner.request("order",id=order)
    assert initial["production_paused_at"] and initial["status"]=="production"
    assert len(initial["pause_history"])==1 and initial["pause_history"][0]["reason"]==marked["reason"]
    frozen=initial["tasks"][0]
    assert frozen["order_paused"] and int(frozen["elapsed_seconds"])>=1 and int(frozen["reserved_quantity"])==2000
    buyer_order=buyer.request("order",id=order)
    assert buyer_order["production_paused_at"] and "pause_history" not in buyer_order and "production_pause_total" not in buyer_order
    owner.request("production-start",second,expect=409)
    owner.request("production-finish",dict(first,quantity="1"),expect=409)
    owner.request("production-quality",dict(order_id=order,checked=True),expect=409)
    time.sleep(2.05)
    again=owner.request("order",id=order)
    assert again["tasks"][0]["elapsed_seconds"]==frozen["elapsed_seconds"]
    assert int(owner.request("material",id=material)["reserved"])==2000
    owner.request("production-resume",dict(id=order))
    owner.request("production-resume",dict(id=order),expect=409)
    assert has_notification(buyer,"order_resumed",order)
    running=owner.request("order",id=order)["tasks"][0]
    assert running["started_at"]==frozen["started_at"]
    assert int(frozen["elapsed_seconds"])<=int(running["elapsed_seconds"])<=int(frozen["elapsed_seconds"])+1
    owner.request("production-finish",dict(first,quantity="1"))
    first_done=owner.request("order",id=order)["tasks"][0]
    assert int(first_done["actual_minutes"])==1 and int(first_done["actual_quantity"])==1000
    owner.request("production-start",second)
    time.sleep(1.05)
    owner.request("production-pause",dict(marked,reason="QA повторная пауза"))
    later=owner.request("order",id=order)["tasks"][1]
    assert int(later["elapsed_seconds"])>=1
    owner.request("production-resume",dict(id=order))
    owner.request("production-finish",second)
    owner.request("production-quality",dict(order_id=order,checked=True))
    assert owner.request("order",id=order)["status"]=="ready"

    manual=owner.request("new-order",dict(template,items=[dict(name="QA ручная работа",quantity=1,price="500")]))["id"]
    first,second=[dict(id=t["id"],order_id=manual) for t in plan_one_off(owner,manual,[
        dict(name=name,assignee="QA техник",minutes=10) for name in ("Работа","Финиш")])]
    owner.request("production-start",first)
    time.sleep(1.05)
    owner.request("production-pause",dict(id=manual,reason="QA ручной таймер"))
    timer=owner.request("order",id=manual)["tasks"][0]
    assert timer["order_paused"] and int(timer["elapsed_seconds"])>=1
    owner.request("production-finish",first,expect=409)
    owner.request("status",dict(id=manual,status="production"),expect=409)
    time.sleep(2.05)
    assert owner.request("order",id=manual)["tasks"][0]["elapsed_seconds"]==timer["elapsed_seconds"]
    owner.request("production-resume",dict(id=manual))
    owner.request("production-finish",first)
    owner.request("production-start",second)
    owner.request("production-pause",dict(id=manual,reason="QA перед отменой"))
    owner.request("status",dict(id=manual,status="canceled"))
    canceled=owner.request("order",id=manual)
    assert not canceled["production_paused_at"] and not canceled["timer"]
    assert canceled["pause_history"][0]["action"]=="canceled"
    print("OK: pause/resume freezes both timers, preserves reserves and history, prevents progress while paused")


if __name__=="__main__":
    main()
