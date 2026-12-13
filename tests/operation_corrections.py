import json
import uuid

from supply_roles import sign_in
from smoke import plan_one_off


def main():
    with open("server/private/browser-fixture.json",encoding="utf-8") as file:
        fixture=json.load(file)
    owner=sign_in(fixture["email"],fixture["password"])
    buyer=sign_in(fixture["clinic_email"],fixture["password"])
    suffix=uuid.uuid4().hex[:8]
    clinic=buyer.session()["clinic_id"]
    material=owner.request("material",dict(name="QA материал",sku="EDIT-TIME-"+suffix,unit="г"))["id"]
    owner.request("stock-receipt",dict(material=material,quantity="2",unit_cost="33",note="QA приход"))
    catalog=owner.request("catalog-item",dict(name="QA конструкция",sku="TIME-WORK-"+suffix,unit="шт.",price="500"))["id"]
    owner.request("production-template",dict(id=catalog,steps=[
        dict(name="QA часовая",assignee="QA техник",minutes="30",labor_cost_hour="600",billing_unit="hour",
             billing_included=False,billing_rate="600"),
        dict(name="QA по расходу",assignee="QA техник",minutes="10",material_id=material,quantity="1",
             billing_unit="gram",billing_included=False,billing_rate="200"),
    ]))
    template=dict(clinic=clinic,source="digital",priority="normal",due_on="2031-02-02",title="QA минуты "+suffix)
    order=owner.request("new-order",dict(template,items=[dict(catalog_id=catalog,quantity=1,teeth="14")]))["id"]
    owner.request("status",dict(id=order,status="accepted"))
    owner.request("production-source",dict(order_id=order,reference="QA"))
    hourly,gram=owner.request("order",id=order)["tasks"]
    draft=dict(id=order,task_id=hourly["id"],previous_minutes=30,minutes=45,reason="QA исправление времени")
    owner.request("operation-time-correct",draft,expect=404)
    owner.request("production-finish",dict(id=hourly["id"],order_id=order,minutes=30))
    owner.request("production-finish",dict(id=gram["id"],order_id=order,minutes=10,quantity="0.50"))
    before=owner.request("order",id=order)
    stock=owner.request("material",id=material)
    buyer.request("operation-time-correct",draft,expect=403)
    key=str(uuid.uuid4())
    assert owner.request("operation-time-correct",draft,key=key)==owner.request("operation-time-correct",draft,key=key)
    owner.request("operation-time-correct",draft,expect=409)
    owner.request("operation-time-correct",dict(draft,task_id=gram["id"],previous_minutes=10,minutes=20))
    first=owner.request("order",id=order)
    assert int(first["total"])==int(before["total"])+15000
    assert int(first["costs"]["categories"]["labor"]["actual"])==45000
    assert [row["actual_minutes"] for row in first["tasks"]]==[45,20]
    assert [row["billing_amount"] for row in first["operations"]]==[45000,10000]
    assert [row["previous_minutes"] for row in first["operation_time_history"]]==[10,30]
    assert first["operation_time_history"][-1]["teeth"]=="14"
    assert "operation_time_history" not in buyer.request("order",id=order)
    owner.request("production-quality",dict(order_id=order,checked=True))
    preview=owner.request("document-preview",id=order)
    invoice_id=owner.request("issue",dict(id=order,kind="invoice",with_detail=True,preview_hash=preview["preview_hash"]))["id"]
    invoice=owner.request("document",id=invoice_id)
    owner.request("operation-time-correct",dict(draft,previous_minutes=45,minutes=35,reason="QA уточнение после счёта"))
    corrected=owner.request("order",id=order)
    assert corrected["status"]=="ready" and int(corrected["total"])==int(first["total"])-10000
    assert int(corrected["costs"]["categories"]["labor"]["actual"])==35000
    assert owner.request("document",id=invoice_id)["snapshot"]==invoice["snapshot"]
    assert corrected["invoice_total"]==invoice["total"] and owner.request("document",id=invoice_id)["revision"]==1
    assert owner.request("material",id=material)==stock

    manual=owner.request("new-order",dict(template,items=[dict(name="QA вручную",quantity=1,price="500")]))["id"]
    line,=plan_one_off(owner,manual,[dict(name="QA ручные минуты",assignee="QA техник",minutes=12,
        billing_included=False,billing_unit="minute",billing_rate="10")])
    owner.request("production-finish",dict(order_id=manual,id=line["id"],minutes=12))
    old=owner.request("order",id=manual)
    owner.request("operation-time-correct",dict(id=manual,task_id=line["id"],previous_minutes=12,minutes=7,reason="QA ручная правка"))
    latest=owner.request("order",id=manual)
    assert latest["operations"][0]["minutes"]==7 and int(latest["total"])==int(old["total"])-5000
    assert latest["operation_time_history"][0]["reason"]=="QA ручная правка"
    print("OK: audited manual and planned corrections, hourly and consumption prices, reserves and documents stay independent")


if __name__=="__main__":
    main()
