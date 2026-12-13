"""One assignment, one current notification. No external delivery."""
from journal_shift import setup, toggle
from supply_roles import sign_in
from order_leads import prepare
import uuid


def exercise(f,other):
    owner,admin,tech,alt,base=prepare(f)
    outside=sign_in(other["email"],other["password"])
    foreign=sign_in(other["technician"],other["password"])
    c=f["clinic"]
    record=dict(clinic=c,guid=str(uuid.uuid4()),source_hash="a"*64,technician_id=f["tech_id"],
        teeth=[dict(tooth="11",type="AnatomicCrown",shade="A2",material="Zr")])
    notices=lambda who:[n for n in who.request("notifications")["rows"] if n["target"]=="dental_project"]
    summary=lambda who:who.request("notifications",summary="1")["unread"]
    detail=lambda who,p:who.request("dental-projects",focus=p)["rows"]
    prior=summary(tech)
    project=admin.request("dental-project-submit",record)["id"]
    assert admin.request("dental-project-submit",record)["duplicate"]
    assert summary(tech)==prior+1 and not notices(alt) and not notices(admin) and not notices(owner)
    initial,=notices(tech)
    assert initial["reference_id"]==project and initial["type"]=="project_review"
    assert "Белая линия" in initial["reference_label"] and record["guid"] not in str(initial)
    assert not detail(outside,project) and not detail(foreign,project) and not detail(alt,project)
    assert "draft" not in detail(tech,project)[0]
    assert detail(admin,project)[0]["draft"]["mode"]=="free"
    item=next(i for i in tech.request("dental-projects",focus=project)["catalog"] if i["id"]==f["catalog"])
    decision=dict(id=project,decision="approved",confirmed=True,assignment_revision=0,
        works=[dict(teeth=["11"],catalog_id=f["catalog"],production_revision=item["production_revision"])])
    move=dict(id=project,technician_id=f["lead_id"],reason="Передача в вечернюю смену",assignment_revision=0)
    tech.request("dental-project-transfer",move,expect=403)
    admin.request("dental-project-transfer",dict(move,reason=""),expect=422)
    admin.request("dental-project-transfer",dict(move,technician_id=foreign.session()["id"]),expect=409)
    key=str(uuid.uuid4())
    for _ in range(2):
        assert admin.request("dental-project-transfer",move,key=key)["assignment_revision"]==1
    assert summary(tech)==prior and not notices(tech) and not detail(tech,project)
    tech.request("notification-read",dict(id=initial["id"]),expect=404)
    tech.request("dental-project-review",decision,expect=404)
    assert len(notices(alt))==1 and detail(alt,project)[0]["transfer_reason"]==move["reason"]
    admin.request("dental-project-transfer",move,expect=409)
    owner.request("dental-project-transfer",dict(move,assignment_revision=1,technician_id=f["tech_id"]))
    assert not notices(alt) and len(notices(tech))==1 and notices(tech)[0]["id"]!=initial["id"]
    tech.request("dental-project-review",decision,expect=409)
    admin.request("dental-project-submit",dict(record,previous=project,state="pending",confirmed=True,source_hash="d"*64),expect=409)
    assert len(detail(owner,project)[0]["transfers"])==2
    print("PASS assignment A-B-A, direct link scope, forged role and other lab, stale review denied, single unread and audit")
    toggle(f["lab"],False)
    assert not notices(tech) and summary(tech)==prior
    tech.request("dental-projects",focus=project,expect=403)
    toggle(f["lab"],True)
    result=dict(decision,assignment_revision=2)
    key=str(uuid.uuid4())
    for _ in range(2):
        tech.request("dental-project-review",result,key=key)
    assert not notices(tech) and not detail(tech,project) and not notices(owner)
    saved,=notices(admin)
    assert saved["type"]=="project_approved"
    admin.request("notification-read",dict(id=saved["id"]))
    assert notices(admin)[0]["read_at"]
    data=dict(id=project,draft_revision=None)
    tech.request("dental-project-open",data,expect=403)
    outside.request("dental-project-open",data,expect=409)
    other_clinic=owner.request("clinic",dict(name="Вторая клиника"))["id"]
    blank=dict(key=str(uuid.uuid4()),input="digital",kind="single",custom={},teeth=[])
    body=dict(clinic=other_clinic,works=[dict(blank,note="Не заменять")])
    draft=admin.request("journal-draft-save",dict(body=body,revision=None))
    admin.request("dental-project-open",dict(data,draft_revision=draft["revision"]),expect=409)
    assert admin.request("journal-draft")["body"]["works"][0]["note"]=="Не заменять"
    body=dict(clinic=c,branch=f["branch"],doctor=f["doctors"][0],due=f["today"],reference="X01",works=[dict(blank,note="Заметка")])
    draft=admin.request("journal-draft-save",dict(body=body,revision=draft["revision"]))
    assert detail(admin,project)[0]["draft"]["mode"]=="busy"
    admin.request("dental-project-open",dict(data,draft_revision=draft["revision"]),expect=409)
    separate=admin.request("dental-project-open",dict(data,separate=True))
    assert separate["draft_id"]!=draft["draft_id"]
    assert admin.request("journal-draft",draft=draft["draft_id"])["revision"]==draft["revision"]
    assert admin.request("dental-project-open",dict(data,separate=True))["draft_id"]==separate["draft_id"]
    admin.request("journal-draft-clear",separate)
    body.update(works=[blank])
    current=admin.request("journal-draft-save",dict(body=body,revision=draft["revision"]))
    assert detail(admin,project)[0]["draft"]["mode"]=="compatible"
    admin.request("dental-project-open",dict(data,draft_revision=draft["revision"]),expect=409)
    key=str(uuid.uuid4())
    apply=dict(data,draft_revision=current["revision"])
    rev=admin.request("dental-project-open",apply,key=key)["revision"]
    assert admin.request("dental-project-open",apply,key=key)["revision"]==rev
    assert admin.request("dental-project-open",apply)["revision"]==rev
    draft=admin.request("journal-draft")["body"]
    assert draft["project_id"]==project and draft["reference"]=="X01" and draft["works"][0]["shade"]=="A2"
    assert draft["doctor"]==f["doctors"][0] and draft["branch"]==f["branch"] and draft["due"]==f["today"]
    assert not admin.request("journal")["rows"] and detail(admin,project)[0]["draft"]["mode"]=="same"
    manual=admin.request("journal-draft-save",dict(body=dict(clinic=other_clinic),separate=True))
    assert detail(admin,project)[0]["draft"]["draft_id"]==current["draft_id"]
    work=dict(catalog_id=f["catalog"],teeth=["11"],version=base["version"],kind="single",input_kinds=["digital"],shade="A2",material="Zr")
    order=admin.request("journal-create",dict(base,reference="X01",works=[work],draft_revision=rev,project_id=project))["id"]
    assert detail(admin,project)[0]["order_id"]==order
    assert admin.request("journal-draft")["revision"]==manual["revision"]
    admin.request("journal-draft-clear",manual)
    admin.request("dental-project-open",data,expect=409)
    print("PASS disabled pilot, decision to author only, competing draft protected, preserved intake, replay, one bound order")
    changed=dict(record,source_hash="b"*64,previous=project,state="approved",confirmed=True)
    latest=admin.request("dental-project-submit",changed)["id"]
    assert not notices(admin) and not detail(admin,project)
    owner.request("staff-access",dict(id=f["tech_id"],enabled=False))
    lost,=notices(owner)
    assert lost["type"]=="project_transfer" and not detail(owner,latest)[0]["technician_enabled"]
    owner.request("dental-project-transfer",dict(move,id=latest))
    assert not notices(owner) and len(notices(alt))==1
    owner.request("staff-access",dict(id=f["tech_id"],enabled=True))
    tech=sign_in(f["technician"],f["password"])
    assert not notices(tech) and not detail(tech,latest)
    owner.request("staff-access",dict(id=admin.session()["id"],enabled=False))
    alt.request("dental-project-review",dict(id=latest,decision="rejected",assignment_revision=1,note="Проверить выгрузку"))
    fallback,=notices(owner)
    assert fallback["type"]=="project_rejected" and fallback["reference_id"]==latest
    current=detail(owner,latest)[0]
    assert current["order_id"]==order and current["note"]=="Проверить выгрузку"
    history=owner.request("cad-files",order=order)["projects"]
    assert [len(row["transfers"]) for row in history]==[1,2]
    assert history[1]["transfers"][1]["reason"]==move["reason"] and history[0]["id"]==latest
    print("PASS stale replacement denied, all three transfers in per-version file history")
    assert owner.request("journal",filter="all")["count"]==1 and not notices(alt)
    print("PASS technician revocation, owner rescue, disabled author fallback, rejection, previous revision hidden and linked order retained")


if __name__=="__main__":
    f,other=setup(),setup()
    try:
        exercise(f,other)
    finally:
        for lab in [f,other]:
            toggle(lab["lab"],False)
