"""Portal U02, OR12/13 and PR01. Run only on a fresh synthetic journal pilot."""
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo
import uuid
from journal_shift import setup, toggle
from smoke import Client
from supply_roles import sign_in


def send(f, doctor, lines):
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date()+timedelta(days=3)
    return doctor.request("new-order",dict(title="Заявка на коронки",source="digital",priority="normal",
        branch=f["branch"],items=lines,due_on=day.isoformat()))["id"]


def exercise(f):
    owner,admin,tech=[sign_in(f[k],f["password"]) for k in ("email","administrator","technician")]
    assert owner.session()["lab_id"]==f["lab"] and owner.session()["journal"]
    if "doctor" in f:
        doctor=sign_in(f["doctor"],f["password"])
    else:
        doctor=Client()
        doctor.register("Врач",owner.request("invite",dict(id=f["clinic"],clinic_doctor_id=f["doctors"][0]))["token"],f["password"])
    manual=dict(name="Работа по заявке",teeth="11",shade="A2",quantity=1)
    catalog=dict(catalog_id=f["catalog"],quantity=1,teeth="12",shade="A2")
    order=send(f,doctor,[manual])
    view=lambda: owner.request("order",id=order)
    card=lambda: admin.request("journal",id=order)
    approve=lambda: dict(id=order,status="accepted",intake_version=card()["intake"]["version"])
    assert card()["command"]=="price" and "accepted" not in view()["next"]
    old=approve()
    admin.request("status",old,expect=409)
    fix=dict(id=order,intake_version=old["intake_version"],prices=["4000"],reason="Тариф")
    owner.request("order-price-override",fix)
    owner.request("order-price-override",dict(fix,prices=["100"]),expect=409)
    owner.request("quote",dict(fix,prices=["0"]),expect=409)
    admin.request("status",old,expect=409)
    assert card()["command"]=="accept" and int(view()["total"])==400000
    assert card()["intake"]==view()["intake"] and card()["intake"]["missing_plans"]==1
    admin.request("status",approve())
    assert view()["planned_production"] and not view()["tasks"]
    assert view()["items"][0]["production_state"]=="unplanned" and card()["command"]=="plan"
    for state in ("modeling","production","quality","ready","delivered"):
        owner.request("status",dict(id=order,status=state),expect=409)
    for action in ("operation","timer-start"):
        owner.request(action,dict(id=order),expect=409)
    quality=dict(order_id=order,checked=True)
    owner.request("production-quality",quality,expect=409)
    plan=dict(order_id=order,item_id=str(view()["items"][0]["id"]),
        steps=[dict(name="Подготовка",minutes=10,technician_id=tech.session()["id"])])
    owner.request("production-plan-position",plan)
    owner.request("production-plan-position",plan,expect=409)
    task,=view()["tasks"]
    finish=dict(order_id=order,id=task["id"],minutes=8)
    tech.request("production-finish",finish,expect=409)
    owner.request("production-source",dict(order_id=order,reference="SCAN-TEST"))
    owner.request("production-quality",quality,expect=409)
    tech.request("production-finish",finish)
    assert view()["status"]=="quality"
    owner.request("status",dict(id=order,status="ready"),expect=409)
    owner.request("production-quality",quality)
    assert view()["status"]=="ready" and view()["items"][0]["quality_checked_at"]
    print("PR01 manual plan, source, execution and control required. Stale price and approval rejected.")
    order=send(f,doctor,[catalog])
    ready=approve()
    assert card()["command"]=="accept" and not view()["intake"]["missing_plans"]
    owner.request("production-template",dict(id=f["catalog"],steps=[dict(name="Коронка",minutes=17,
        technician_id=tech.session()["id"])]))
    admin.request("status",ready,expect=409)
    current=approve()
    key=str(uuid.uuid4())
    result=admin.request("status",current,key=key)
    assert admin.request("status",current,key=key)==result
    step,=view()["tasks"]
    assert step["planned_minutes"]==17 and view()["doctor_id"]==f["doctors"][0] and int(view()["total"])==450000
    assert view()["branch"]["id"]==f["branch"] and view()["items"][0]["teeth"]=="12"
    print("U02 one confirmation, no re-entry. Template change caught, one task after repeat.",order)

    order=send(f,doctor,[catalog,manual])
    assert int(view()["total"])==450000 and card()["command"]=="price"
    admin.request("status",approve(),expect=409)
    owner.request("order-price-override",dict(id=order,intake_version=approve()["intake_version"],
        prices=["4500","800"],reason="Дополнение заявки"))
    admin.request("status",approve())
    task,=view()["tasks"]
    owner.request("production-source",dict(order_id=order,reference="SCAN-TEST"))
    tech.request("production-finish",dict(id=task["id"],order_id=order,minutes=17))
    owner.request("production-quality",dict(order_id=order,item_id=str(task["item_id"]),checked=True))
    assert card()["command"]=="plan" and view()["status"]=="production"
    owner.request("production-quality",dict(order_id=order,checked=True),expect=409)
    owner.request("status",dict(id=order,status="ready"),expect=409)
    print("Partial route and one unpriced line cannot hide behind a nonzero order total or a completed first item")


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
