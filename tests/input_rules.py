"""An explicitly authorized item can proceed without bypassing a neighbour's checks."""
from datetime import date, timedelta
from journal_shift import toggle
from supply_roles import sign_in
from tariff_items import setup_tariff

RULE="Стандартный комплект по артикулу"
TITLE="Комплект кап"


def setting(owner,f,reason):
    ident=f["kit"]
    current=owner.request("catalog",id=ident)
    return dict(id=ident,sku="KIT",name=TITLE,price="3200",unit="компл.",journal_kind="kit",
                tariff_revision=current["tariff_revision"],no_input_reason=reason)


def browser_fixture():
    f=setup_tariff()
    owner=sign_in(f["email"],f["password"])
    clinic=owner.request("clinic",dict(name="Новая линия"))["id"]
    owner.request("clinic-doctor",dict(clinic=clinic,name="Крылов"))
    return f


def exercise():
    f=setup_tariff()
    owner,admin,tech,doctor=[sign_in(f[k],f["password"]) for k in ("email","administrator","technician","doctor")]
    scope=dict(clinic=f["clinic"],doctor_id=f["doctors"][0])
    kit=f["kit"]
    rate=lambda sku: admin.request("journal-quote",**scope,catalog_id=sku)
    if not rate(kit)["allow_partial_handoff"]:
        owner.request("journal-policy",dict(clinic=f["clinic"],allow_partial_handoff=True))
    form=dict(scope,branch=f["branch"],handover_mode="self",due_on=f["due"])
    def line():
        return dict(catalog_id=kit,kind="kit",teeth=[],quantity=1,no_input_reason=RULE,
                    version=rate(kit)["version"],input_kinds=["none"])
    def send(works,expect=200,**opts):
        return admin.request("journal-create",dict(form,works=works,**opts),expect=expect)
    for client in (admin,doctor,tech):
        client.request("catalog-item",setting(owner,f,RULE),expect=403)
    for value in ["1234","x"*241]:
        owner.request("catalog-item",setting(owner,f,value),expect=422)
    before=line()
    send([before],422)
    owner.request("catalog-item",setting(owner,f,RULE))
    assert rate(kit)["no_input_reason"]==RULE and RULE not in str(doctor.request("catalog",q="KIT"))
    send([before],409)
    spec=line()
    send([dict(spec,no_input_reason="Своё основание")],409)
    send([spec],422,samples=dict(mode="here",received_from="QA"))
    data=dict(title=TITLE,source="none",priority="normal",branch=f["branch"],due_on=f["due"],
              items=[dict(catalog_id=kit,quantity=1,input_kind="none",no_input_reason=RULE)])
    doctor.request("new-order",data,expect=422)
    other=doctor.request("new-order",dict(data,source="digital"))["id"]
    assert owner.request("order",id=other)["items"][0]["input_kind"] is None
    tomorrow=str(date.fromisoformat(f["due"])+timedelta(days=1))
    weekly=[dict(tech="",start="08:00",end="19:00",days=list(range(1,8)))]
    owner.request("journal-calendar-save",dict(weekly=weekly,enabled=True,qc=5,revision=0,roads=[],closures=[]))
    fc=admin.request("journal-forecast",dict(form,works=[spec],available_at=tomorrow+"T16:00"))
    assert not fc["assume_scan"] and fc["minutes"]==35 and fc["ready_at"]<tomorrow,fc
    print("PASS owner permission, invalid and stale reasons, no customer bypass, forecast ignores unused file time")
    a=send([spec])["id"]
    card=lambda oid: owner.request("journal",id=oid)
    tasks=lambda oid: tech.request("production-queue",order=oid)
    paper=lambda oid: owner.request("document-preview",id=oid,kind="work_order")["snapshot"]
    def finish(oid,t):
        work=dict(order_id=oid,id=t["id"])
        tech.request("production-start",work)
        tech.request("production-finish",dict(work,quantity="0.5"))
        owner.request("production-quality",dict(order_id=oid,item_id=str(t["item_id"]),checked=True))
    assert card(a)["source"]=="none" and not card(a)["missing_source"] and not card(a)["samples"]
    assert card(a)["command"]!="source" and RULE in str(paper(a)) and paper(a)["source"]=="none"
    assert tasks(a)[0]["source_ready"] and tasks(a)[0]["no_input_reason"]==RULE
    owner.request("production-source",dict(order_id=a,reference="FAKE"),expect=409)
    finish(a,tasks(a)[0])
    assert card(a)["command"]=="handoff"
    admin.request("journal-handoff",dict(id=a,item_ids=[card(a)["items"][0]["id"]],recipient="Представитель",handed_on=f["day"]))
    assert card(a)["balance"]==320000
    print("PASS kit without scan or pickup: reserved material, task, QC, work order, handoff and 3200 RUB")
    crown=dict(catalog_id=f["catalog"],kind="single",teeth=["11"],shade="A2",quantity=1,
               version=rate(f["catalog"])["version"],input_kinds=["digital"])
    send([dict(crown,input_kinds=["none"],no_input_reason=RULE)],422)
    b=send([spec,crown])["id"]
    assert card(b)["source"]=="digital" and paper(b)["source"]=="digital" and card(b)["missing_source"]
    assert [t["source_ready"] for t in tasks(b)]==[True,False]
    tech.request("production-start",dict(order_id=b,id=tasks(b)[1]["id"]),expect=409)
    finish(b,tasks(b)[0])
    admin.request("journal-handoff",dict(id=b,item_ids=[card(b)["items"][0]["id"]],recipient="Представитель",handed_on=f["day"]))
    assert card(b)["balance"]==320000
    owner.request("production-source",dict(order_id=b,reference="SCAN-TEST"))
    assert any(t["item_teeth"]=="11" and t["source_ready"] for t in tasks(b))
    assert card(b)["items"][0]["no_input_reason"]==RULE and not card(b)["missing_source"]
    print("PASS digital neighbour held while kit passed QC and was handed over. Scan accepted afterwards.")
    c=send([spec,dict(crown,input_kinds=["physical"])],samples=dict(mode="pending"))["id"]
    assert card(c)["source"]=="physical" and [t["source_ready"] for t in tasks(c)]==[True,False]
    owner.request("catalog-item",setting(owner,f,""))
    send([spec],409)
    send([line()],422)
    plan=dict(mode="here",received_from="QA",shipment_count=1,shipment_contents=["Оттиск"],positions=[[],[0]])
    admin.request("journal-sample-link",dict(id=c,samples=dict(plan,positions=[[0],[0]])),expect=422)
    assert not card(c)["samples"]
    admin.request("journal-sample-link",dict(id=c,samples=plan))
    assert card(c)["items"][0]["no_input_reason"]==RULE and card(c)["items"][1]["no_input_reason"]==""
    assert [t["source_ready"] for t in tasks(c)]==[True,False]
    admin.request("journal-sample-review",dict(id=c,shipment_id=card(c)["items"][1]["sample_ids"],decision="approved",checked=True))
    assert [t["source_ready"] for t in tasks(c)]==[True,True]
    assert card(a)["balance"]==320000 and paper(c)["source"]=="physical"
    assert owner.request("catalog",id=kit)["no_input_reason"]==""
    print("PASS revocation blocks new use. Existing reasons frozen on delayed binding, only the physical item receives the sample.")
    f.update(check_order=c)
    return f


def shared(f):
    owner,admin,tech=[sign_in(f[k],f["password"]) for k in ("email","administrator","technician")]
    person=tech.session()["id"]
    code=owner.request("piecework-code",dict(code="PREP",title="Подготовка",basis="order",dispatch="assign"))["id"]
    owner.request("piecework-rate",dict(technician_id=person,work_code_id=code,allowed=True,
                  category="Основная",amount=350,valid_from=f["day"]))
    sku=f["P-ZR"]
    item=owner.request("catalog",id=sku)
    owner.request("catalog-item",dict(id=sku,name=item["name"],sku=item["sku"],unit=item["unit"],price="4500",
        journal_kind="single",tariff_revision=item["tariff_revision"],no_input_reason=RULE))
    owner.request("production-template",dict(id=sku,production_revision=item["production_revision"],steps=[
        dict(name="Подготовка",work_code_id=code,minutes=5,technician_id=person),
        dict(name="Обработка",technician_id=person,minutes=10)]))
    scope=dict(clinic=f["clinic"],doctor_id=f["doctors"][0])
    quote=owner.request("journal-quote",**scope,catalog_id=sku)
    work=dict(catalog_id=sku,kind="single",teeth=["11","12"],shade="A2",no_input_reason=RULE,version=quote["version"])
    form=dict(scope,branch=f["branch"],handover_mode="self",due_on=f["due"])
    for kind in ("digital","physical"):
        package={} if kind=="digital" else dict(samples=dict(mode="here",shipment_count=1,shipment_contents=["Оттиск"],
                                                        received_from="QA",positions=[[],[0]]))
        order=admin.request("journal-create",dict(form,works=[dict(work,input_kinds=["none",kind])],**package))["id"]
        def first():
            tasks=tech.request("production-queue",order=order)
            assert len(tasks)==3 and tasks[0]["work_basis"]=="order"
            return tasks[0]
        task=first()
        card=admin.request("journal",id=order)
        team=card["team"]
        assert card["team_progress"][task["id"]]["batch_waiting"]
        worker=team[0]["worker"]
        for office in (admin,owner):
            page=office.request("journal",filter="all",worker=worker,assignment="assigned",anchor=order)
            assert order in {r["id"] for r in page["rows"]} and page["worker_name"]==tech.session()["name"]
            assert not office.request("journal",filter="all",worker=worker,assignment="free")["count"]
        details=[t for t in team if t["step"]=="Обработка"]
        assert len(team)==3 and len(details)==2 and len({t["item_id"] for t in details})==2
        assert all(t["assignee"]==tech.session()["name"] for t in details)
        cmd=dict(order_id=order,id=task["id"],start_version=task["start_version"])
        assert task["batch_waiting"] and not task["source_ready"] and task["input_kind"]=="none"
        tech.request("production-start",cmd,expect=409)
        if kind=="digital":
            owner.request("production-source",dict(order_id=order,reference="SCAN-SHARED"))
            tech.request("production-start",cmd,expect=409)
        else:
            samples=admin.request("journal",id=order)["samples"]
            admin.request("journal-sample-review",dict(id=order,shipment_id=samples[0]["id"],decision="approved",checked=True))
        current=first()
        assert current["source_ready"] and not current["batch_waiting"]
        tech.request("production-start",dict(cmd,start_version=current["start_version"]))
        assert first()["started_at"]
        tech.request("production-finish",dict(order_id=order,id=task["id"]))
    print("PASS common preparation waits for sibling scan or sample, rejects stale input revision, starts after verification")


if __name__=="__main__":
    f=exercise()
    shared(f)
    toggle(f["lab"],False)
