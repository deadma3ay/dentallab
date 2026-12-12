"""Two synthetic jobs share one workstation. Run using tests/v3_blockers.py."""
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime
from uuid import uuid4

from journal_shift import setup, toggle
from production_dispatch import seed, create


def start(actor,t,key=None,expect=200):
    return actor.request("production-start",dict(order_id=t["order_id"],id=t["id"],
        start_version=t["start_version"],tag=t["case_code"]),key=key,expect=expect)


def configure(owner,f,name):
    rules=[dict(code=f["job"]["work_code_id"],station=name,automatic=False),
           dict(code=f["scan"]["work_code_id"],station="фрезер 1",automatic=False)]
    cfg=f["config"]
    cfg["revision"]=owner.request("journal-calendar-save",dict(cfg,rules=rules))["revision"]


def prepare(f):
    owner,(a,b),ids,config=seed(f)
    f.update(ids=ids,config=config)
    configure(owner,f,"Фрезер 1")
    for field,tooth,step in [("order","11",dict(f["job"],technician_id=ids[0])),("other","12",f["scan"])]:
        owner.request("production-template",dict(id=f["catalog"],steps=[dict(step,equipment_cost_hour="3600")]))
        order=create(f,owner,[tooth])
        owner.request("production-source",dict(order_id=order["id"],reference="QA-"+order["case_code"]))
        f[field]=order["id"]
        f[field+"_tag"]=order["case_code"]
    return owner,a,b


def exercise(f, first_kind=None):
    owner,a,b=prepare(f)
    # Keep each query bound to its original account when the race winner changes.
    def assigned(actor=a):
        return actor.request("production-queue",tag=f["order_tag"])[0]
    def by_tag(actor=b):
        return actor.request("production-queue",tag=f["other_tag"])[0]
    x,y=assigned(),by_tag()
    assert x["equipment"]["name"]=="Фрезер 1" and y["equipment"]["name"]=="фрезер 1"
    assert not x["equipment"]["busy"] and not y["equipment"]["busy"]
    def cmd(t,**kw):
        return dict(order_id=t["order_id"],id=t["id"],equipment_version=t["equipment"]["version"],
            shift_id=t.get("shift_id"),**kw)
    configure(owner,f,"Фрезер 2")
    start(a,x,expect=409)
    configure(owner,f,"Фрезер 1")
    a.request("production-finish",dict(cmd(x),minutes=1,start_version=x["start_version"]),expect=409)
    def race(pair):
        actor,t=pair
        key=str(uuid4())
        try:
            result=start(actor,t,key)
        except AssertionError as error:
            assert error.args[0][2]==409,error
            return False
        assert result==start(actor,t,key)
        return True
    if first_kind is None:
        with ThreadPoolExecutor(max_workers=2) as pool:
            won=list(pool.map(race,[(a,x),(b,y)]))
    elif first_kind=="scan":
        won=list(reversed([race((b,y)),race((a,x))]))
        assert won==[False,True]
    else:
        assert first_kind=="assigned"
        won=[race((a,x)),race((b,y))]
        assert won==[True,False]
    assert sum(won)==1
    if not won[0]:
        a,b=b,a
        assigned,by_tag=by_tag,assigned
    first,other=assigned(),by_tag()
    assert first["equipment"]["held"] and not first["equipment"]["busy"]
    assert other["equipment"]["busy"] and not other["equipment"]["history"] and not other["started_at"]
    assert "equipment_cost_hour" not in first
    if other["work_dispatch"]=="scan":
        assert not other["technician_id"]
    assert first["started_at"]==first["equipment"]["history"][0]["started_at"]
    equip="production-equipment"
    pause="production-task-pause"
    resume="production-task-resume"
    finish="production-finish"
    b.request(equip,cmd(first,decision="release"),expect=404)
    a.request(pause,cmd(first,reason="Ожидание"))
    waiting=assigned()
    assert waiting["equipment"]["held"] and waiting["task_paused_at"]
    start(b,other,expect=409)
    owner.request("production-pause",dict(id=first["order_id"],reason="Перерыв"))
    owner.request("production-resume",dict(id=first["order_id"]))
    assert assigned()["equipment"]["version"]==first["equipment"]["version"]
    a.request(resume,cmd(waiting,last_pause_id=waiting["pauses"][0]["id"]))
    a.request(pause,cmd(waiting,last_pause_id=waiting["pauses"][0]["id"],reason="Смена",release_equipment=True))
    waiting=assigned()
    assert waiting["equipment"]["retry"] and not waiting["equipment"]["held"]
    start(b,other)
    second=by_tag()
    assert second["equipment"]["held"]
    a.request(resume,cmd(waiting,last_pause_id=waiting["pauses"][0]["id"]),expect=409)
    still=assigned()
    assert still["task_paused_at"]==waiting["task_paused_at"] and still["equipment"]["busy"]
    offer=a.request("production-shift",dict(id=first["id"],order_id=first["order_id"],decision="offer",
        revision=first["assignment_revision"],note="Продолжить работу",percent=40,to_id=second["technician_id"]))["offer"]
    accept=dict(id=first["id"],order_id=first["order_id"],decision="accept",offer=offer)
    b.request("production-shift",accept,expect=409)
    assert assigned()["shift_pending"]==offer and not assigned()["equipment"]["held"]
    key=str(uuid4())
    free=cmd(second,decision="release")
    assert b.request(equip,free,key=key)==b.request(equip,free,key=key)
    b.request(equip,free,expect=409)
    b.request("production-shift",accept)
    transferred=b.request("production-queue",order=first["order_id"])[0]
    eq=transferred["equipment"]
    assert eq["held"] and eq["history"][0]["start_kind"]=="shift" and eq["history"][0]["started_at"]==transferred["shift_since"]
    b.request(equip,cmd(by_tag(),decision="take"),expect=409)
    b.request(finish,cmd(transferred,minutes=45))
    saved=owner.request("order",id=first["order_id"])
    item=saved["tasks"][0]
    assert item["equipment"]["history"][0]["ended_at"]==item["finished_at"] and len(item["equipment"]["history"])==2
    periods=sum((datetime.fromisoformat(r["ended_at"])-datetime.fromisoformat(r["started_at"])).total_seconds()
                for r in item["equipment"]["history"])
    assert int(periods)==item["equipment_seconds"] and item["actual_minutes"]==45
    assert int(saved["costs"]["categories"]["equipment"]["actual"])==int(periods)*100
    assert saved["total"]==450000
    b.request(equip,cmd(by_tag(),decision="take"))
    b.request(equip,free,expect=409)
    assert by_tag()["equipment"]["held"]
    owner.request("status",dict(id=second["order_id"],status="canceled"))
    canceled=owner.request("order",id=second["order_id"])["tasks"][0]["equipment"]
    assert not canceled["held"] and canceled["history"][0]["end_kind"]=="cancel"
    print("Equipment OK. Two codes one station, assignment and scan race, stale rule and release, hold, retry, shift rollback, interval cost independent of 45 manual minutes, finish and cancel.")


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
