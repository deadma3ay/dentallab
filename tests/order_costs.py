import json
import uuid
from decimal import Decimal, ROUND_HALF_UP

from supply_roles import sign_in


def assert_profit(costs, revenue, spend):
    profit=revenue-spend
    expected_margin=(Decimal(100*profit)/Decimal(revenue)).quantize(Decimal("0.01"),rounding=ROUND_HALF_UP)
    assert (costs["commercial"],costs["profit"],Decimal(str(costs["margin"])))==(revenue,profit,expected_margin),costs


def main():
    with open("server/private/browser-fixture.json", encoding="utf-8") as file:
        fixture=json.load(file)
    owner=sign_in(fixture["email"],fixture["password"])
    buyer=sign_in(fixture["clinic_email"],fixture["password"])
    legacy=owner.request("order",id=fixture["order_id"])
    exercise(owner,buyer,legacy)


def exercise(owner,buyer,legacy):
    suffix=uuid.uuid4().hex[:8]
    material=owner.request("material",dict(name="QA себестоимость",sku="COST-"+suffix,
        unit="г",minimum="0",target="0"))["id"]
    supplier=owner.request("supplier",dict(name="QA себестоимость "+suffix,email="qa@example.test"))["id"]
    preferred=dict(supplier_id=supplier,material_id=material,supplier_sku=suffix,preferred=True,unit_price="100.00")
    owner.request("supplier-material",preferred)
    owner.request("stock-receipt",dict(material=material,quantity="4",unit_cost="80.00",lot="QA "+suffix,note="QA приход"))
    catalog=owner.request("catalog-item",dict(name="QA коронка",sku="WORK-"+suffix,
        unit="шт.",price="1000.00",active=True))["id"]
    step=dict(name="Фрезеровка",assignee="QA техник",minutes=12,material_id=material,quantity="1.5",
        labor_cost_hour="600.00",equipment_cost_hour="300.00")
    owner.request("production-template",dict(id=catalog,steps=[step]))
    base=dict(clinic=legacy["clinic_id"],source="digital",priority="normal",due_on="2031-02-01",
              branch=(legacy.get("branch") or {}).get("id"),doctor_id=legacy.get("doctor_id"))
    order=owner.request("new-order",dict(base,title="QA себестоимость "+suffix,
        items=[dict(catalog_id=catalog,quantity=2)]))["id"]
    owner.request("status",dict(id=order,status="accepted"))
    planned=owner.request("order",id=order)
    initial=planned["costs"]
    assert initial["planned_total"]==66000 and initial["actual_total"] is None and initial["profit"] is None
    assert not any(initial["gaps"].values())
    catalog_price=owner.request("catalog",clinic=legacy["clinic_id"],q="WORK-"+suffix)["rows"][0]["price"]
    revenue=int(catalog_price)*2
    assert [int(initial["categories"][key]["planned"]) for key in ("material","labor","equipment")]==[30000,24000,12000]
    owner.request("supplier-material",dict(preferred,unit_price="125.00"))
    owner.request("production-template",dict(id=catalog,steps=[dict(step,labor_cost_hour="720.00",equipment_cost_hour="0")]))
    contractor=dict(id=order,category="contractor",name="QA обработка",planned="120.00",actual="100.00")
    buyer.request("order-cost-add",contractor,expect=403)
    key=str(uuid.uuid4())
    assert owner.request("order-cost-add",contractor,key=key)==owner.request("order-cost-add",contractor,key=key)
    other=owner.request("order-cost-add",dict(id=order,category="other",name="QA доставка",actual="7.50"))["id"]
    owner.request("production-source",dict(order_id=order,reference="QA-"+suffix))
    owner.request("production-finish",dict(order_id=order,id=planned["tasks"][0]["id"],minutes=18,quantity="2.5"))
    final=owner.request("order",id=order)["costs"]
    assert final["planned_total"]==78000 and final["actual_total"]==57750
    assert [int(final["categories"][key]["actual"]) for key in ("material","labor","equipment")]==[20000,18000,9000]
    assert_profit(final,revenue,57750)
    assert "costs" not in buyer.request("order",id=order)
    assert "labor_cost_hour" not in buyer.request("catalog",q="WORK-"+suffix)["rows"][0]
    owner.request("order-cost-void",dict(id=order,entry_id=other,reason="QA ошибочное списание"))
    after_void=owner.request("order",id=order)["costs"]
    assert after_void["actual_total"]==57000
    assert next(row for row in after_void["entries"] if row["id"]==other)["void_reason"]=="QA ошибочное списание"
    owner.request("production-quality",dict(order_id=order,checked=True))
    preview=owner.request("document-preview",id=order)
    invoice_id=owner.request("issue",dict(id=order,kind="invoice",preview_hash=preview["preview_hash"]))["id"]
    invoice=owner.request("document",id=invoice_id)
    lines=[dict(original_index=index,name=row["name"],sku=row.get("sku",""),unit=row["unit"],
                price=f'{row["unit_price"]/100:.2f}',quantity=row["quantity"])
           for index,row in enumerate(invoice["snapshot"]["items"])]
    owner.request("document-revise",dict(id=invoice_id,revision=invoice["revision"],items=lines,
        discount="10.00",delivery="30.00"))
    billed=owner.request("order",id=order)["costs"]
    assert billed["commercial_source"]=="invoice"
    assert_profit(billed,revenue-(revenue+5)//10+3000,57000)
    owner.request("payment",dict(id=invoice_id,amount="10.00",reference="QA-"+suffix))
    assert owner.request("order",id=order)["costs"]==billed
    unpriced=owner.request("material",dict(name="QA материал без цены",sku="UNPRICED-"+suffix,unit="г"))["id"]
    owner.request("stock-receipt",dict(material=unpriced,quantity="2",lot="QA без цены",note="QA приход"))
    owner.request("production-template",dict(id=catalog,steps=[dict(name="QA без тарифа",assignee="QA техник",
        minutes=10,quantity="1",material_id=unpriced,labor_cost_hour="0")]))
    incomplete=owner.request("new-order",dict(base,title="QA неполная себестоимость "+suffix,
        items=[dict(catalog_id=catalog,quantity=1)]))["id"]
    owner.request("status",dict(id=incomplete,status="accepted"))
    missing=owner.request("order",id=incomplete)
    assert missing["costs"]["planned_total"]==0 and missing["costs"]["categories"]["material"]["planned"] is None
    assert missing["costs"]["gaps"]["material_planned"]==1 and missing["costs"]["gaps"]["equipment_planned"]==1
    assert missing["costs"]["gaps"]["labor_planned"]==0
    owner.request("production-source",dict(order_id=incomplete,reference="QA-"+suffix))
    owner.request("production-finish",dict(order_id=incomplete,id=missing["tasks"][0]["id"],minutes=8,quantity="1"))
    incomplete_costs=owner.request("order",id=incomplete)["costs"]
    assert incomplete_costs["gaps"]["material_actual"] and incomplete_costs["gaps"]["equipment_actual"]==1
    assert incomplete_costs["incomplete"] and incomplete_costs["categories"]["material"]["actual"] is None
    assert incomplete_costs["profit"] is None and incomplete_costs["margin"] is None
    assert not final["incomplete"] and final["margin"] is not None
    print("OK: snapshot estimates, purchased lot valuation, time rates and rounding, scoped costs, void history, invoice basis and cash independence")


if __name__=="__main__":
    main()
