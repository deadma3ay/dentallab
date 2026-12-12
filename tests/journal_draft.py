"""U07. Private resumable work in progress, compare-and-set and transactional acceptance."""
import uuid
from datetime import datetime
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from supply_roles import sign_in


def exercise(f):
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    owner,admin,tech=[sign_in(f[k],f["password"]) for k in ("email","administrator","technician")]
    tech.request("journal-draft",expect=403)
    tech.request("journal-draft-save",{},expect=403)
    assert not admin.request("journal-draft")["body"]
    before=admin.request("journal")
    body=dict(clinic=f["clinic"],branch=f["branch"],doctor=f["doctors"][0],
        item=dict(id=f["catalog"],name="stale",price=1),teeth=["11","12"],kind="single",shade="A2",due=day,
        note="QA заметка",mode="self",input="custom",custom={"Зуб 11":"digital","Зуб 12":"physical"},
        plan=dict(mode="collect",contact="QA контакт",visit_date=day,window_from="14:00",window_to="15:00"),
        price=1)
    first=dict(body=body,revision=None)
    key=str(uuid.uuid4())
    created=admin.request("journal-draft-save",first,key=key)
    assert created==admin.request("journal-draft-save",first,key=key)
    saved=admin.request("journal-draft")["body"]
    assert saved["note"]==body["note"] and saved["teeth"]==body["teeth"] and saved["plan"]==body["plan"]
    assert saved["item"]["name"]=="Коронка ZrO₂" and "price" not in saved and "price" not in saved["item"]
    assert admin.request("journal")==before
    assert owner.request("journal-draft")["body"] is None
    owner.request("journal-draft-clear",dict(revision=created["revision"]),expect=409)
    private=owner.request("journal-draft-save",dict(body=dict(clinic=f["clinic"],note="QA владелец")))
    admin.request("journal-draft-save",first,expect=409)
    admin.request("journal-draft-save",dict(body=dict(body,branch=str(uuid.uuid4())),revision=created["revision"]),expect=422)
    updated=admin.request("journal-draft-save",dict(revision=created["revision"],
        body=dict(body,input="digital",plan={},custom={},note="QA новая заметка")))
    assert updated["revision"]!=created["revision"]
    admin.request("journal-draft-clear",dict(revision=created["revision"]),expect=409)
    scope=dict(clinic=f["clinic"],catalog_id=f["catalog"],doctor_id=f["doctors"][0])
    quote=admin.request("journal-quote",**scope)
    submit=dict(scope,branch=f["branch"],version=quote["version"],kind="single",handover_mode="self",
        teeth=body["teeth"],due_on=day,shade=body["shade"],note="QA новая заметка",draft_revision=updated["revision"])
    admin.request("journal-create",dict(submit,draft_revision=created["revision"]),expect=409)
    admin.request("journal-create",dict(submit,version="0"*64),expect=409)
    admin.request("journal-create",submit,expect=422)
    submit["input_kinds"]=["digital","digital"]
    assert admin.request("journal-draft")["revision"]==updated["revision"]
    key=str(uuid.uuid4())
    order=admin.request("journal-create",submit,key=key)
    assert order==admin.request("journal-create",submit,key=key)
    admin.request("journal-create",submit,expect=409)
    assert admin.request("journal-draft")["body"] is None
    assert len(admin.request("journal",id=order["id"])["items"])==2 and order["total"]==900000
    assert owner.request("journal-draft")["body"]["note"]=="QA владелец"
    owner.request("journal-draft-clear",dict(revision=private["revision"]))
    assert not owner.request("journal-draft")["body"]
    print("OK private draft, competing tab, clinic isolation, failed acceptance rollback, single order on replay, independent discard")

    # An unlinked pickup must never silently override another selected clinic.
    other=owner.request("clinic",dict(name="Другой заказчик"))["id"]
    branch=owner.request("clinic-branch",dict(clinic=f["clinic"],name="Север",address="Тестовая, 12"))["id"]
    pickup=admin.request("logistics-new",dict(clinic=f["clinic"],branch=f["branch"],kind="pickup",
        visit_date=day,window_from="14:00",window_to="16:00",contact="Стойка"))["id"]
    base=dict(title="Физическая модель",pickup=pickup,priority="normal",source="physical",
        due_on=day,doctor_id=f["doctors"][0],items=[dict(catalog_id=f["catalog"],quantity=1)])
    admin.request("new-order",dict(base,clinic=other),expect=409)
    admin.request("new-order",dict(base,clinic=f["clinic"],branch=branch),expect=409)
    assert not admin.request("logistics-item",id=pickup)["order_id"]
    correct=admin.request("new-order",dict(base,clinic=f["clinic"],branch=f["branch"]))["id"]
    assert admin.request("logistics-item",id=pickup)["order_id"]==correct
    print("UX17 OK. Mismatched clinic and branch rejected, correct pickup linked once.")


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
