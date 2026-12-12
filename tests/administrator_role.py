import json
import uuid

from smoke import has_notification
from supply_roles import invite,sign_in


def main():
    with open("server/private/browser-fixture.json",encoding="utf-8") as file:
        fixture=json.load(file)
    owner=sign_in(fixture["email"],fixture["password"])
    clinic_user=sign_in(fixture["clinic_email"],fixture["password"])
    suffix=uuid.uuid4().hex[:8]
    admin,account=invite(owner,"administrator",fixture["password"],suffix)
    for action in ("settings","staff","technicians","production-queue","stock","purchase-workspace","finance-clinics","reconciliation"):
        admin.request(action,expect=403)
    for action in ("payment","invite","invite-staff","production-quality","clinic-billing","order-price-override",
                   "catalog-item","cad-decision","logistics-status"):
        admin.request(action,{},expect=403)
    admin.request("documents",finance="1",expect=403)
    admin.request("clinic-info",clinic=str(uuid.uuid4()),expect=404)
    clinic=admin.request("clinic",dict(name="QA клиника "+suffix))["id"]
    assert "totals" not in admin.request("clinic-overview",clinic=clinic)
    branch=admin.request("clinic-branch",dict(clinic=clinic,name="QA филиал",address="QA ул. Складская, 1",contact="QA регистратура"))["id"]
    doctor=admin.request("clinic-doctor",dict(clinic=clinic,name="QA врач"))["id"]
    admin.request("clinic-doctor-active",dict(clinic=clinic,id=doctor,active=False))
    assert admin.request("clinic-doctors",clinic=clinic,all="1")[0]["active"] is False
    admin.request("clinic-doctor-active",dict(clinic=clinic,id=doctor,active=True))
    item=owner.request("catalog-item",dict(name="QA коронка",sku="ADMIN-"+suffix,unit="шт.",price="1500",active=True))["id"]
    owner.request("production-template",dict(id=item,steps=[dict(name="QA операция",assignee="QA техник",minutes="10")]))
    catalog=admin.request("catalog",clinic=clinic,q=suffix)["rows"][0]
    info=dict(clinic=clinic,branch=branch,visit_date="2031-02-01",window_from="10:00",window_to="11:00")
    pickup=admin.request("logistics-new",dict(info,kind="pickup"))["id"]
    assert admin.request("logistics-item",id=pickup)["next"]==[]
    order=admin.request("new-order",dict(clinic=clinic,pickup=pickup,title="QA заказ "+suffix,due_on="2031-02-02",
        doctor_id=doctor,source="physical",priority="normal",items=[dict(catalog_id=item,catalog_price=catalog["price"],quantity=2)]))["id"]
    admin.request("status",dict(id=order,status="waiting"))
    admin.request("status",dict(id=order,status="accepted"))
    accepted=admin.request("order",id=order)
    assert accepted["planned_production"] and accepted["branch"]["id"]==branch
    assert not {"tasks","material_costs","reserves","price_history","timer"}.intersection(accepted)
    assert accepted["next"]==[]
    admin.request("status",dict(id=order,status="canceled"),expect=403)
    admin.request("document-preview",id=order,expect=409)
    task=owner.request("order",id=order)["tasks"][0]
    assert task["source_ready"] is False
    owner.request("logistics-status",dict(id=pickup,status="scheduled",courier="QA курьер"))
    for status in ("on_way","picked_up","completed"):
        owner.request("logistics-status",dict(id=pickup,status=status))
    owner.request("production-finish",dict(order_id=order,id=task["id"],minutes=8))
    owner.request("production-quality",dict(order_id=order,item_id=task["item_id"],checked=True))
    preview=admin.request("document-preview",id=order)
    result=admin.request("issue",dict(id=order,kind="invoice",with_act=True,preview_hash=preview["preview_hash"]))
    doc=admin.request("document",id=result["id"])
    assert int(doc["total"])==300000 and len(doc["related"])==1
    revision=dict(id=doc["id"],revision=doc["revision"],conditions="QA условия",items=[
        dict(original_index=0,quantity=2),
    ])
    admin.request("document-revise",dict(revision,seller=dict(bank_account="40702810000000000001")),expect=403)
    admin.request("document-revise",revision)
    revised=admin.request("document",id=doc["id"])
    assert revised["snapshot"]["seller"]==doc["snapshot"]["seller"] and revised["snapshot"]["conditions"]=="QA условия"
    delivery=admin.request("logistics-new",dict(info,kind="delivery",order_id=order))["id"]
    owner.request("logistics-status",dict(id=delivery,status="scheduled",courier="QA курьер"))
    for status in ("on_way","completed"):
        owner.request("logistics-status",dict(id=delivery,status=status))
    admin.request("status",dict(id=order,status="closed"))
    assert owner.request("order",id=order)["status"]=="closed"

    client=clinic_user.session()["clinic_id"]
    clinic_order=fixture["order_id"]
    clinic_user.request("notification-read-all",{})
    admin.request("clinic-chat-send",dict(clinic=client,body="QA ответ администратора "+suffix))
    admin.request("message",dict(id=clinic_order,body="QA сообщение по заказу "+suffix))
    assert has_notification(clinic_user,"clinic_message",client)
    assert has_notification(clinic_user,"message",clinic_order)
    clinic_user.request("clinic-chat-send",dict(body="QA ответ клиники "+suffix))
    assert has_notification(admin,"clinic_message",client)
    owner.request("staff-access",dict(id=account["id"],enabled=False))
    admin.request("clinics",expect=401)
    print("OK: administrator CRM, physical order, dispatch, issue and revision, chat audiences and revocation")


if __name__=="__main__":
    main()
