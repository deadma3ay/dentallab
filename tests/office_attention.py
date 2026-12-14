"""Ordinary order queues with synthetic staff, dates and technician question."""
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo

from journal_shift import setup, toggle
from smoke import Client, owner_token
from supply_roles import sign_in


def create(owner,f,title,day,extra=()):
    return owner.request("new-order",dict(title=title,clinic=f["clinic"],branch=f["branch"],
        source="digital",priority="normal",due_on=day,doctor_id=f["doctors"][0],
        items=[dict(catalog_id=f["catalog"],teeth="21",shade="A2",quantity="1"),*extra]))["id"]


def fixture(f):
    toggle(f["lab"],False)
    users={k:sign_in(f[k],f["password"]) for k in ("email","technician","administrator")}
    owner,tech=users["email"],users["technician"]
    today=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date()
    later=(today+timedelta(days=3)).isoformat()
    second=owner.request("catalog-item",dict(name="Коронка",sku="SECOND",unit="шт.",price="4700"))["id"]
    owner.request("production-template",dict(id=second,steps=[
        dict(name="Изготовить коронку",assignee="Юлия",minutes=12)]))
    order=create(owner,f,"Коронка для примерки",today.isoformat(),
        [dict(catalog_id=second,teeth="22",shade="A2",quantity="1")])
    owner.request("status",dict(id=order,status="accepted"))
    owner.request("production-source",dict(order_id=order,reference="SCAN-STD"))
    task,=tech.request("production-queue",order=order)
    question="Какой скан использовать для коронки?"
    report=tech.request("production-help",dict(id=task["id"],order_id=order,
        assignment_revision=task["assignment_revision"],question=question,started=False,paused=False))
    intake=create(owner,f,"Новая заявка",later)
    return users,dict(order=order,task=task["id"],help=report["help_id"],question=question,intake=intake,later=later)


def exercise():
    f=setup()
    users,ctx=fixture(f)
    owner,admin=users["email"],users["administrator"]
    order=ctx["order"]
    def queue(user=owner,status="attention",**params):
        return user.request("orders",status=status,**params)
    def ids(result):
        return [r["id"] for r in result["rows"]]
    assert ids(queue())==[order,ctx["intake"]]
    assert ids(queue(admin))==[ctx["intake"]]
    assert ids(queue(admin,"today"))==[order]
    assert queue(status="today")["rows"][0]["today_reason"]=="due"
    assert queue()["rows"][0]["office_action"]=="help"
    assert queue(admin)["rows"][0]["office_action"]=="intake"
    for who in (owner,admin):
        for mode in ("active","all","new","attention"):
            result,=queue(who,mode,q="заявка")["rows"]
            assert result["office_action"]=="intake" and not {"draft_ready","lab_id"}&result.keys()
        for mode in ("active","all","work","today"):
            result,=queue(who,mode,q="примерки")["rows"]
            assert result["office_action"]==("help" if who is owner else None)
            assert {t["assignee"]:t["item_teeth"] for t in result["team"]}=={"Техник смены":"21","Юлия":"22"}
    for mode in ("active","all","today","attention"):
        assert ctx["question"] not in str(queue(status=mode))
        assert "help_needed" not in str(queue(admin,mode))
        assert ctx["question"] not in str(queue(admin,mode))
    clinic=Client()
    clinic.register("Клиника",owner.request("invite",dict(id=f["clinic"]))["token"],f["password"])
    for mode in ("today","attention"):
        clinic.request("orders",status=mode,expect=403)
    public=clinic.request("orders")["rows"]
    assert public and all(not {"help_needed","office_action","team","lab_id","draft_ready"}&r.keys() for r in public)
    other=Client()
    other.register("Другая лаборатория",owner_token(),f["password"])
    assert queue(other)["count"]==queue(other,"today")["count"]==0
    print("PASS owner, office, clinic, other lab and local deadline",flush=True)

    worker=next(w["worker"] for w in owner.request("orders",worker_options=1) if w["name"]=="Техник смены")
    assert ids(queue(worker=worker,q="примерки"))==[order]
    assert queue(worker=worker,q="заявка")["count"]==0
    for i in range(20):
        create(owner,f,"Работа "+str(i+1),ctx["later"])
    first,second=queue(),queue(page=2)
    assert first["count"]==second["count"]==22 and ids(first)[0]==order
    assert len(ids(first))==20 and len(set(ids(first)+ids(second)))==22
    assert queue(page=3)["count"]==22 and not ids(queue(page=3))
    assert queue(admin)["count"]==21 and queue(status="today")["count"]==1
    assert {r["id"]:r["office_action"] for r in queue(status="active",page=2)["rows"]}=={
        order:"help",ctx["intake"]:"intake"}
    owner.request("production-help-reply",dict(id=ctx["task"],order_id=order,
        help_id=ctx["help"],answer="Используйте последний скан"))
    assert queue()["count"]==21 and queue(worker=worker)["count"]==0
    assert not queue(status="today")["rows"][0]["help_needed"]
    assert queue(status="work")["rows"][0]["office_action"] is None
    assert ids(queue(admin,"all",q="тЕХНИК СМЕНЫ"))==[order]
    assert not clinic.request("orders",q="Техник смены")["count"]
    owner.request("status",dict(id=order,status="canceled"))
    assert not queue(admin,"all",q="Техник смены")["count"]
    assert ids(queue(admin,"all",q="для примерки"))==[order]
    assert queue(status="all",q="для примерки")["rows"][0]["office_action"] is None
    assert queue(status="today")["count"]==0
    print("PASS action priority across pages, worker + query, reply and cancellation",flush=True)


if __name__=="__main__":
    exercise()
