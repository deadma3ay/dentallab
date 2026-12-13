"""Synthetic technical proposals through the isolated CGI entry point."""
from datetime import datetime
import uuid
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from supply_roles import sign_in
from smoke import Client


def exercise(f, other):
    owner, admin, tech = [sign_in(f[k], f["password"]) for k in ("email","administrator","technician")]
    outside = sign_in(other["email"],other["password"])
    day = datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    second = Client()
    second.register("Второй техник",owner.request("invite-technician", {})["token"],f["password"])
    c = f["clinic"]
    record = dict(guid=str(uuid.uuid4()),clinic=c,source_hash="a"*64,technician_id=tech.session()["id"],
        patient="must never be stored",teeth=[
            dict(tooth="11",type="AnatomicCrown",shade="A2",material="Zr",notes="ignored"),
            dict(tooth="12",type="AnatomicCrown",shade="A2",material="Zr"),
            dict(tooth="41",type="Antagonist")])
    show = lambda: owner.request("dental-projects",clinic=c,guid=record["guid"])["rows"][0]
    upload = lambda p, expect=200: admin.request("dental-project-submit",p,expect=expect)
    queue = lambda: tech.request("dental-projects")
    before = len(admin.request("journal")["rows"])
    upload(dict(record,teeth=record["teeth"]*2),422)
    upload(dict(record,teeth=record["teeth"][2:]),422)
    upload(dict(record,teeth=[dict(tooth="99",type="Invalid")]),422)
    outside.request("dental-projects",clinic=c,expect=404)
    tech.request("dental-project-submit",record,expect=403)
    first = upload(record)["id"]
    assert upload(record)==dict(id=first,duplicate=True)
    assert not second.request("dental-projects")["rows"]
    second.request("dental-project-review",dict(id=first),expect=404)
    owner.request("dental-project-review",dict(id=first),expect=403)
    pending = queue()
    assert len(pending["rows"])==1 and "ignored" not in str(pending) and "patient" not in str(pending)
    assert all("price" not in item and "production_template" not in item for item in pending["catalog"])
    assert [t["active"] for t in show()["teeth"]]==[True,True,False]
    item = next(i for i in pending["catalog"] if i["id"]==f["catalog"])
    def work(*teeth):
        return dict(catalog_id=item["id"],teeth=list(teeth),production_revision=item["production_revision"])
    decision = dict(id=first,works=[work("11"),work("12")],confirmed=True,decision="approved")
    review = lambda d, expect=200: tech.request("dental-project-review",d,expect=expect)
    review(dict(decision,confirmed=False),422)
    for groups in [[work("11")],[work("11"),work("11")],[work("11","12","41")]]:
        review(dict(decision,works=groups),422)
    review(dict(decision,works=[dict(work("11","12"),production_revision=-1)]),409)
    review(decision)
    review(decision,409)
    assert show()["state"]=="approved" and not queue()["rows"]
    assert len(admin.request("journal")["rows"])==before
    print("PASS project scope, other technician and lab denied, privacy, FDI and exact coverage, no premature order")
    scope=dict(clinic=c,doctor_id=f["doctors"][0])
    rate=admin.request("journal-quote",**scope,catalog_id=f["catalog"])
    works=[dict(catalog_id=f["catalog"],teeth=[t],kind="single",input_kinds=["digital"],version=rate["version"],
        material="Zr",shade="A2") for t in ["11","12"]]
    payload=dict(scope,project_id=first,branch=f["branch"],handover_mode="self",works=works,due_on=day)
    create=lambda p, expect=200: admin.request("journal-create",p,expect=expect)
    create(dict(payload,works=works[:1]),409)
    create(dict(payload,works=[works[0],dict(works[1],input_kinds=["physical"])]),409)
    revised=dict(record,source_hash="b"*64,teeth=[record["teeth"][0],dict(record["teeth"][1],shade="A3")])
    upload(revised,409)
    revised.update(previous=first,state="approved",confirmed=True)
    next_id=upload(revised)["id"]
    create(payload,409)
    review(dict(decision,id=next_id,decision="rejected",note="Уточнить состав"))
    assert show()["note"]=="Уточнить состав"
    ready=upload(dict(revised,previous=next_id,state="rejected",recheck=True))["id"]
    review(dict(decision,id=ready))
    payload.update(project_id=ready)
    body=dict(clinic=c,doctor=scope["doctor_id"],project_id=ready,
        works=[dict(key=str(uuid.uuid4()),item={"id":f["catalog"]},kind="single",input="digital",teeth=w["teeth"]) for w in works])
    saved=admin.request("journal-draft-save",dict(body=body,revision=None))
    assert admin.request("journal-draft")["body"]["project_id"]==ready
    payload["draft_revision"]=saved["revision"]
    create(dict(payload,project_id=None),409)
    order=create(payload)["id"]
    del payload["draft_revision"]
    create(payload,409)
    card=lambda: owner.request("journal",id=order)
    original=card()
    assert show()["order_id"]==order and len(original["items"])==2 and len(tech.request("production-queue",order=order))==2
    assert not any(t["scan_ready"] for t in tech.request("production-queue",order=order))
    print("PASS changed version, rejection, recheck, draft binding, two tasks and no scan inferred, repeat denied")
    later=dict(revised,source_hash="c"*64,previous=ready,teeth=[dict(revised["teeth"][0],material="CoCr")])
    linked=upload(later)["id"]
    assert upload(later)["duplicate"] and show()["order_id"]==order
    review(dict(decision,id=linked,works=[],note="Нужна новая версия скана"))
    upload(dict(record,previous=linked,state="approved",confirmed=True),409)
    create(dict(payload,project_id=linked),409)
    assert len(admin.request("journal")["rows"])==before+1 and original["items"]==card()["items"]
    history=admin.request("cad-files",order=order)["projects"]
    assert len(history)==4 and history[1]["original"] and history[0]["revision"]==4
    other_clinic=owner.request("clinic",dict(name="Независимая клиника"))["id"]
    separate=upload(dict(record,clinic=other_clinic))["id"]
    assert not queue()["rows"][0]["suggested"]
    review(dict(decision,id=separate,works=[work("11","12")]))
    other_row=owner.request("dental-projects",clinic=other_clinic)["rows"][0]
    assert other_row["mapping"][0]["kind"]=="bridge" and not other_row["order_id"]
    create(dict(payload,project_id=separate),409)
    print("PASS linked update and earlier export, one order, unchanged items, clinic isolation, confirmed bridge")
    candidate=upload(dict(record,guid=str(uuid.uuid4()),source_hash="d"*64,teeth=[
        dict(tooth="11",type="AnatomicCrown",material="Zr"),dict(tooth="12",type="AnatomicCrown",material="Other"),
        dict(tooth="13",type="AnatomicCrown",material="Zr",implant="CustomAbutment"),
        dict(tooth="31",type="AnatomicCrown",material="Zr",connector=True)]))["id"]
    assert queue()["rows"][0]["suggested"]=={"11":item["id"]}
    review(dict(decision,id=candidate,works=[work("11","31"),work("12"),work("13")]),422)
    review(dict(decision,id=candidate,works=[work("11"),work("12"),work("13"),work("31")]))
    assert len(tech.request("production-queue",order=order))==2
    print("PASS same-clinic catalog hints, no guess for changed material, implant or connector. Cross-arch group denied.")
    restricted=owner.request("catalog-item",dict(name="По шаблону",sku="FIELDS",unit="шт.",price="3000",
        journal_kind="single",implant_mode="hidden",shade_rule="hidden",material_rule="hidden"))["id"]
    owner.request("production-template",dict(id=restricted,steps=[dict(name="Обработка",minutes=10)]))
    special=dict(record,guid=str(uuid.uuid4()),source_hash="e"*64,teeth=[
        dict(tooth="11",type="AnatomicCrown",material="Zr",shade="A2"),
        dict(tooth="12",type="AnatomicCrown",material="Zr",implant="CustomAbutment")])
    proposed=upload(special)["id"]
    template=next(i for i in queue()["catalog"] if i["id"]==restricted)
    def mapped(n):
        return dict(catalog_id=restricted,teeth=[n],production_revision=template["production_revision"])
    review(dict(decision,id=proposed,works=[mapped("11"),mapped("12")]),422)
    review(dict(decision,id=proposed,works=[mapped("11"),work("12")]))
    mapped_items=owner.request("dental-projects",clinic=c,guid=special["guid"])["rows"][0]["mapping"]
    assert mapped_items[0]["material"]==mapped_items[0]["shade"]=="" and mapped_items[1]["requires_implant"]
    print("PASS CAD input cannot fill hidden fields or conceal a required implant system.")


if __name__=="__main__":
    f,other=setup(),setup()
    try:
        exercise(f,other)
    finally:
        for lab in [f,other]:
            toggle(lab["lab"],False)
