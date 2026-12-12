import json
import os
import uuid
from datetime import datetime
from pathlib import Path
from zoneinfo import ZoneInfo

from smoke import ORIGIN,has_notification
from supply_roles import sign_in


def main():
    with open("server/private/browser-fixture.json",encoding="utf-8") as file:
        fixture=json.load(file)
    owner=sign_in(fixture["email"],fixture["password"])
    buyer=sign_in(fixture["clinic_email"],fixture["password"])
    clinic=buyer.session()["clinic_id"]
    suffix=uuid.uuid4().hex[:8]
    catalog=owner.request("catalog-item",dict(name="Диоксид циркония",sku="WO-"+suffix,unit="шт.",
        material="Цирконий",price="2500.00"))["id"]
    owner.request("production-template",dict(id=catalog,steps=[
        dict(name="Моделирование",assignee="QA техник",minutes="20",labor_cost_hour="600"),
        dict(name="Финишная обработка",assignee="QA техник",minutes="30",equipment_cost_hour="150"),
    ]))
    due="2031-02-02"
    parameters=dict(clinic=clinic,title="QA производственный заказ "+suffix,source="digital",priority="urgent",due_on=due,
        case_code="КС-"+suffix,items=[dict(catalog_id=catalog,teeth="14 15",quantity=2,shade="A2")])
    order=owner.request("new-order",parameters)["id"]
    owner.request("document-preview",id=order,kind="work_order",expect=409)
    owner.request("status",dict(id=order,status="accepted"))
    assert order in {row["id"] for row in owner.request("document-orders",kind="work_order",clinic=clinic)}
    assert order not in {row["id"] for row in owner.request("document-orders",clinic=clinic)}
    buyer.request("document-preview",id=order,kind="work_order",expect=403)
    preview=owner.request("document-preview",id=order,kind="work_order")
    owner.request("issue",dict(id=order,kind="work_order",preview_hash="0"*64),expect=409)
    created=dict(id=order,kind="work_order",preview_hash=preview["preview_hash"],instructions="Проверить контактные точки")
    key=str(uuid.uuid4())
    identifier=owner.request("issue",created,key=key)["id"]
    assert owner.request("issue",created,key=key)["id"]==identifier
    assert has_notification(buyer,"document_work_order",identifier)
    original=buyer.request("document",id=identifier)
    snap=original["snapshot"]
    assert snap["items"][0]["teeth"]=="14 15" and snap["items"][0]["shade"]=="A2" and snap["items"][0]["material"]=="Цирконий"
    assert snap["due_on"]==due and snap["priority"]=="urgent" and snap["instructions"]==created["instructions"]
    assert [task["planned_minutes"] for task in snap["operations"]]==[40,60]
    assert not any({"unit_price","labor_cost_hour","equipment_cost_hour","rate"}.intersection(row)
                   for row in snap["items"]+snap["operations"])
    assert buyer.request("documents",kind="work_order",q=suffix)["rows"][0]["id"]==identifier
    assert owner.request("documents",finance="1",q=suffix)["count"]==0
    owner.request("document-preview",id=order,expect=409)
    owner.request("production-source",dict(order_id=order,reference="QA-"+suffix))
    for task in owner.request("order",id=order)["tasks"]:
        owner.request("production-finish",dict(order_id=order,id=task["id"],minutes=35))
    owner.request("production-quality",dict(order_id=order,checked=True))
    assert buyer.request("document",id=identifier)["snapshot"]==snap
    revision=dict(id=identifier,revision=original["revision"],instructions="Проверено перед передачей",
                  preview_hash=preview["preview_hash"],issued_on="2026-12-01")
    owner.request("document-revise",revision,expect=409)
    revision["preview_hash"]=owner.request("document-preview",id=order,kind="work_order")["preview_hash"]
    assert owner.request("document-revise",revision)["revision"]==2
    current=buyer.request("document",id=identifier)
    assert current["number"]==original["number"] and current["snapshot"]["operations"][0]["actual_minutes"]==35
    assert buyer.request("document",id=identifier,version=1)["snapshot"]==snap
    with buyer.http.open(f"{ORIGIN}/api.php?action=pdf&id={identifier}",timeout=15) as result:
        pdf=result.read()
        assert result.headers["Content-Type"]=="application/pdf" and result.headers["Cache-Control"]=="no-store"
        assert "dental-work-order-" in result.headers["Content-Disposition"]
        assert "-2026-12-01-rev-2.pdf" in result.headers["Content-Disposition"] and pdf.startswith(b"%PDF-")
    if os.environ.get("DENTAL_WORK_ORDER_SAMPLE"):
        Path(os.environ["DENTAL_WORK_ORDER_SAMPLE"]).write_bytes(pdf)

    financial=owner.request("document-preview",id=order)
    assert int(financial["total"])>0 and "unit_price" in financial["snapshot"]["items"][0]
    issued=owner.request("issue",dict(id=order,kind="invoice",with_act=True,preview_hash=financial["preview_hash"]))
    invoice=owner.request("document",id=issued["id"])
    assert identifier in {row["id"] for row in invoice["related"]}
    assert {row["kind"] for row in buyer.request("document",id=identifier)["related"]}=={"invoice","act"}
    lines=[dict(original_index=i,name=row["name"],sku=row.get("sku",""),unit=row["unit"],quantity=row["quantity"],
        price=f'{row["unit_price"]/100:.2f}') for i,row in enumerate(invoice["snapshot"]["items"])]
    owner.request("document-revise",dict(id=invoice["id"],revision=invoice["revision"],items=lines,delivery="100"))
    assert buyer.request("document",id=identifier)["revision"]==2

    fresh=owner.request("clinic",dict(name="QA сводный наряд "+suffix))["id"]
    owner.request("clinic-billing",dict(id=fresh,mode="monthly"))
    members=[]
    works=[]
    for _ in range(2):
        member=owner.request("new-order",dict(parameters,clinic=fresh,
            items=[dict(name="Пример",quantity=1,price="500")]))["id"]
        for state in ("accepted","production","quality","ready"):
            owner.request("status",dict(id=member,status=state))
        draft=owner.request("document-preview",id=member,kind="work_order")
        works.append(owner.request("issue",dict(id=member,kind="work_order",preview_hash=draft["preview_hash"]))["id"])
        members.append(member)
    before=[row for row in owner.request("billing-preparations") if row["order_id"] in members]
    assert len(before)==2 and all(row["issued_count"]==0 for row in before)
    period=datetime.now(ZoneInfo("Asia/Yekaterinburg")).strftime("%Y-%m")
    group=dict(clinic=fresh,period=period,orders=",".join(members))
    combined=owner.request("period-document-preview",**group)
    consolidated=owner.request("period-document-issue",dict(group,preview_hash=combined["preview_hash"]))["id"]
    assert set(works)<={row["id"] for row in owner.request("document",id=consolidated)["related"]}
    assert consolidated in {row["id"] for row in owner.request("document",id=works[1])["related"]}
    assert works[0] not in {row["id"] for row in owner.request("order-documents",id=members[1])}
    buyer.request("document",id=works[1],expect=404)
    buyer.request("pdf",id=works[1],expect=404)
    print("OK: intake and PDF, protected scope, frozen revisions, financial isolation, monthly billing and links")


if __name__=="__main__":
    main()
