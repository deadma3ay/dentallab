"""A catalogue checklist belongs to each planned product, including its rework history."""
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timedelta
from uuid import uuid4
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from supply_roles import sign_in


def prepare(f):
    owner,admin,tech=[sign_in(f[k],f["password"]) for k in ("email","administrator","technician")]
    f["due"]=(datetime.now(ZoneInfo("Asia/Yekaterinburg")).date()+timedelta(days=3)).isoformat()
    f["steps"]=[dict(name="Подготовка",technician_id=tech.session()["id"],minutes=8)]
    f["scope"]=dict(clinic=f["clinic"],catalog_id=f["catalog"],doctor_id=f["doctors"][0])
    f["checks"]=["Сверить маркировку с нарядом","Проверить комплектность"]
    if owner.request("journal-quote",**f["scope"])["allow_partial_handoff"]:
        owner.request("journal-policy",dict(clinic=f["clinic"],allow_partial_handoff=False))
    return owner,admin,tech


def template(f,owner,labels):
    entry=owner.request("catalog",id=f["catalog"])
    return dict(id=f["catalog"],production_revision=entry["production_revision"],steps=f["steps"],quality_checks=labels)


def create(f,owner,tech,teeth,finish=True):
    rate=owner.request("journal-quote",**f["scope"])
    order=owner.request("journal-create",dict(f["scope"],branch=f["branch"],version=rate["version"],kind="single",
        handover_mode="self",due_on=f["due"],teeth=teeth,shade="A2",input_kinds=["digital"]*len(teeth)))["id"]
    owner.request("production-source",dict(order_id=order,reference="SCAN-01"))
    if finish:
        tasks=tech.request("production-queue",order=order)
        assert len(tasks)==len(teeth)
        for t in tasks:
            tech.request("production-finish",dict(id=t["id"],order_id=order,minutes=8))
    return order


def proof(order,items):
    return dict(order_id=order,checked=True,review_tasks={str(i["id"]):i["review_task"] for i in items},
                review_versions={str(i["id"]):i["review_version"] for i in items},
                quality_checks={str(i["id"]):i["review_source"]["checks"] for i in items})


def exercise(f):
    owner,admin,tech=prepare(f)
    store="production-template"
    qc="production-quality"
    entry=template(f,owner,f["checks"])
    before=owner.request("journal-quote",**f["scope"])["version"]
    for bad in (["  "],["Контроль  А"," контроль а "],["a"*181],["x"]*25,"bad",[True]):
        owner.request(store,dict(entry,quality_checks=bad),expect=422)
    admin.request(store,entry,expect=403)
    owner.request(store,entry)
    owner.request(store,entry,expect=409)
    assert before!=owner.request("journal-quote",**f["scope"])["version"]
    order=create(f,owner,tech,["11","12"])
    def card():
        return owner.request("journal",id=order)
    a,b=card()["items"]
    assert a["review_source"]["checks"]==b["review_source"]["checks"]==f["checks"]
    assert a["review_source"]["product"]["teeth"]=="11"
    assert card()["command"]=="quality"
    assert "review_source" not in admin.request("journal",id=order)["items"][0]
    assert "quality_checks" not in owner.request("catalog",active=1)["rows"][0]
    old=proof(order,[a,b])
    next_checks=["Проверка новой редакции"]
    owner.request(store,template(f,owner,next_checks))
    assert owner.request("catalog",id=f["catalog"])["quality_checks"]==next_checks
    assert card()["items"][0]["review_source"]["checks"]==f["checks"]
    owner.request(qc,dict(order_id=order,checked=True),expect=409)
    tech.request(qc,old,expect=403)
    admin.request(qc,old,expect=403)
    for answer in ([],f["checks"][1:],next_checks,list(reversed(f["checks"])),[f["checks"][0]]*2,True):
        owner.request(qc,dict(old,quality_checks={a["id"]:f["checks"],b["id"]:answer}),expect=422)
    assert all(not i["quality_checked_at"] and not i["quality_history"] for i in card()["items"])
    owner.request("production-source",dict(order_id=order,reference="SCAN-02"))
    owner.request(qc,old,expect=409)
    a,b=card()["items"]
    data=proof(order,[a,b])
    key=str(uuid4())
    assert owner.request(qc,data,key=key)==owner.request(qc,data,key=key)
    assert card()["status"]=="ready" and card()["total"]==900000
    a,b=card()["items"]
    for i in (a,b):
        event,=i["quality_history"]
        assert event["source_snapshot"]["checks"]==f["checks"] and event["source_snapshot"]["reference"]=="SCAN-02"
        assert event["author_id"]==owner.session()["id"]
    back=dict(order_id=order,item_id=b["id"],review_task=b["review_task"],checked_at=b["quality_checked_at"],
              review_version=b["review_version"],step_id=b["review_steps"][0]["id"],minutes=4,reason="Исправить маркировку")
    repair=owner.request("production-rework",back)
    owner.request("production-source",dict(order_id=order,reference="SCAN-03"),expect=409)
    owner.request("production-source",dict(order_id=order,reference="SCAN-02"))
    tech.request("production-finish",dict(id=repair["id"],order_id=order,minutes=4))
    owner.request(qc,dict(proof(order,[b]),item_id=b["id"]),expect=409)
    again=card()["items"][1]
    assert again["review_source"]["checks"]==f["checks"] and again["review_version"]!=b["review_version"]
    single=dict(proof(order,[again]),item_id=b["id"])
    owner.request(qc,dict(single,quality_checks={}),expect=422)
    peer=sign_in(f["email"],f["password"])
    def race(actor):
        try:
            actor.request(qc,single)
        except AssertionError as e:
            assert e.args[0][2]==409,e
            return False
        return True
    with ThreadPoolExecutor(max_workers=2) as pool:
        assert sum(pool.map(race,[owner,peer]))==1
    end=card()
    assert end["status"]=="ready" and end["total"]==900000
    assert [len(i["quality_history"]) for i in end["items"]]==[1,3]
    assert end["items"][0]["quality_checked_at"]==a["quality_checked_at"]
    future=create(f,owner,tech,["13"])
    item=owner.request("journal",id=future)["items"][0]
    assert item["review_source"]["checks"]==next_checks
    owner.request(qc,dict(proof(future,[item]),item_id=item["id"]))
    print("Quality checks OK. Frozen list, two units, all-or-none, roles, stale inputs, new revision, repeat, race, 9000 unchanged.")
    from portal_intake import send
    from smoke import Client
    if "doctor" in f:
        doctor=sign_in(f["doctor"],f["password"])
    else:
        doctor=Client()
        token=owner.request("invite",dict(id=f["clinic"],clinic_doctor_id=f["doctors"][0]))["token"]
        doctor.register("Врач",token,f["password"])
    owner.request(store,dict(template(f,owner,next_checks),steps=[]))
    order=send(f,doctor,[dict(catalog_id=f["catalog"],quantity=1,teeth="14",shade="A2")])
    admin.request("status",dict(id=order,status="accepted",intake_version=card()["intake"]["version"]))
    manual=dict(order_id=order,item_id=str(card()["items"][0]["id"]),steps=f["steps"])
    owner.request("production-plan-position",dict(manual,quality_checks=next_checks),expect=422)
    extra=["Сверить маркировку упаковки"]
    owner.request("production-plan-position",dict(manual,quality_checks=extra))
    owner.request("production-source",dict(order_id=order,reference="SCAN-04"))
    task,=tech.request("production-queue",order=order)
    tech.request("production-finish",dict(id=task["id"],order_id=order,minutes=8))
    item,=card()["items"]
    assert item["review_source"]["checks"]==next_checks+extra
    owner.request(qc,dict(order_id=order,checked=True),expect=409)
    owner.request(qc,proof(order,[item]))
    assert card()["status"]=="ready"
    print("Manual plan adds to catalogue checks. Confirmed reference protected during partial rework.")


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
