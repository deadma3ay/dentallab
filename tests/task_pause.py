"""Only the paused task stops. Exercise real commands against an isolated pilot."""
from datetime import datetime
import time
import uuid
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from supply_roles import sign_in


def exercise(f):
    day = datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    owner, tech, admin = [sign_in(f[k], f["password"]) for k in ("email","technician","administrator")]
    scope = dict(clinic=f["clinic"], catalog_id=f["catalog"], doctor_id=f["doctors"][0])
    common = dict(scope, version=admin.request("journal-quote", **scope)["version"], branch=f["branch"],
        kind="single", source="digital", handover_mode="self", due_on=day, shade="A2", teeth=["11","12"])
    order = admin.request("journal-create", common)["id"]
    owner.request("production-source", dict(order_id=order, reference="SCAN-TIMER"))
    queue = lambda: tech.request("production-queue", order=order)
    first, second = [dict(id=t["id"], order_id=order) for t in queue()]
    pause = dict(first, reason="Ожидаем согласования")
    tech.request("production-task-pause", pause, expect=409)
    tech.request("production-start", first)
    admin.request("production-task-pause", pause, expect=403)
    tech.request("production-task-pause", dict(first, reason=" "), expect=422)
    key = str(uuid.uuid4())
    previous = tech.request("production-task-pause", pause, key=key)
    assert tech.request("production-task-pause", pause, key=key) == previous
    frozen, other = queue()
    assert frozen["task_paused_at"] and not other["task_paused_at"] and len(frozen["pauses"]) == 1
    assert frozen["pauses"][0]["reason"] == pause["reason"]
    def office_steps():
        return {t["task_id"]:t for t in admin.request("journal",id=order)["team"]}
    steps = office_steps()
    assert steps[first["id"]]["state"]=="paused" and steps[first["id"]]["pause_reason"]==pause["reason"]
    assert steps[second["id"]]["state"]=="assigned" and not steps[second["id"]]["pause_reason"]
    tech.request("production-finish", dict(first, minutes=1), expect=409)
    tech.request("production-task-pause", pause, expect=409)
    resume = dict(first, last_pause_id=previous["pause_id"])
    tech.request("production-task-resume", first, expect=409)
    tech.request("production-start", second)
    time.sleep(1.05)
    assert queue()[1]["elapsed_seconds"] >= 1
    owner.request("production-pause", dict(id=order,reason="Ждём ответ клиники"))
    assert admin.request("journal",id=order)["pause_reason"]=="Ждём ответ клиники"
    tech.request("production-task-resume", resume, expect=409)
    time.sleep(1.05)
    owner.request("production-resume", dict(id=order))
    tech.request("production-finish", second)
    assert queue()[0]["elapsed_seconds"] == frozen["elapsed_seconds"]
    key = str(uuid.uuid4())
    for _ in range(2):
        tech.request("production-task-resume", resume, key=key)
    tech.request("production-task-resume", resume, expect=409)
    time.sleep(1.05)
    assert queue()[0]["elapsed_seconds"] > frozen["elapsed_seconds"]
    assert not office_steps()[first["id"]]["pause_reason"] and "pause_reason" not in admin.request("journal",id=order)
    next_pause = tech.request("production-task-pause", dict(resume, reason="Вторая пауза"))
    tech.request("production-task-resume", resume, expect=409)
    owner.request("production-task-resume", dict(first, last_pause_id=next_pause["pause_id"]))
    tech.request("production-finish", first)
    assert not queue()
    logged = owner.request("order", id=order)["tasks"][0]
    assert logged["timer_seconds"] >= 1 and logged["actual_minutes"] == 1
    assert [p["outcome"] for p in logged["pauses"]] == ["resumed","resumed"]
    assert logged["pauses"][0]["ended_by"] == owner.session()["name"]
    assert logged["pauses"][0]["author"] == tech.session()["name"]
    owner.request("production-quality",dict(order_id=order, checked=True))
    assert owner.request("journal", id=order)["command"] == "handoff"
    print("OK independent timer · overlapping order pause, sibling continues, reason and roles, replay, stale resume, finish and QC")

    canceled = admin.request("journal-create", dict(common, teeth=["23"]))["id"]
    owner.request("production-source", dict(order_id=canceled, reference="SCAN-CANCEL"))
    work = dict(id=tech.request("production-queue",order=canceled)[0]["id"],order_id=canceled)
    tech.request("production-start", work)
    tech.request("production-task-pause", dict(work, reason="До отмены"))
    owner.request("production-pause", dict(id=canceled,reason="Остановка наряда"))
    owner.request("status", dict(id=canceled, status="canceled"))
    task = owner.request("order", id=canceled)["tasks"][0]
    assert task["pauses"][0]["outcome"] == "canceled" and task["elapsed_seconds"] is None
    assert not task["task_paused_at"] and not tech.request("production-queue", order=canceled)
    print("OK cancellation · task and order pause closed without a running timer")


if __name__ == "__main__":
    f = setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"], False)
