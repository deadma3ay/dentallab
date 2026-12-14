"""Technician questions, answers and automatic retirement in a disposable lab."""
from datetime import datetime
from zoneinfo import ZoneInfo
from uuid import uuid4
from journal_shift import setup, toggle
from supply_roles import sign_in
from smoke import Client


def fixture(f):
    users={k:sign_in(f[k],f["password"]) for k in ("email","technician","administrator")}
    owner=users["email"]
    admin=users["administrator"]
    scope=dict(clinic=f["clinic"],catalog_id=f["catalog"],doctor_id=f["doctors"][0])
    order=admin.request("journal-create",dict(scope,version=admin.request("journal-quote",**scope)["version"],
        branch=f["branch"],kind="single",source="digital",handover_mode="self",shade="A2",teeth=["11","12"],
        due_on=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()))["id"]
    owner.request("production-source",dict(order_id=order,reference="SCAN-HELP"))
    return users,dict(order=order)


def exercise(f):
    users,ctx=fixture(f)
    owner,tech,admin=(users[k] for k in ("email","technician","administrator"))
    order=ctx["order"]
    peer=Client()
    peer.register("Другой техник",owner.request("invite-technician",{})["token"],f["password"])
    def tasks(user=tech):
        return {t["id"]:t for t in user.request("production-queue",order=order)}
    def notice(user):
        return [r["type"] for r in user.request("notifications")["rows"]
                if r["reference_id"]==order and r["type"].startswith("task_help")]
    def attention():
        return [r for r in owner.request("journal",filter="attention")["rows"] if r["id"]==order]
    a,b=list(tasks())
    base=dict(order_id=order,id=a)
    question="Уточните границу на скане"
    def report():
        t=tasks()[a]
        return dict(base,assignment_revision=t["assignment_revision"],question=question,
            started=bool(t["started_at"]),paused=bool(t["task_paused_at"]),
            last_pause_id=t["pauses"][0]["id"] if t["pauses"] else None)
    ask,reply,dismiss="production-help","production-help-reply","production-help-dismiss"
    initial=report()
    assert not attention()
    owner.request(ask,initial,expect=403)
    admin.request(ask,initial,expect=403)
    peer.request(ask,initial,expect=404)
    tech.request(ask,dict(initial,question="  "),expect=422)
    entry=tech.request(ask,initial)
    assert not tasks()[a]["started_at"] and not tasks()[a]["pauses"]
    assert attention()[0]["help_needed"] and notice(owner)==["task_help"]
    assert not notice(admin) and not notice(peer) and not tasks(peer)
    assert question not in str(admin.request("journal",id=order))
    assert question not in str(admin.request("order",id=order))
    tech.request(ask,initial,expect=409)
    msg=dict(base,help_id=entry["help_id"],answer="Сверьтесь с новой версией")
    tech.request(reply,msg,expect=403)
    owner.request(dismiss,dict(msg,answered=False),expect=403)
    tech.request(dismiss,dict(msg,answered=False))
    owner.request(reply,msg,expect=409)
    assert not attention() and not notice(owner)
    old=tech.request(ask,initial)
    for who in (peer,tech):
        owner.request("production-assign",dict(base,technician_id=who.session()["id"]))
        assert not notice(owner) and "help" not in tasks(who)[a]
    tech.request(ask,initial,expect=409)
    owner.request(reply,dict(msg,help_id=old["help_id"]),expect=409)
    before=report()
    tech.request(ask,before)
    tech.request("production-start",base)
    assert not notice(owner) and not attention()
    tech.request(ask,before,expect=409)
    print("PASS unanswered before start, private scope, withdrawal, reassignment, start and stale form")

    tech.request("production-start",dict(base,id=b))
    key=str(uuid4())
    running=report()
    opened=tech.request(ask,running,key=key)
    assert tech.request(ask,running,key=key)==opened
    pair=tasks()
    assert len(pair[a]["pauses"])==1 and pair[a]["task_paused_at"] and not pair[b]["task_paused_at"]
    assert pair[a]["help"]["question"]==question and "help" not in pair[b]
    assert question not in str(admin.request("journal",id=order))
    assert notice(owner)==["task_help"] and not notice(tech)
    paused=report()
    tech.request(ask,paused,expect=409)
    msg.update(help_id=opened["help_id"])
    admin.request(reply,msg,expect=403)
    owner.request(reply,dict(msg,id=b),expect=409)
    owner.request(reply,dict(msg,answer=""),expect=422)
    key=str(uuid4())
    for _ in range(2):
        owner.request(reply,msg,key=key)
    owner.request(reply,msg,expect=409)
    assert not notice(owner) and not attention() and notice(tech)==["task_help_reply"]
    assert not notice(peer) and not notice(admin)
    t=tasks()[a]
    assert t["help"]["answer"]==msg["answer"] and t["task_paused_at"]
    assert t["elapsed_seconds"]==pair[a]["elapsed_seconds"]
    tech.request(dismiss,dict(msg,answered=False),expect=409)
    tech.request(dismiss,dict(msg,answered=True))
    assert not notice(tech) and tasks()[a]["task_paused_at"]
    print("PASS one pause, sibling running, owner and technician inboxes, replay, no automatic resume")

    next_id=tech.request(ask,paused)["help_id"]
    assert len(tasks()[a]["pauses"])==1
    tech.request("production-task-resume",dict(base,last_pause_id=paused["last_pause_id"]))
    owner.request(reply,dict(msg,help_id=next_id),expect=409)
    assert not notice(owner) and not attention()
    tech.request(ask,paused,expect=409)
    tech.request("production-task-pause",dict(base,last_pause_id=paused["last_pause_id"],reason="Обычная пауза"))
    assert not notice(owner)
    canceled=tech.request(ask,report())["help_id"]
    owner.request(reply,dict(msg,help_id=canceled))
    owner.request("status",dict(id=order,status="canceled"))
    assert not notice(tech) and not notice(owner) and not tasks()
    log=next(t for t in owner.request("order",id=order)["tasks"] if t["id"]==a)
    assert "help" not in log and len(log["help_history"])==6
    assert sum(bool(h["answer"]) for h in log["help_history"])==2
    print("PASS normal pause silent, reuse active pause, resume, cancellation, private history")

    toggle(f["lab"],False)
    order=owner.request("new-order",dict(title="Обычный заказ техника",clinic=f["clinic"],branch=f["branch"],
        source="digital",priority="normal",due_on="2030-01-03",doctor_id=f["doctors"][0],
        items=[dict(catalog_id=f["catalog"],teeth="21",shade="A2",quantity="1")]))["id"]
    owner.request("status",dict(id=order,status="accepted"))
    owner.request("production-source",dict(order_id=order,reference="SCAN-STD"))
    a,=tasks()
    base=dict(order_id=order,id=a)
    tech.request("production-start",base)
    tech.request("production-task-pause",dict(base,reason="Перерыв"),expect=403)
    ref=tech.request(ask,report())["help_id"]
    assert notice(owner)==["task_help"] and tasks()[a]["task_paused_at"]
    owner.request(reply,dict(base,help_id=ref,answer="Новый скан в задании"))
    assert notice(tech)==["task_help_reply"]
    tech.request("production-task-resume",dict(base,last_pause_id=tasks()[a]["pauses"][0]["id"]))
    assert not notice(tech) and "help" not in tasks()[a]
    print("PASS standard order without journal, private owner reply, immediate resume dismisses reply")


def equipment(f):
    from production_equipment import prepare, start
    owner,tech,peer=prepare(f)
    task=lambda:tech.request("production-queue",tag=f["order_tag"])[0]
    other=lambda:peer.request("production-queue",tag=f["other_tag"])[0]
    start(tech,task())
    current=task()
    base=dict(order_id=current["order_id"],id=current["id"],shift_id=current.get("shift_id"))
    request=dict(base,assignment_revision=current["assignment_revision"],question="Можно освободить станок?",
        started=True,paused=False,equipment_version=current["equipment"]["version"])
    tech.request("production-help",dict(request,equipment_version="stale",release_equipment=True),expect=409)
    assert not task()["pauses"] and "help" not in task()
    tech.request("production-help",request)
    paused=task()
    assert paused["equipment"]["held"] and paused["help"] and other()["equipment"]["busy"]
    tech.request("production-task-resume",dict(base,last_pause_id=paused["pauses"][0]["id"],
        equipment_version=paused["equipment"]["version"]))
    current=task()
    tech.request("production-help",dict(request,last_pause_id=paused["pauses"][0]["id"],
        question="На заготовке скол",equipment_version=current["equipment"]["version"],release_equipment=True))
    released=task()
    assert released["equipment"]["retry"] and not released["equipment"]["held"]
    start(peer,other())
    tech.request("production-task-resume",dict(base,last_pause_id=released["pauses"][0]["id"],
        equipment_version=task()["equipment"]["version"]),expect=409)
    assert task()["help"]["question"]=="На заготовке скол" and task()["task_paused_at"]
    assert other()["equipment"]["held"]
    print("PASS stale station, hold by default, explicit release, unsuccessful resume preserves question")


if __name__=="__main__":
    for test in (exercise,equipment):
        f=setup()
        try:
            test(f)
        finally:
            toggle(f["lab"],False)
