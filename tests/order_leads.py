"""One coordinator, independent operators and private pay on a synthetic shift."""
import json
import uuid
from datetime import datetime
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from smoke import Client, owner_token
from supply_roles import sign_in


def prepare(f):
    owner,admin,tech=[sign_in(f[k],f["password"]) for k in ("email","administrator","technician")]
    lead=Client()
    f["lead"]=lead.register("Главный смены",owner.request("invite-technician",{})["token"],f["password"])
    f["lead_id"]=lead.session()["id"]
    f["tech_id"]=tech.session()["id"]
    scope=dict(clinic=f["clinic"],catalog_id=f["catalog"],doctor_id=f["doctors"][0])
    f["today"]=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    create=dict(scope,branch=f["branch"],teeth=["11","12"],shade="A2",due_on=f["today"],
        kind="single",source="digital",handover_mode="self",version=admin.request("journal-quote",**scope)["version"])
    return owner,admin,tech,lead,create


def exercise(f):
    owner,admin,tech,lead,create=prepare(f)
    other=Client()
    other.register("Иная смена",owner_token(),f["password"])
    outside=Client()
    outside.register("Иной техник",other.request("invite-technician",{})["token"],f["password"])
    foreign=outside.session()["id"]
    assert {u["id"] for u in admin.request("journal-leads")}=={f["tech_id"],f["lead_id"]}
    admin.request("journal-create",dict(create,lead_id=foreign),expect=404)
    assert owner.request("journal",filter="all")["count"]==0 and not lead.request("production-coordination")["count"]
    admin.request("journal-draft-save",dict(body=dict(clinic=f["clinic"],lead_id=foreign)),expect=404)
    draft=admin.request("journal-draft-save",dict(body=dict(clinic=f["clinic"],lead_id=f["lead_id"])))
    assert admin.request("journal-draft")["body"]["lead_id"]==f["lead_id"]
    assert not lead.request("production-coordination")["count"]
    key=str(uuid.uuid4())
    data=dict(create,lead_id=f["lead_id"],draft_revision=draft["revision"])
    saved=admin.request("journal-create",data,key=key)
    assert admin.request("journal-create",data,key=key)==saved
    oid=saved["id"]
    def card(): return admin.request("journal",id=oid)
    def mine(who): return who.request("production-coordination",order=oid)
    def alerts(who): return [r for r in who.request("notifications")["rows"] if r["type"]=="order_lead"]
    def paper(): return owner.request("document-preview",id=oid,kind="work_order")
    assert len(alerts(lead))==1 and not alerts(tech)
    assert owner.request("journal",q="главный смены")["rows"][0]["id"]==oid
    assert len(card()["lead_history"])==1 and card()["lead_revision"]==1
    assert not mine(tech)["count"] and not lead.request("production-queue",order=oid)
    board=mine(lead)
    assert board["count"]==1 and len(board["rows"][0]["items"])==2
    for private in ["price","rate","amount","total","clinic","doctor","shade","source","lead_id","task_id","order_id","A2"]:
        assert private not in json.dumps(board),private
    actions=[i["operations"][0] for i in board["rows"][0]["items"]]
    assert all(t["assignee"]=="Техник смены" and t["scan"] and not t["started"] for t in actions)
    tasks=tech.request("production-queue",order=oid)
    assert len(tasks)==2 and all(t["lead_name"]=="Главный смены" for t in tasks)
    lead.request("production-start",dict(id=tasks[0]["id"],order_id=oid),expect=404)
    lead.request("journal-lead",dict(id=oid,lead_id=f["tech_id"],revision=1),expect=403)
    admin.request("journal-lead",dict(id=oid,lead_id=foreign,revision=1),expect=404)
    admin.request("journal-lead",dict(id=oid,lead_id=admin.session()["id"],revision=1),expect=404)
    other.request("production-coordination",order=oid,expect=403)
    toggle(other.session()["lab_id"],True)
    try:
        assert not mine(outside)["count"]
        other.request("journal-lead",dict(id=oid,lead_id=foreign,revision=1),expect=404)
    finally:
        toggle(other.session()["lab_id"],False)
    print("Lead scope OK. Draft, atomic intake, replay, search by name, two assigned tasks, no claim or cross-lab access.")
    prev=paper()
    assert prev["snapshot"]["lead_name"]=="Главный смены" and "price" not in json.dumps(prev["snapshot"])
    data=dict(id=oid,lead_id=f["tech_id"],revision=1,reason="Вторая смена")
    key=str(uuid.uuid4())
    for _ in range(2): assert owner.request("journal-lead",data,key=key)["revision"]==2
    assert len(alerts(tech))==1 and not alerts(lead) and not mine(lead)["count"]
    admin.request("journal-lead",dict(data,lead_id=None),expect=409)
    admin.request("journal-lead",dict(data,lead_id=f["lead_id"],revision=2))
    assert len(alerts(lead))==1 and not alerts(tech)
    admin.request("issue",dict(id=oid,kind="work_order",preview_hash=prev["preview_hash"]),expect=409)
    issued=admin.request("issue",dict(id=oid,kind="work_order",preview_hash=paper()["preview_hash"]))["id"]
    owner.request("staff-access",dict(id=f["lead_id"],enabled=False))
    assert card()["lead_id"] is None and card()["lead_revision"]==4
    owner.request("journal-lead",dict(data,lead_id=f["lead_id"],revision=4),expect=404)
    owner.request("staff-access",dict(id=f["lead_id"],enabled=True))
    lead=sign_in(f["lead"],f["password"])
    assert not mine(lead)["count"] and not alerts(lead)
    assert owner.request("document",id=issued)["snapshot"]["lead_name"]=="Главный смены"
    assert paper()["snapshot"]["lead_name"] is None
    owner.request("journal-lead",dict(data,lead_id=f["lead_id"],revision=4))
    owner.request("journal-lead",dict(data,lead_id=None,revision=5))
    assert not mine(lead)["count"]
    admin.request("journal-lead",dict(data,lead_id=f["lead_id"],revision=6))
    assert len(card()["lead_history"])==7
    print("Lead revision OK. Stale and duplicate requests, one alert, suspension, removal, frozen document and new preview.")
    owner.request("production-source",dict(order_id=oid,reference="SCAN-"+saved["case_code"]))
    for task in tasks:
        work=dict(id=task["id"],order_id=oid)
        tech.request("production-start",work)
        assert any(i["operations"][0]["started"] for i in mine(lead)["rows"][0]["items"])
        tech.request("production-finish",work)
    owner.request("production-quality",dict(order_id=oid,checked=True))
    assert all(i["checked"] and i["operations"][0]["finished"] for i in mine(lead)["rows"][0]["items"])
    handoff=dict(id=oid,item_ids=[i["id"] for i in card()["items"]],recipient="Представитель",handed_on=f["today"])
    assert admin.request("journal-handoff",handoff)["charged"]==900000
    assert not mine(lead)["count"] and not alerts(lead) and card()["lead_name"]=="Главный смены"
    admin.request("journal-lead",dict(data,lead_id=None,revision=7),expect=409)
    print("Lead board OK. Scan, start, two QC items, receipt 9000 RUB, closed assignment immutable.")


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
