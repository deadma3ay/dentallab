import json
import uuid
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo

from supply_roles import sign_in
from smoke import deliver_ready_job, ready_one_off


def main():
    with open("server/private/browser-fixture.json",encoding="utf-8") as file:
        fixture=json.load(file)
    owner=sign_in(fixture["email"],fixture["password"])
    buyer=sign_in(fixture["clinic_email"],fixture["password"])
    exercise(owner,buyer)


def exercise(owner,buyer):
    today=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date()
    dates={"from":str(today),"to":str(today)}
    suffix=uuid.uuid4().hex[:8]
    clinic=owner.request("clinic",dict(name="QA рентабельность "+suffix))["id"]
    other_clinic=owner.request("clinic",dict(name="QA без себестоимости "+suffix))["id"]
    owner.request("clinic-billing",dict(id=clinic,mode="monthly"))

    def new_order(clinic_id,items):
        return owner.request("new-order",dict(clinic=clinic_id,title="QA отчёт "+suffix,source="digital",
            due_on="2031-02-02",priority="normal",items=items))["id"]

    def ready_order(clinic_id,price):
        order=new_order(clinic_id,[dict(name="QA работа",price=price,quantity=1)])
        # Costed orders use the manual cost entries below. For the unpriced
        # clinic, neither a known zero rate nor an expense is available.
        rates={} if clinic_id==other_clinic else dict(labor_cost_hour="0",equipment_cost_hour="0")
        ready_one_off(owner,order,[dict(name="Изготовление",assignee="QA техник",minutes=10,**rates)])
        return order

    def cost(order,category,amount):
        return owner.request("order-cost-add",dict(id=order,category=category,name="QA расход",actual=amount))["id"]

    def issue(order):
        preview=owner.request("document-preview",id=order)
        return owner.request("issue",dict(id=order,kind="invoice",preview_hash=preview["preview_hash"]))["id"]

    first=ready_order(clinic,"1000.00")
    second=ready_order(clinic,"700.00")
    unbilled=ready_order(clinic,"500.00")
    cost(first,"contractor","200.00")
    cost(second,"labor","300.00")
    owner.request("order-cost-add",dict(id=second,category="other",name="QA план",planned="20.00"))
    cost(unbilled,"other","999.00")
    canceled=cost(second,"other","123.00")
    owner.request("order-cost-void",dict(id=second,entry_id=canceled,reason="QA сторно"))

    period=dict(clinic=clinic,period=str(today)[:7],orders=first+","+second)
    preview=owner.request("period-document-preview",**period)
    monthly=owner.request("period-document-issue",dict(period,preview_hash=preview["preview_hash"]))["id"]
    owner.request("invoice-correction",dict(id=monthly,order_id=second,direction="decrease",
        amount="50.00",reason="QA корректировка"))
    deliver_ready_job(owner,second,"2031-02-02")
    item=owner.request("order",id=second)["items"][0]
    claim=owner.request("warranty-report",dict(order=second,reason="QA переделка",
        items=[dict(item_id=item["id"],quantity=1)]))["id"]
    warranty=owner.request("warranty-decision",dict(id=claim,decision="approved",responsibility="lab",
        due_on="2031-02-03",source="digital"))["order_id"]
    cost(warranty,"other","80.00")
    assert owner.request("order",id=warranty)["costs"]["profit"] is None

    owner.request("clinic-billing",dict(id=clinic,mode="manual"))
    material=owner.request("material",dict(name="QA материал",sku="PROFIT-"+suffix,unit="г"))["id"]
    owner.request("stock-receipt",dict(material=material,quantity="4",unit_cost="7.00",note="QA приход"))
    catalog=owner.request("catalog-item",dict(name="QA конструкция",sku="PROFIT-SKU-"+suffix,unit="шт.",price="100"))["id"]
    owner.request("production-template",dict(id=catalog,steps=[dict(name="QA операция",assignee="QA техник",
        minutes=10,material_id=material,quantity="2",labor_cost_hour="120.00",equipment_cost_hour="60.00")]))
    third=new_order(clinic,[dict(catalog_id=catalog,quantity=1)])
    owner.request("status",dict(id=third,status="accepted"))
    task=owner.request("order",id=third)["tasks"][0]["id"]
    owner.request("production-source",dict(order_id=third,reference="QA"))
    owner.request("production-finish",dict(order_id=third,id=task,minutes=5,quantity="2"))
    owner.request("production-quality",dict(order_id=third,checked=True))
    issue(third)
    issue(ready_order(other_clinic,"50.00"))

    data=owner.request("profitability",**dates,clinic=clinic)
    total=data["totals"]
    assert len(data["rows"])==1 and data["rows"][0]["id"]==clinic
    expected=dict(revenue=175000,material=1400,labor=31000,equipment=500,contractor=20000,other=8000,
                  actual=60900,profit=None,margin=None,invoices=2,orders=3,warranties=1,incomplete=2)
    assert total==expected,total
    assert data["rows"][0]["missing_entries"] and data["rows"][0]["open_warranty"]
    owner.request("payment",dict(id=monthly,amount="100.00",reference="QA-"+suffix))
    assert owner.request("profitability",**dates,clinic=clinic)==data
    all_data=owner.request("profitability",**dates)
    assert next(row for row in all_data["rows"] if row["id"]==clinic)==data["rows"][0]
    missing=next(row for row in all_data["rows"] if row["id"]==other_clinic)
    assert int(missing["revenue"])==5000 and missing["actual"] is None and missing["profit"] is None and missing["margin"] is None
    assert int(missing["incomplete"])==1
    overall=all_data["totals"]
    assert overall["revenue"]==sum(int(row["revenue"]) for row in all_data["rows"])
    assert overall["actual"]==sum(row["actual"] or 0 for row in all_data["rows"])
    assert overall["margin"] is None and overall["profit"] is None
    complete=owner.request("clinic",dict(name="QA полные данные "+suffix))["id"]
    for revenue,expense in [("300","120"),("100","10")]:
        job=ready_order(complete,revenue)
        cost(job,"contractor",expense)
        issue(job)
    verified=owner.request("profitability",**dates,clinic=complete)["totals"]
    assert verified["incomplete"]==0 and verified["profit"]==27000 and verified["margin"]==67.5
    assert owner.request("profitability",**dates)["totals"]["profit"] is None
    yesterday=str(today-timedelta(days=1))
    history=owner.request("profitability",**{"from":yesterday,"to":yesterday},clinic=clinic)
    assert history["rows"]==[] and history["totals"]["invoices"]==0 and history["totals"]["actual"] is None
    owner.request("profitability",**dates,clinic=str(uuid.uuid4()),expect=404)
    buyer.request("profitability",**dates,expect=403)
    print("OK FN20 · incomplete costs hide profit and margin; complete revenue 400 cost 130 profit 270 margin 67.5%; payments leave margin unchanged")


if __name__=="__main__":
    main()
