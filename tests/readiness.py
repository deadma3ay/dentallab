"""An estimate uses a read-only snapshot and never commits a due date or a reservation."""
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from supply_roles import sign_in


def seed(f):
    owner=sign_in(f["email"],f["password"])
    branch=dict(id=f["branch"],clinic=f["clinic"],name="Центральный",address="Тестовая, 1",
                opens_at="10:00",closes_at="17:00",revision=1)
    saved=owner.request("clinic-branch",branch)
    branch.update(saved)
    settings=owner.request("journal-calendar")
    assert settings["branches"][0]["id"]==f["branch"]
    f["tech"]=settings["staff"][0]["id"]
    f["branch_revision"]=saved["revision"]
    return owner,branch


def exercise(f):
    owner,branch=seed(f)
    admin,tech=[sign_in(f[k],f["password"]) for k in ("administrator","technician")]
    today=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date()
    tomorrow=(today+timedelta(days=1)).isoformat()
    after=(today+timedelta(days=2)).isoformat()
    start=after+"T09:00"
    weekly=[dict(tech="",start="09:00",end="17:00",days=list(range(1,8)))]
    config=dict(weekly=weekly,enabled=True,qc=5,revision=0,closures=[dict(tech="",**{"from":today.isoformat(),"until":tomorrow})],
                roads=[dict(branch=f["branch"],revision=f["branch_revision"],inbound=60,outbound=30)])
    save="journal-calendar-save"
    action="journal-forecast"
    item=dict(catalog_id=f["catalog"],kind="single",quantity=2,input_kinds=["digital","digital"])
    draft=dict(clinic=f["clinic"],branch=f["branch"],handover_mode="self",works=[item])
    def forecast(**patch):
        return admin.request(action,dict(draft,**patch))
    assert forecast()==dict(enabled=False)
    for who in [admin,tech]:
        who.request(save,config,expect=403)
        who.request("journal-calendar",expect=403)
    tech.request(action,draft,expect=403)
    owner.request(save,dict(config,weekly=weekly*2),expect=422)
    owner.request(save,dict(config,weekly=[]),expect=422)
    owner.request(save,dict(config,roads=[dict(config["roads"][0],revision=1)]),expect=409)
    assert owner.request(save,config)["revision"]==1
    owner.request(save,config,expect=409)
    before=admin.request("journal")["count"]
    a=forecast()
    assert a["ready_at"]==after+"T09:25" and a["assume_scan"] and a["minutes"]==30 and a["queue"]==0,a
    assert a["stages"][2]["start"]==after+"T09:10" and len(a["stages"])==4
    toggle(f["lab"],False)
    assert owner.request("journal-calendar")["calendar"]["revision"]==1
    ordinary=forecast(works=[dict(catalog_id=f["catalog"],kind="single",quantity=2,source="digital")])
    assert ordinary["ready_at"]==a["ready_at"] and ordinary["assume_scan"]
    physical=dict(catalog_id=f["catalog"],kind="single",quantity=2,source="physical")
    assert forecast(works=[physical],sample_mode="pending")["reason"]
    assert forecast(works=[physical],sample_mode="here")["ready_at"]==a["ready_at"]
    admin.request("journal-calendar",expect=403)
    admin.request(save,dict(config,revision=1),expect=403)
    tech.request(action,draft,expect=403)
    assert owner.request(save,dict(config,revision=1))["revision"]==2
    toggle(f["lab"],True)
    b=forecast(handover_mode="delivery")
    assert b["delivery_at"]==after+"T10:00" and b["ready_at"]==a["ready_at"]
    assert forecast(available_at=after+"T16:50")["ready_at"]==(today+timedelta(days=3)).isoformat()+"T09:15"
    mixed=dict(item,input_kinds=["digital","both"])
    assert "reason" in forecast(works=[mixed])
    c=forecast(works=[mixed],sample_mode="collect",visit_date=after,window_to="11:00",handover_mode="delivery")
    assert c["ready_at"]==after+"T12:15" and c["delivery_at"]==after+"T12:45" and c["inputs_at"]==after+"T12:00",c
    bridge=dict(item,kind="bridge",quantity=3,input_kinds=["digital"])
    assert forecast(works=[bridge])["ready_at"]==after+"T09:35"
    assert not admin.request("journal-draft")["body"] and admin.request("journal")["count"]==before
    assert f["tech"] not in str(a) and "price" not in str(a)
    scope=dict(clinic=f["clinic"],doctor_id=f["doctors"][0],catalog_id=f["catalog"])
    q=admin.request("journal-quote",**scope)
    accepted=admin.request("journal-create",dict(scope,branch=f["branch"],teeth=["11","12"],shade="A2",due_on=after,
        kind="single",source="digital",handover_mode="self",version=q["version"]))
    busy=forecast()
    assert busy["queue"]==2 and busy["checks"]==2 and busy["ready_at"]==after+"T09:45",busy
    assert admin.request("journal",id=accepted["id"])["due_on"]==after
    owner.request("clinic-branch",dict(branch,address="Изменённый адрес"))
    assert "reason" in forecast(handover_mode="delivery")
    unknown=owner.request("catalog-item",dict(name="Без маршрута",sku="NO-STEPS",price="250",unit="шт."))["id"]
    assert "маршрут" in forecast(works=[dict(item,catalog_id=unknown)])["reason"]
    mat,extra=[owner.request("material",dict(name=name,sku=code,unit="г",minimum="0",target="0"))["id"]
               for name,code in [("Блок","Z"),("Краска","X")]]
    owner.request("stock-receipt",dict(material=mat,quantity="2",unit_cost="100",note="Для проверки"))
    owner.request("production-template",dict(id=f["catalog"],steps=[dict(name="Фрезеровка",minutes=10,
        technician_id=f["tech"],material_id=mat,quantity="1",extra_materials=[dict(material_id=extra,quantity="0.5")])]))
    assert "Краска" in forecast()["reason"]
    owner.request("stock-expiry-policy",dict(material=extra,block_expired=True))
    owner.request("stock-receipt",dict(material=extra,quantity="1",unit_cost="10",note="До операции",expires_on=tomorrow,lot="EXP"))
    assert "Краска" in forecast()["reason"]
    owner.request("stock-receipt",dict(material=extra,quantity="1.5",unit_cost="10",note="Для проверки",lot="NEW"))
    for _ in range(2):
        assert forecast()["ready_at"]==busy["ready_at"]
    assert "Блок" in forecast(works=[bridge])["reason"]
    owner.request(save,dict(config,revision=2,roads=[],enabled=False))
    assert forecast()==dict(enabled=False)
    saved=admin.request("journal-draft-save",dict(body=dict(clinic=f["clinic"],available_at=start)))
    assert admin.request("journal-draft")["body"]["available_at"]==start
    admin.request("journal-draft-clear",dict(revision=saved["revision"]))
    print("OK calendar conflicts, permissions, QC alongside production, bridge, queue, scan and pickup, branch hours, stale road, expiry, multiple supplies, no writes")


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
