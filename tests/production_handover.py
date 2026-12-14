"""Shift handover in the v3 journal. All accounts and orders are synthetic."""
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime
from uuid import uuid4

from journal_shift import setup, toggle
from production_dispatch import seed, create
from production_lots import receive
from supply_roles import sign_in


def prepare(f, stock=False):
    owner,(one,two),ids,_=seed(f)
    job=dict(f["job"],technician_id=ids[0])
    if stock:
        material=owner.request("material",dict(name="Цирконий",sku="Z-HAND",unit="г",minimum=0,target=0))["id"]
        receive(owner,material,"HAND","3","10")
        job.update(material_id=material,quantity="2")
        f["material"]=material
    owner.request("production-template",dict(id=f["catalog"],steps=[job]))
    order=create(f,owner,["11"])
    f.update(order=order["id"],tag=order["case_code"],ids=ids)
    owner.request("production-source",dict(order_id=order["id"],reference="QA-"+order["case_code"]))
    task=one.request("production-queue",order=f["order"])[0]
    cmd=dict(id=task["id"],order_id=f["order"])
    one.request("production-start",dict(cmd,start_version=task["start_version"]))
    return owner,one,two,cmd


def exercise(f):
    owner,a,b,cmd=prepare(f,True)
    first,second=f["ids"]
    admin=sign_in(f["administrator"],f["password"])
    action="production-shift"
    inbox="production-shifts"
    def queue(actor):
        return actor.request("production-queue",order=f["order"])
    def shift(actor,decision,**kwargs):
        return actor.request(action,dict(cmd,decision=decision,**kwargs))
    def stock():
        return owner.request("material",id=f["material"])
    t=queue(a)[0]
    def active_people():
        return {r["name"]:r["worker"] for r in admin.request("orders",worker_options="1")}
    def load():
        return {r["name"]:r for r in admin.request("orders",workload="1")}
    def matches(worker,state):
        return f["order"] in {r["id"] for r in admin.request("journal",filter="all",worker=worker,assignment=state)["rows"]}
    original=active_people()["Техник смены"]
    before=load()
    assert before["Техник смены"]["current_step"]=="№ "+str(t["number"])+" · "+t["name"]
    assert before["Техник смены"]["current_id"]==before["Техник смены"]["nearest_id"]==f["order"]
    assert before["Техник Б"]["current_id"] is None and before["Техник Б"]["nearest_id"] is None
    assert before["Техник Б"]["tasks"]==0 and not before["Техник Б"]["current_step"]
    assert matches(original,"started")
    revision=t["assignment_revision"]
    assert t["shift_options"]==[dict(id=second,name="Техник Б")]
    assert not queue(b) and not b.request(inbox)
    admin.request(inbox,expect=403)
    admin.request(action,cmd,expect=403)
    proposal=dict(cmd,decision="offer",revision=revision,percent="40",to_id=second,note="Закончить край")
    b.request(action,proposal,expect=403)
    a.request(action,dict(proposal,to_id=first),expect=409)
    a.request(action,dict(proposal,to_id=str(uuid4())),expect=409)
    a.request(action,dict(proposal,percent=100),expect=422)
    a.request(action,dict(proposal,note=""),expect=422)
    key=str(uuid4())
    offered=a.request(action,proposal,key=key)
    assert a.request(action,proposal,key=key)==offered
    owner.request(action,proposal,expect=409)
    assert not queue(b) and not a.request(inbox) and not b.request(inbox,order=str(uuid4()))
    offer=offered["offer"]
    view=b.request(inbox,order=f["order"])[0]
    assert view["offer"]==offer and view["remaining"]==6000 and view["share_bp"]==4000
    assert not set(view)&{"price","rate_id","technician_id","source_snapshot","billing_rate","amount"}
    assert any(r["type"]=="shift_offer" for r in b.request("notifications")["rows"])
    accept=dict(cmd,decision="accept",offer=offer)
    a.request(action,accept,expect=403)
    owner.request(action,accept,expect=403)
    a.request("production-finish",dict(cmd,quantity="1"),expect=409)
    b.request(action,dict(accept,decision="decline"),expect=422)
    shift(b,"decline",offer=offer,response="Занят до конца смены")
    assert not b.request(inbox) and not any(r["type"]=="shift_offer" for r in b.request("notifications")["rows"])
    assert queue(a)[0]["shifts"][0]["response"]=="Занят до конца смены"
    replacement=owner.request(action,proposal)["offer"]
    b.request(action,accept,expect=409)
    shift(a,"withdraw",offer=replacement)
    a.request("production-task-pause",dict(cmd,reason="Ожидание смены"))
    initial=queue(a)[0]
    assert initial["task_paused_at"]
    assert matches(original,"paused") and not matches(original,"started")
    paused=load()["Техник смены"]
    assert not paused["current_step"] and paused["paused"]==1
    offer=a.request(action,proposal)["offer"]
    assert b.request(inbox)[0]["resume"]
    accept.update(offer=offer)
    owner.request("production-pause",dict(id=f["order"],reason="Перерыв"))
    b.request(action,accept,expect=409)
    owner.request("production-resume",dict(id=f["order"]))
    key=str(uuid4())
    saved=b.request(action,accept,key=key)
    assert b.request(action,accept,key=key)==saved
    b.request(action,accept,expect=409)
    after=queue(b)[0]
    assert not matches(original,"started") and not matches(original,"paused")
    assert matches(active_people()["Техник Б"],"started")
    changed=load()
    assert changed["Техник смены"]["tasks"]==0
    assert changed["Техник Б"]["current_step"]==before["Техник смены"]["current_step"]
    print("Workload OK. Paused task and single transfer to the second technician")
    print("Office sees the active technician before and after shift acceptance and the intervening pause")
    history=after["shifts"]
    assert not after["task_paused_at"]
    ended=after["pauses"][0]["ended_at"]
    cut=history[-1]["resolved_at"]
    assert datetime.fromisoformat(ended)==datetime.fromisoformat(cut),(ended,cut)
    assert history[-1]["seconds"]==initial["elapsed_seconds"] and after["shift_id"]==offer
    assert after["shift_allocated"]==4000 and after["started_at"]==initial["started_at"]
    assert not queue(a) and not b.request(inbox)
    assert stock()["reserved"]==2000 and stock()["stock"]==3000
    assert not owner.request("piecework")["rows"]
    a.request("production-finish",dict(cmd,quantity="1"),expect=404)
    owner.request("production-finish",dict(cmd,quantity="1"),expect=409)
    b.request(action,dict(proposal,revision=revision+1,percent=60,to_id=first),expect=422)
    again=b.request(action,dict(proposal,revision=revision+1,percent=30,to_id=first))["offer"]
    accept.update(offer=again)
    # Different request IDs race for the same transfer. Exactly one changes custody.
    def take(_):
        try:
            a.request(action,accept)
            return True
        except AssertionError as error:
            assert error.args[0][2]==409,error
            return False
    with ThreadPoolExecutor(max_workers=2) as pool:
        assert sum(pool.map(take,range(2)))==1
    current=queue(a)[0]
    assert current["shift_allocated"]==7000 and current["shift_id"]==again
    assert current["shifts"][-1]["since"]==history[-1]["resolved_at"]
    a.request(action,proposal,expect=409)
    finish=dict(cmd,quantity="1.5")
    a.request("production-finish",finish,expect=409)
    finish.update(shift_id=again)
    a.request("production-finish",dict(finish,contributors=[dict(technician_id=second,percent=10)]),expect=422)
    key=str(uuid4())
    done=a.request("production-finish",finish,key=key)
    assert a.request("production-finish",finish,key=key)==done
    assert done["work"]==dict(amount=24500,review=True)
    assert not queue(a) and not queue(b)
    rows=owner.request("piecework")["rows"]
    assert len(rows)==2 and all(r["review_required"] and not r["sheet_id"] for r in rows)
    assert {r["technician_id"]:r["share_bp"] for r in rows}=={first:7000,second:3000}
    assert [r["amount"] for r in b.request("piecework")["rows"]]==[10500]
    assert stock()["stock"]==1500 and stock()["reserved"]==0
    assert owner.request("journal",id=f["order"])["total"]==450000
    print("Shift OK. Offer, decline, withdraw, paused and overlapping order pause, race, stale A-B-A, 245 + 105, one 1.5 g write-off, 4500 unchanged.")


    # Repeat through the scanner. Access is checked again on acceptance,
    # and accepted work keeps its rate when the next shift gets a new rate.
    code=f["scan"]["work_code_id"]
    def rate(tech,allowed,amount):
        rates=owner.request("piecework-settings")["rates"]
        revision=max(int(row["id"]) for row in rates if row["work_code_id"]==code and row["technician_id"]==tech)
        owner.request("piecework-rate",dict(technician_id=tech,work_code_id=code,allowed=allowed,revision=revision,
            category="Полировка",amount=amount,valid_from=f["today"]))
    def start_next(job,teeth):
        owner.request("production-template",dict(id=f["catalog"],steps=[job]))
        order=create(f,owner,[teeth])
        f["order"]=order["id"]
        owner.request("production-source",dict(order_id=f["order"],reference="QA-"+order["case_code"]))
        task=a.request("production-queue",tag=order["case_code"])[0]
        cmd.update(id=task["id"],order_id=f["order"])
        a.request("production-start",dict(cmd,start_version=task["start_version"],tag=order["case_code"]))
        return queue(a)[0]["assignment_revision"]
    revision=start_next(f["scan"],"14")
    offer=shift(a,"offer",to_id=second,percent="20",revision=revision,note="Проверить поверхность")["offer"]
    rate(second,False,0)
    b.request(action,dict(cmd,decision="accept",offer=offer),expect=409)
    assert not queue(b) and queue(a)[0]["shift_pending"]==offer
    rate(second,True,500)
    rate(first,True,400)
    b.request(action,dict(cmd,decision="accept",offer=offer),expect=409)
    shift(owner,"withdraw",offer=offer)
    offer=shift(owner,"offer",to_id=second,percent=20,revision=revision,note="Проверить поверхность")["offer"]
    shift(b,"accept",offer=offer)
    rate(first,True,700)
    assert not queue(a) and not queue(b)[0]["crew"]
    b.request("production-finish",dict(cmd,shift_id=offer))
    split=[r for r in owner.request("piecework")["rows"] if r["task_id"]==cmd["id"]]
    assert len(split)==2 and {r["technician_id"]:r["amount"] for r in split}=={first:8000,second:40000},split
    review=dict(task_id=cmd["id"],accepted=True,reason="Работа подтверждена обоими техниками")
    b.request("piecework-review",review,expect=403)
    owner.request("piecework-review",review)
    owner.request("piecework-review",review,expect=409)
    revision=start_next(dict(name="Проверка модели",minutes=10,technician_id=first),"15")
    offer=shift(a,"offer",to_id=second,revision=revision,note="Проверить модель")["offer"]
    assert b.request(inbox)[0]["share_bp"] is None
    shift(b,"accept",offer=offer)
    assert "work" not in b.request("production-finish",dict(cmd,shift_id=offer))
    assert not any(r["task_id"]==cmd["id"] for r in owner.request("piecework")["rows"])
    revision=start_next(f["scan"],"16")
    offer=shift(a,"offer",to_id=second,percent=10,revision=revision,note="Проверить модель")["offer"]
    owner.request("status",dict(id=f["order"],status="canceled"))
    assert not b.request(inbox) and not queue(a) and not queue(b)
    b.request(action,dict(cmd,decision="accept",offer=offer),expect=409)
    print("Shift variants OK. Scanner, revoked permission, changed rate, frozen 80 + 400, single review, non-piecework, cancellation.")


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
