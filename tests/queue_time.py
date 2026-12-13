"""Only on the isolated PostgreSQL fixture. No timers in a user lab are modified."""
import os
import subprocess
import uuid
from concurrent.futures import ThreadPoolExecutor
from journal_shift import setup, toggle
from production_handover import prepare
from smoke import Client, ORIGIN, owner_token
from supply_roles import sign_in


def advance_active_clock(task, seconds):
    assert ORIGIN=="https://dental.invalid" and os.environ["PGHOST"].startswith("/tmp/dental-check-")
    assert str(uuid.UUID(task))==task and 0<seconds<3600
    code="""require 'server/core.php';
        $db=db();
        if (!str_starts_with($db->query("SHOW unix_socket_directories")->fetchColumn(),'/tmp/dental-check-')) exit(2);
        $n=query($db,"UPDATE production_tasks SET started_at=started_at-make_interval(secs=>?::integer)
            WHERE id=? AND started_at IS NOT NULL AND finished_at IS NULL",[$argv[1],$argv[2]])->rowCount();
        if ($n!==1) exit(3);"""
    subprocess.run(["php8.5","-r",code,str(seconds),task],check=True)


def fixture(f):
    owner,tech,other,cmd=prepare(f)
    advance_active_clock(cmd["id"],1500)
    return owner,tech,other,cmd


def exercise(f):
    owner,tech,other,cmd=fixture(f)
    admin=sign_in(f["administrator"],f["password"])
    action="production-time-estimate"
    order=f["order"]
    def queue(actor,**args):
        return actor.request("production-queue",order=order,**args)
    def current():
        return queue(tech)[0]
    def data(t,minutes=10):
        return dict(cmd,order_paused=t["order_paused"],task_paused_at=t["task_paused_at"],
            last_pause_id=(t["pauses"] or [{}])[0].get("id"),revision=(t["time_estimate"] or {}).get("revision",0),
            minutes=minutes,reason="Дополнительная обработка")
    def forecast():
        draft=dict(clinic=f["clinic"],branch=f["branch"],handover_mode="self",
            works=[dict(catalog_id=f["catalog"],kind="single",quantity=1,input_kinds=["digital"])])
        return admin.request("journal-forecast",draft)
    t,=queue(tech,needs_estimate="1")
    assert t["elapsed_seconds"]>=1500 and t["planned_minutes"]==20 and t["time_estimate"] is None
    assert "№ "+str(t["number"]) in forecast()["reason"]
    assert queue(other,needs_estimate="1")==[]
    row=data(t)
    admin.request(action,row,expect=403)
    other.request(action,row,expect=404)
    foreign=Client()
    foreign.register("Other lab",owner_token(),f["password"])
    foreign.request(action,row,expect=404)
    for invalid in [0,-5,1.3,481,True]:
        tech.request(action,dict(row,minutes=invalid),expect=422)
    tech.request(action,dict(row,reason=" "),expect=422)
    pause=tech.request("production-task-pause",dict(cmd,reason="Сверка материала"))
    tech.request(action,row,expect=409)
    frozen=current()
    row=data(frozen)
    key=str(uuid.uuid4())
    saved=tech.request(action,row,key=key)
    assert tech.request(action,row,key=key)==saved and saved["revision"]==1
    owner.request(action,row,expect=409)
    assert not queue(owner,needs_estimate="1")
    assert not queue(tech,needs_estimate="1")
    projected=forecast()
    assert projected["stages"][0]["start"].endswith("T08:10"),projected
    assert projected["ready_at"].endswith("T08:35"),projected
    owner.request("production-pause",dict(id=order,reason="До ответа"))
    assert forecast()["ready_at"]==projected["ready_at"]
    owner.request("production-resume",dict(id=order))
    latest=current()
    assert latest["time_estimate"]["elapsed_seconds"]==latest["elapsed_seconds"]==frozen["elapsed_seconds"]
    assert not {"billing_rate","estimate_history","labor_cost_hour"}&latest.keys()
    tech.request("production-task-resume",dict(cmd,last_pause_id=pause["pause_id"]))
    owner.request(action,data(latest,5),expect=409)
    advance_active_clock(cmd["id"],120)
    assert forecast()["stages"][0]["start"].endswith("T08:08")
    advance_active_clock(cmd["id"],510)
    assert "reason" in forecast() and len(queue(owner,needs_estimate="1"))==1
    snapshot=current()
    def revise(actor,minutes):
        try:
            return actor.request(action,data(snapshot,minutes))["revision"]
        except AssertionError as error:
            if "409" not in str(error):
                raise
            return "stale"
    with ThreadPoolExecutor(max_workers=2) as pool:
        a,b=[pool.submit(revise,who,m) for who,m in [(tech,12),(owner,18)]]
        assert {a.result(),b.result()}=={2,"stale"}
    t=current()
    assert t["time_estimate"]["revision"]==2
    assert forecast()["stages"][0]["start"].endswith("T08:"+str(t["time_estimate"]["minutes"]))
    assert t["planned_minutes"]==20 and t["due_on"]==f["due"] and t["elapsed_seconds"]>=2130
    tech.request("production-finish",cmd)
    owner.request(action,data(t),expect=409)
    history=owner.request("order",id=order)["tasks"][0]
    assert [r["revision"] for r in history["estimate_history"]]==[2,1]
    assert history["estimate_history"][1]["minutes"]==10
    assert history["planned_minutes"]==20 and history["timer_seconds"]>=2130
    assert history["actual_minutes"]>=36 and not queue(owner)
    print("OK 20 min norm, 25 min actual, 10 remaining, QC 08:35, both pauses, 2 min consumed, expiry, revision race, scope, history and finish")


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
