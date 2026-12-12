"""PR19/PR20. Remake a handed unit only, account for work and deliver it without billing."""
from datetime import datetime
import uuid
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from supply_roles import sign_in


def exercise(f):
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    owner,admin,tech=[sign_in(f[k],f["password"]) for k in ("email","administrator","technician")]
    tag=uuid.uuid4().hex[:6]
    mat=owner.request("material",dict(name="QA заготовка "+tag,sku="M-"+tag,unit="г",minimum="0",target="0"))["id"]
    owner.request("stock-receipt",dict(material=mat,quantity="20",unit_cost="100",lot="A-"+tag,note="Тест гарантии"))
    cat=owner.request("catalog-item",dict(name="Керамика "+tag,sku="GW-"+tag,unit="шт.",price="4500"))["id"]
    owner.request("production-template",dict(id=cat,steps=[
        dict(name="Обработка",technician_id=tech.session()["id"],minutes=15,material_id=mat,quantity="1.5")]))
    scope=dict(clinic=f["clinic"],catalog_id=cat,doctor_id=f["doctors"][0])
    if not owner.request("journal-quote",**scope)["allow_partial_handoff"]:
        owner.request("journal-policy",dict(clinic=f["clinic"],allow_partial_handoff=True))
    def create(kind,teeth):
        quote=owner.request("journal-quote",**scope)
        return admin.request("journal-create",dict(scope,branch=f["branch"],version=quote["version"],kind=kind,
            handover_mode="self",due_on=day,teeth=teeth,shade="A2",source="digital",implant_system="QA-01",note="Проверить форму"))["id"]
    card=lambda order:owner.request("journal",id=order)
    jobs=lambda order:tech.request("production-queue",order=order)
    def finish(order):
        owner.request("production-source",dict(order_id=order,reference="SCAN-"+order[:8]))
        for job in jobs(order):
            tech.request("production-finish",dict(id=job["id"],order_id=order,minutes=7,quantity="1.25"))
        owner.request("production-quality",dict(order_id=order,checked=True))
    hand=lambda order,ids:dict(id=order,item_ids=ids,recipient="Администратор",handed_on=day)
    claim=lambda order,item,qty=1:dict(order=order,reason="Требуется переделка",items=[dict(item_id=item,quantity=qty)])
    approve=lambda cid:dict(id=cid,decision="approved",responsibility="lab",due_on=day,source="digital")
    order=create("single",["11","12"])
    a,b=[i["id"] for i in card(order)["items"]]
    finish(order)
    admin.request("journal-handoff",hand(order,[a]))
    owner.request("warranty-report",claim(order,b),expect=422)
    admin.request("journal-handoff",hand(order,[b]))
    payment=dict(id=order,reference="TEST-"+tag,amount="3000",received_on=day)
    owner.request("journal-payment",payment)
    before=card(order)
    assert before["balance"]==600000 and before["charged"]==900000
    reported=owner.request("warranty-report",claim(order,b))["id"]
    owner.request("warranty-report",claim(order,b),expect=409)
    other=owner.request("warranty-report",claim(order,a))["id"]
    owner.request("warranty-decision",dict(id=other,decision="declined",responsibility="clinic",note="Новая работа"))
    decision=dict(approve(reported),handover_mode="delivery")
    admin.request("warranty-decision",decision,expect=403)
    key=str(uuid.uuid4())
    child=owner.request("warranty-decision",decision,key=key)["order_id"]
    assert owner.request("warranty-decision",decision,key=key)["order_id"]==child
    owner.request("warranty-decision",decision,expect=409)
    redo=card(child)
    assert redo["case_code"]!=before["case_code"] and redo["warranty"] and redo["original_order"]["id"]==order
    assert redo["status"]=="accepted" and len(redo["items"])==1 and redo["total"]==0
    unit=redo["items"][0]
    assert unit["teeth"]=="12" and unit["implant_system"]=="QA-01" and unit["technical_note"]=="Проверить форму"
    task,=jobs(child)
    assert not task["source_ready"] and str(task["item_id"])==unit["id"]
    tech.request("production-start",dict(order_id=child,id=task["id"]),expect=409)
    finish(child)
    assert int(owner.request("order",id=child)["material_costs"][0]["known_cost"])==12500
    visit=admin.request("logistics-new",dict(order_id=child,branch=f["branch"],visit_date=day,kind="delivery",
        contact="Стойка",window_from="08:00",window_to="20:00",item_ids=[unit["id"]]))["id"]
    owner.request("logistics-status",dict(id=visit,status="scheduled",courier="Тестовый курьер"))
    detail=owner.request("logistics-item",id=visit)
    box,=detail["shipments"]
    assert detail["positions"][0]["shipment_id"]==box["id"]
    if detail.get("strict_handoff"):
        owner.request("logistics-shipment-dispatch",dict(id=visit,courier=detail["courier"],shipment_ids=[box["id"]]))
    owner.request("logistics-status",dict(id=visit,status="on_way"))
    confirm=dict(id=visit,status="completed",shipment_ids=[box["id"]])
    owner.request("logistics-status",confirm,expect=422)
    assert not card(child)["handoffs"]
    owner.request("logistics-status",dict(confirm,recipient="Представитель клиники"))
    done=card(child)
    assert done["status"]=="delivered" and done["handed_count"]==1 and done["charged"]==done["balance"]==0
    assert done["handoffs"][0]["id"]==done["items"][0]["handoff_id"]
    owner.request("journal-payment",dict(payment,id=child),expect=409)
    owner.request("issue",dict(id=child,kind="invoice"),expect=409)
    owner.request("document-preview",id=child,kind="act",expect=409)
    owner.request("warranty-report",claim(child,unit["id"]),expect=409)
    assert card(order)==before
    print("OK PR19 · 12 only · separate source, QC and courier delivery, cost 125, original billed 9000 paid 3000 due 6000")
    bridge=create("bridge",["14","15","16"])
    finish(bridge)
    whole,=card(bridge)["items"]
    admin.request("journal-handoff",hand(bridge,[whole["id"]]))
    owner.request("warranty-report",claim(bridge,whole["id"]),expect=422)
    cid=owner.request("warranty-report",claim(bridge,whole["id"],3))["id"]
    replacement=owner.request("warranty-decision",approve(cid))["order_id"]
    body,=card(replacement)["items"]
    assert body["quantity"]==3 and body["kind"]=="bridge" and body["teeth"]=="14 15 16"
    finish(replacement)
    receipt=hand(replacement,[body["id"]])
    assert admin.request("journal-handoff",receipt)["charged"]==0
    admin.request("journal-handoff",receipt,expect=409)
    assert card(replacement)["handed_count"]==1 and card(bridge)["charged"]==1350000
    partial=create("single",["21","22"])
    finish(partial)
    one,two=[i["id"] for i in card(partial)["items"]]
    admin.request("journal-handoff",hand(partial,[one]))
    owner.request("journal-cancel-remainder",dict(id=partial,item_ids=[two],reason="Отмена второго изделия"))
    assert owner.request("order",id=partial)["warranty_item_ids"]==[one]
    owner.request("warranty-report",claim(partial,two),expect=422)
    print("OK PR19 · intact bridge 14 15 16, one receipt, no charge · canceled unit excluded")
    return order,bridge,partial


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
