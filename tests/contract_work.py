"""An external service completes one item only after a recorded delivery. No messages or files leave the lab."""
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo
from uuid import uuid4
from journal_shift import setup, toggle
from manufacturing import prepare
from supply_roles import sign_in


def supplier(owner):
    return owner.request("supplier",dict(name="Центр фрезеровки",email="qa@example.test"))["id"]


def fixture():
    f=setup()
    users={k:sign_in(f[k],f["password"]) for k in ("email","administrator","technician")}
    return users,dict(prepare(f,users["email"],users["technician"]),supplier=supplier(users["email"]))


def day(n=0):
    return (datetime.now(ZoneInfo("Asia/Yekaterinburg")).date()+timedelta(days=n)).isoformat()


def command(t):
    return dict(id=t["id"],order_id=t["order_id"],contract_revision=t["contract_revision"],
        assignment_revision=t["assignment_revision"],material_revision=t["material_revision"],
        start_version=t["start_version"],job_id=t.get("contract",{}).get("id"))


def place(t,vendor):
    return dict(command(t),supplier_id=vendor,due_on=day(1),planned="850",reference="CAM-123",
        model_ref="Модель 1",confirmed=True)


def receive(t):
    return dict(command(t),actual="800",receipt="Акт 1",confirmed=True)


def exercise(f):
    owner,admin,tech=[sign_in(f[k],f["password"]) for k in ("email","administrator","technician")]
    vendor=supplier(owner)
    ids=prepare(f,owner,tech)
    order=ids["order"]
    stock=lambda:owner.request("material",id=ids["material"])
    detail=lambda:owner.request("order",id=order)
    queue=lambda:owner.request("production-queue",order=order)
    first,second=queue()
    task=lambda:next(t for t in detail()["tasks"] if t["id"]==first["id"])
    req=place(first,vendor)
    admin.request("contract-place",req,expect=403)
    tech.request("contract-place",req,expect=403)
    owner.request("contract-place",dict(req,confirmed=False),expect=422)
    owner.request("contract-place",dict(req,due_on=day(-1)),expect=422)
    assert stock()["reserved"]==2000
    owner.request("contract-place",req)
    job=task()
    assert job["outsourced"] and not job["material_id"] and job["contract"]["supplier_name"]=="Центр фрезеровки"
    assert stock()["reserved"]==1000 and stock()["stock"]==5000
    assert detail()["costs"]["categories"]["contractor"]["planned"]==85000
    assert all(t["id"]!=first["id"] for t in tech.request("production-queue",order=order))
    owner.request("status",dict(id=order,status="canceled",reason="Тест"),expect=409)
    snapshot=owner.request("document-preview",id=order,kind="work_order")["snapshot"]
    assert snapshot["operations"][0]["planned_minutes"] is None and snapshot["operations"][0]["assignee"]=="Подрядчик"
    assert "CAM-123" not in str(snapshot) and "Центр фрезеровки" not in str(snapshot)
    owner.request("contract-place",req,expect=409)
    owner.request("production-start",command(job),expect=409)
    owner.request("production-finish",dict(command(job),minutes=1),expect=409)
    owner.request("production-quality",dict(order_id=order,item_id=job["item_id"],checked=True),expect=409)
    owner.request("order-cost-void",dict(id=order,entry_id=job["contract"]["cost_id"],reason="Тест"),expect=409)
    owner.request("contract-cancel",dict(command(job),reason="Переделать на месте"))
    assert stock()["reserved"]==2000 and not task()["outsourced"] and task()["technician_id"]==tech.session()["id"]
    assert detail()["costs"]["entries"][0]["voided_at"]
    owner.request("contract-place",place(task(),vendor))
    current=task()
    assert len(current["contract_history"])==1
    owner.request("contract-receive",receive(job),expect=409)
    owner.request("contract-receive",dict(receive(current),confirmed=False),expect=422)
    owner.request("contract-receive",receive(current))
    owner.request("contract-receive",receive(current),expect=409)
    final=task()
    assert final["finished_at"] and not final["started_at"] and final["actual_minutes"] is None
    assert final["contract"]["actual"]==80000 and stock()["stock"]==5000 and stock()["reserved"]==1000
    card=detail()
    assert len(card["operations"])==1 and int(card["operations"][0]["minutes"])==0
    assert int(card["total"])==900000 and card["costs"]["categories"]["contractor"]["actual"]==80000
    assert card["status"]=="production"
    tech.request("production-finish",dict(order_id=order,id=second["id"],minutes=8,quantity="1",
        lot_usage=[dict(lot_id=next(l["id"] for l in stock()["lots"] if l["label"]=="Z-A"),quantity="1")]))
    assert detail()["status"]=="quality" and stock()["stock"]==4000
    print("OK: contractor, authorization, stock release and restore, cancellation, receipt, no fake work or extra billing")

    tag=uuid4().hex[:6]
    catalog=owner.request("catalog-item",dict(name="Мост "+tag,sku="X-"+tag,unit="шт.",price="4500"))["id"]
    external=dict(name="Фрезеровка",outsourced=True,days=2)
    owner.request("production-template",dict(id=catalog,steps=[dict(external,material_id=ids["material"])]),expect=422)
    owner.request("production-template",dict(id=catalog,steps=[
        dict(name="Модель",technician_id=tech.session()["id"],minutes=15),external]))
    scope=dict(clinic=f["clinic"],catalog_id=catalog,doctor_id=f["doctors"][0])
    quote=owner.request("journal-quote",**scope)
    work=dict(catalog_id=catalog,teeth=["11"],kind="single",input_kinds=["digital"],shade="A2",version=quote["version"])
    preview=owner.request("journal-practice",dict(scope,branch=f["branch"],works=[work]))
    assert preview["tasks"][1]["days"]==2 and preview["minutes"]==15
    order=owner.request("journal-create",dict(scope,branch=f["branch"],version=quote["version"],kind="single",
        handover_mode="self",due_on=day(3),teeth=["11"],shade="A2",input_kinds=["digital"]))["id"]
    owner.request("production-source",dict(order_id=order,reference="SCAN-"+tag))
    model,remote=detail()["tasks"]
    assert remote["outsourced"] and remote["planned_minutes"]==2880
    owner.request("contract-place",place(remote,vendor),expect=409)
    tech.request("production-finish",dict(order_id=order,id=model["id"],minutes=10))
    owner.request("contract-place",place(detail()["tasks"][1],vendor))
    owner.request("contract-receive",receive(detail()["tasks"][1]))
    assert detail()["status"]=="quality" and int(detail()["total"])==450000
    item=owner.request("journal",id=order)["items"][0]
    owner.request("production-rework",dict(order_id=order,item_id=item["id"],review_task=item["review_task"],
        checked_at=item["quality_checked_at"],review_version=item["review_version"],reason="Повтор",step_id=remote["id"]))
    repeat=detail()["tasks"][-1]
    assert repeat["outsourced"] and not repeat.get("contract") and not repeat["finished_at"]
    assert len(detail()["costs"]["entries"])==1 and detail()["status"]=="production"
    owner.request("contract-place",dict(place(repeat,vendor),planned="0"))
    owner.request("contract-receive",dict(receive(detail()["tasks"][-1]),actual="0"))
    item=owner.request("journal",id=order)["items"][0]
    owner.request("production-quality",dict(order_id=order,checked=True,item_id=item["id"],
        review_tasks={item["id"]:item["review_task"]},review_versions={item["id"]:item["review_version"]}))
    assert detail()["status"]=="ready" and detail()["costs"]["categories"]["contractor"]["actual"]==80000
    print("OK: catalog lead time, dependencies, external rework and new quality approval")


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
