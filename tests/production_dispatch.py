"""Synthetic automatic assignment and supervisor review. No external dispatch."""
import json
import uuid
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from smoke import Client
from supply_roles import sign_in


def seed(f,browser=False):
    owner=sign_in(f["email"],f["password"])
    one=sign_in(f["technician"],f["password"])
    people=[one]
    if not browser:
        two=Client()
        f["second"]=two.register("Техник Б",owner.request("invite-technician",{})["token"],f["password"])
        people.append(two)
    ids=[p.session()["id"] for p in people]
    now=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date()
    today=now.isoformat()
    end=(now+timedelta(days=7)).isoformat()
    def define(code,title,dispatch):
        key=owner.request("piecework-code",dict(code=code,title=title,basis="item",dispatch=dispatch))["id"]
        for person in ids:
            owner.request("piecework-rate",dict(technician_id=person,work_code_id=key,allowed=True,
                          category="Основная",amount=350,valid_from=today))
        return dict(name=title,work_code_id=key,minutes=20)
    job=define("CAD","Моделирование","assign")
    scan=define("POL","Полировка","scan")
    owner.request("production-template",dict(id=f["catalog"],steps=[job]))
    f.update(tech=ids[0],job=job,scan=scan,due=end,today=today)
    config=dict(revision=0,enabled=True,qc=5,
            weekly=[dict(tech="",start="08:00",end="18:00",days=list(range(1,8)))],
            closures=[dict(tech="",until=today,**{"from":today})],rules=[])
    owner.request("journal-calendar-save",config)
    config["revision"]=1
    if browser:
        f["order"]=create(f,owner,["11","12"])["id"]
    return owner,people,ids,config


def create(f,actor,teeth,due=None,mode="self"):
    scope=dict(clinic=f["clinic"],catalog_id=f["catalog"],doctor_id=f["doctors"][0])
    q=actor.request("journal-quote",**scope)
    return actor.request("journal-create",dict(scope,branch=f["branch"],version=q["version"],kind="single",
        handover_mode=mode,due_on=due or f["due"],teeth=teeth,shade="A2",source="digital",lead_id=f["tech"]))


def exercise(f):
    owner,people,ids,config=seed(f)
    office=sign_in(f["administrator"],f["password"])
    preview="production-dispatch"
    action="production-assign"
    save="journal-calendar-save"
    job=f["job"]
    code=job["work_code_id"]
    def jobs(order):
        return owner.request("production-queue",order=order["id"])
    def alerts(actor):
        return [r for r in actor.request("notifications")["rows"] if r["type"]=="task"]
    def rules(**patch):
        payload=dict(config,**patch)
        config.update(payload,revision=owner.request(save,payload)["revision"])
    def proposal(task,person=None):
        return owner.request(preview,id=task["id"],**({"technician_id":person} if person else {}))
    def select(data):
        return dict(order_id=data["task"]["order_id"],id=data["task"]["id"],version=data["version"],
                    technician_id=data["selected"],reason="Замена в текущей смене")
    first=create(f,office,["11"])
    t,=jobs(first)
    assert not t["technician_id"]
    assert first["id"] in {r["id"] for r in office.request("journal",filter="all",assignment="free")["rows"]}
    for c in people+[office]:
        c.request(preview,id=t["id"],expect=403)
        c.request(action,dict(id=t["id"],order_id=first["id"]),expect=403)
    advice=people[0].request("production-advice",number=str(t["number"]))
    assert len(advice["rows"])==1
    assert not any(word in json.dumps(advice) for word in ["price","rate","amount","order_id","technician_id","task_id","clinic"])
    people[1].request("production-advice",number=str(t["number"]),expect=404)
    p=proposal(t)
    best=p["selected"]
    assert best==p["recommended"] and p["slot"]["start"].endswith("T08:00") and len(p["choices"])==2,p
    bad=dict(code=f["scan"]["work_code_id"],station="",automatic=True)
    owner.request(save,dict(config,rules=[bad]),expect=422)
    rules(rules=[dict(code=code,automatic=True,station="")])
    owner.request(action,select(p),expect=409)
    p=proposal(t)
    key=str(uuid.uuid4())
    data=select(p)
    assert owner.request(action,data,key=key)==owner.request(action,data,key=key)
    owner.request(action,data,expect=409)
    assert jobs(first)[0]["technician_id"]==best
    second=create(f,office,["11","12"])
    assigned=jobs(second)
    assert len(assigned)==2 and len({r["technician_id"] for r in assigned})==2
    assert assigned[0]["technician_id"]!=best and all(t["assignment_revision"]==1 for t in assigned),assigned
    assert all(proposal(t)["history"][0]["method"]=="rule" for t in assigned)
    assert sum(len(alerts(c)) for c in people)==3
    target=assigned[0]
    change=proposal(target,best)
    assert change["selected"]==best
    owner.request(action,dict(select(change),reason=""),expect=422)
    owner.request(action,select(change))
    owner.request(action,select(change),expect=409)
    assert sum(len(alerts(c)) for c in people)==3
    assert len(alerts(people[ids.index(best)]))==3
    assert [r["method"] for r in proposal(target)["history"]]==["review","rule"]
    rules(rules=[dict(code=code,station="Фрезер 1",automatic=True)])
    machine=jobs(create(f,owner,["14","15"]))
    slots=[proposal(t)["history"][0] for t in machine]
    assert slots[0]["end"]<=slots[1]["start"] and slots[0]["station"]=="Фрезер 1",slots
    late=jobs(create(f,office,["11"],f["today"]))[0]
    assert not late["technician_id"] and proposal(late)["impacts"]
    owner.request(action,dict(select(proposal(late)),reason=""),expect=422)
    uncertain=jobs(create(f,owner,["22"],mode="delivery"))[0]
    assert uncertain["technician_id"] is None and proposal(uncertain)["impacts"][0]["estimate"] is None
    revision=owner.request("clinic-branch",dict(clinic=f["clinic"],id=f["branch"],revision=1,name="Центральный",
        address="Тестовая, 1",opens_at="06:00",closes_at="08:00"))["revision"]
    rules(roads=[dict(branch=f["branch"],revision=revision,outbound=30,inbound=30)])
    road=jobs(create(f,owner,["23"],mode="delivery"))[0]
    assert not road["technician_id"] and any(i["label"]=="Доставка" for i in proposal(road)["impacts"])
    owner.request("clinic-branch",dict(clinic=f["clinic"],id=f["branch"],revision=revision,name="Центральный",
        address="Тестовая, 1",opens_at="08:00",closes_at="18:00"))
    rules(roads=[dict(branch=f["branch"],revision=revision+1,outbound=30,inbound=30)])
    assert jobs(create(f,owner,["24"],mode="delivery"))[0]["technician_id"]
    # A prior deadline exception must not remove a fixed performer or silently claim a scan.
    owner.request("production-template",dict(id=f["catalog"],steps=[dict(job,technician_id=best),f["scan"]]))
    manual=jobs(create(f,owner,["16"]))
    assert manual[0]["technician_id"]==best and manual[0]["assignment_revision"]==0 and manual[1]["technician_id"] is None
    tag_jobs=office.request("journal",filter="all",assignment="scan")
    assert tag_jobs["count"]==1 and tag_jobs["rows"][0]["id"]==manual[1]["order_id"]
    assert manual[1]["order_id"] not in {r["id"] for r in office.request("journal",filter="all",assignment="free")["rows"]}
    assert "scan" in {r["state"] for r in tag_jobs["rows"][0]["team"]}
    owner.request("production-source",dict(order_id=manual[1]["order_id"],reference="SCAN-MIX"))
    info=owner.request("journal",id=manual[1]["order_id"])
    assert not info["unassigned"] and info["command"]!="assign"
    assert manual[1]["order_id"] not in {r["id"] for r in owner.request("journal",filter="attention")["rows"]}
    owner.request(preview,id=manual[1]["id"],expect=404)
    owner.request(action,dict(order_id=manual[1]["order_id"],id=manual[1]["id"],technician_id=best),expect=409)
    owner.request("production-template",dict(id=f["catalog"],steps=[job]))
    rates=owner.request("piecework-settings")["rates"]
    for person in ids:
        revision=next(row["id"] for row in rates if row["work_code_id"]==code and row["technician_id"]==person)
        owner.request("piecework-rate",dict(technician_id=person,work_code_id=code,allowed=False,revision=revision,
                      category="Основная",amount=350,valid_from=f["today"]))
    missing=jobs(create(f,office,["18"]))[0]
    result=proposal(missing)
    assert not missing["technician_id"] and not result["choices"] and result["reason"]
    print("OK suggestions, lead isolation, admission, stale and duplicate decisions, load, reassignment, alerts, station, deadline, branch window, fixed and scan preserved")


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
