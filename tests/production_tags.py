"""Only assigned tasks can be retrieved by the codes printed on a case, unit or package."""
from datetime import datetime
import json
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from supply_roles import sign_in
from smoke import Client, ORIGIN


def exercise(f):
    day = datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    owner, tech, admin = [sign_in(f[k],f["password"]) for k in ("email","technician","administrator")]
    other = Client()
    other.register("QA другой техник",owner.request("invite-technician",{})["token"],f["password"])
    scope = dict(clinic=f["clinic"], catalog_id=f["catalog"], doctor_id=f["doctors"][0])
    quote = admin.request("journal-quote",**scope)
    create = dict(scope,branch=f["branch"],version=quote["version"],kind="single",source="physical",
        handover_mode="self",teeth=["11","12"],due_on=day,shade="A2",samples=dict(mode="here",
        received_from="Регистратура",shipment_count=2,shipment_contents=["Слепок 11","Модель 12"],positions=[[0],[1]]))
    order = admin.request("journal-create",create)["id"]
    card = admin.request("journal",id=order)
    tag = card["case_code"]
    boxes = card["samples"]
    ids = [i["id"] for i in card["items"]]
    admin.request("journal-sample-review",dict(id=order,shipment_id=boxes[0]["id"],decision="approved",checked=True))
    queue = lambda code: tech.request("production-queue",tag=code)
    assert [t["item_id"] for t in queue(str(card["number"]))] == [int(i) for i in ids]
    assert [t["item_teeth"] for t in queue(tag)] == ["11","12"]
    assert not queue("https://example.test/unknown") and not queue(tag+"-I9999999999999999999")
    assert not queue("000012")
    for n in (0,1):
        for value in (tag+"-I"+ids[n], "DLP-"+boxes[n]["id"].replace("-","").upper()):
            task, = queue(value)
            assert str(task["item_id"]) == ids[n] and task["source_ready"] == (n==0)
            assert not other.request("production-queue",tag=value)
            assert not any(field in task for field in ("billing_rate","price","unit_price","labor_cost_hour"))
            if n==1:
                tech.request("production-start",dict(order_id=order,id=task["id"]),expect=409)
    issue = admin.request("document-preview",id=order,kind="work_order")
    snapshot = issue["snapshot"]
    assert snapshot["tag"] == tag and all(t["assignee"] for t in snapshot["operations"])
    assert sorted(c["tooth"] for arch in snapshot["arches"] for c in arch if c["selected"]) == [11,12]
    assert all(key not in json.dumps(snapshot) for key in ("price","billing_rate","total","amount"))
    body = dict(id=order,kind="work_order",preview_hash=issue["preview_hash"])
    paper = admin.request("issue",body)["id"]
    assert admin.request("issue",body)["id"] == paper
    assert [i["id"] for i in admin.request("journal",id=order)["items"]] == ids
    with admin.http.open(ORIGIN+"/api.php?action=pdf&id="+paper,timeout=20) as response:
        pdf = response.read()
        assert pdf.startswith(b"%PDF-")
    print("OK assigned labels · case, number, individual items, two packages, access denial, blocked task, stable technical PDF")
    return dict(order=order,tag=tag,request=boxes[0]["request_id"],units=ids,document=paper),pdf


def shared_packages(f):
    """The shared step is stored against tooth 11. The second box contains only tooth 12."""
    day = datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    owner, tech, admin = [sign_in(f[k],f["password"]) for k in ("email","technician","administrator")]
    other = Client()
    other.register("Без допуска",owner.request("invite-technician",{})["token"],f["password"])
    person = tech.session()["id"]
    prep = owner.request("piecework-code", dict(code="PAIR",title="Подготовка партии",basis="order",dispatch="scan"))["id"]
    owner.request("piecework-rate",dict(technician_id=person,work_code_id=prep,allowed=True,
        amount=150,category="Основная",valid_from=day))
    owner.request("production-template",dict(id=f["catalog"],steps=[
        dict(name="Подготовка партии",minutes=5,work_code_id=prep,technician_id=""),
        dict(name="Обработка",minutes=10,technician_id=person)]))
    scope = dict(clinic=f["clinic"], catalog_id=f["catalog"], doctor_id=f["doctors"][0])
    quote = admin.request("journal-quote",**scope)
    created = admin.request("journal-create",dict(scope,branch=f["branch"],version=quote["version"],kind="single",
        source="physical",handover_mode="self",teeth=["11","12"],due_on=day,shade="A2",samples=dict(mode="here",
        received_from="Регистратура",shipment_count=2,shipment_contents=["Слепок 11","Слепок 12"],positions=[[0],[1]])))
    order = created["id"]
    card = admin.request("journal",id=order)
    items = [card["case_code"]+"-I"+str(i["id"]) for i in card["items"]]
    boxes = ["DLP-"+b["id"].replace("-","").upper() for b in card["samples"]]
    for label in [items[0],items[1].lower(),*boxes]:
        assert [r["id"] for r in admin.request("journal",q=label,filter="all")["rows"]]==[order]
    def queue(tag):
        return tech.request("production-queue",tag=tag)
    def approve(n):
        admin.request("journal-sample-review",dict(id=order,shipment_id=card["samples"][n]["id"],decision="approved",checked=True))
    approve(0)
    prep_task = next(t for t in queue(items[1]) if t["work_basis"]=="order")
    key = prep_task["id"]
    for tag in [boxes[1],boxes[0],items[1],items[0]]:
        tasks = queue(tag)
        assert sum(t["id"]==key for t in tasks)==1, ("missing shared preparation",tag,[t["name"] for t in tasks])
        assert not next(t for t in tasks if t["id"]==key)["source_ready"]
        assert not other.request("production-queue",tag=tag)
        assert not any("billing_rate" in t or "price" in t for t in tasks)
    cmd = dict(order_id=order,id=key,tag=boxes[1],start_version=prep_task["start_version"])
    tech.request("production-start",cmd,expect=409)
    approve(1)
    for n in (0,1):
        tasks = queue(boxes[n])
        assert len(tasks)==2 and {t["id"] for t in tasks}=={t["id"] for t in queue(items[n])}
        shared, = [t for t in tasks if t["id"]==key]
        child, = [t for t in tasks if t["id"]!=key]
        assert shared["source_ready"] and child["prior_open"] and child["item_teeth"]==str(11+n)
        assert child["item_tag"]==items[n] and shared["item_tag"] is None
    cmd.update(start_version=shared["start_version"])
    other.request("production-start",cmd,expect=404)
    tech.request("production-start",dict(cmd,tag="DLP-"+"F"*32),expect=404)
    assert not next(t for t in queue(boxes[1]) if t["id"]==key)["started_at"]
    print("PASS preparation via second package, guarded start, item labels, no sibling work or prices",flush=True)
    return {"technician":tech,"other":other,"email":owner},dict(order=order,items=items,boxes=boxes,
        tag=card["case_code"],number=card["number"],request=card["samples"][1]["request_id"],cmd=cmd)


def ordinary(f):
    import os
    import subprocess
    assert ORIGIN=="https://dental.invalid" and os.environ["PGHOST"].startswith("/tmp/dental-check-")
    owner,tech=[sign_in(f[k],f["password"]) for k in ("email","technician")]
    other=Client()
    other.register("Техник другой смены",owner.request("invite-technician",{})["token"],f["password"])
    job=dict(clinic=f["clinic"],doctor_id=f["doctors"][0],branch=f["branch"],priority="normal",source="digital",
             title="Проверка кода",entry_units=True,accept_now=True,expected_total=900000,due_on="2031-02-11",
             items=[dict(catalog_id=f["catalog"],catalog_price=450000,quantity=2,unit_mode="single",teeth="11 12",shade="A2")])
    item=owner.request("catalog",q="ZR-CROWN",clinic=f["clinic"],doctor_id=f["doctors"][0],active="1")["rows"][0]
    job["items"][0]["entry_revision"]=item["entry_revision"]
    first=owner.request("new-order",job)["id"]
    second=owner.request("new-order",job)["id"]
    preview=lambda:owner.request("document-preview",kind="work_order",id=first)["snapshot"]
    snapshot=preview()
    tag=snapshot["tag"]
    assert sorted(t["tooth"] for arch in snapshot["arches"] for t in arch if t["selected"])==[11,12]
    tasks=tech.request("production-queue",tag=tag)
    assert len(tasks)==2 and all(t["order_id"]==first for t in tasks)
    assert not other.request("production-queue",tag=tag)
    card=owner.request("order",id=first)
    assert card["label_code"]==tag
    labels={i["teeth"]:i["item_tag"] for i in card["items"]}
    assert len(set(labels.values()))==2
    for t in tasks:
        code=labels[t["item_teeth"]]
        assert t["item_tag"]==code and code==tag+"-I"+str(t["item_id"])
        found,=owner.request("orders",q=code.lower())["rows"]
        assert found["id"]==first and found["work"]["teeth"]==t["item_teeth"]
        hit,=tech.request("production-queue",tag=code)
        assert hit["id"]==t["id"] and hit["start_version"]
        assert not other.request("production-queue",tag=code)
        tech.request("production-start",dict(order_id=first,id=t["id"],tag=code,start_version="0"*64),expect=409)
    tech.request("production-start",dict(order_id=first,id=tasks[0]["id"],tag=tasks[1]["item_tag"],
        start_version=tasks[0]["start_version"]),expect=404)
    # A legacy duplicate outside the visible queue must not resolve to the first order.
    subprocess.run(["php8.5","-r",'''require "server/core.php";
        query(db(),"UPDATE orders SET case_code=? WHERE id=?",[$argv[1],$argv[2]]);''',tag,second],check=True)
    assert not tech.request("production-queue",tag=tag)
    assert "tag" not in preview() and preview()["arches"]==snapshot["arches"]
    assert not tech.request("production-queue",tag=tasks[1]["item_tag"])
    assert not owner.request("orders",q=tasks[1]["item_tag"])["rows"]
    card=owner.request("order",id=first)
    assert "label_code" not in card and all("item_tag" not in i for i in card["items"])
    by_number=tech.request("production-queue",tag=str(snapshot["order_number"]))
    assert len(by_number)==2 and not any(t["item_tag"] or t["case_code"] for t in by_number)
    print("PASS ordinary order and item tags, stale or mismatched task, ambiguity, number fallback, FDI without tag")


if __name__ == "__main__":
    f = setup()
    try:
        exercise(f)
        toggle(f["lab"],False)
        ordinary(f)
        toggle(f["lab"],True)
        users,ctx=shared_packages(f)
        tech=users["technician"]
        tech.request("production-start",ctx["cmd"])
        tech.request("production-finish",dict(id=ctx["cmd"]["id"],order_id=ctx["order"]))
        for n in (0,1):
            task,=tech.request("production-queue",tag=ctx["boxes"][n])
            assert task["item_tag"]==ctx["items"][n] and not task["prior_open"]
        assert len(tech.request("piecework")["rows"])==1
        print("PASS one preparation, one accrual, independent operations on both packages")
    finally:
        toggle(f["lab"], False)
