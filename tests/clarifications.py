"""Confirm missing specifications through the selected doctor's portal only."""
import uuid
import secrets
from journal_shift import setup, toggle
from portal_intake import send
from smoke import Client, owner_token
from supply_roles import sign_in, invite as invite_member


def browser_fixture():
    """Create just the owner, administrator and doctor for the two browser contexts."""
    secret=secrets.token_urlsafe(24)
    owner=Client()
    email=owner.register("Приём заявок · тест",owner_token(),secret)
    lab=owner.session()["lab_id"]
    _,profile=invite_member(owner,"administrator",secret,uuid.uuid4().hex[:8])
    clinic=owner.request("clinic",dict(name="Белая линия"))["id"]
    branch=owner.request("clinic-branch",dict(clinic=clinic,name="Центральный",address="Тестовая, 1"))["id"]
    doctor=owner.request("clinic-doctor",dict(clinic=clinic,name="Смирнова"))["id"]
    toggle(lab,True)
    try:
        return prepare(dict(email=email,administrator=profile["email"],password=secret,lab=lab,
                            clinic=clinic,branch=branch,doctors=[doctor]))
    except Exception:
        toggle(lab,False)
        raise


def prepare(f):
    owner=sign_in(f["email"],f["password"])
    assert owner.session()["lab_id"]==f["lab"] and owner.session()["journal"]
    assert owner.request("journal",filter="all")["count"]==0 and f["email"].endswith("@example.test")
    doctor=Client()
    f["doctor"]=doctor.register("Смирнова",owner.request("invite",dict(id=f["clinic"],clinic_doctor_id=f["doctors"][0]))["token"],f["password"])
    item=owner.request("catalog-item",dict(name="Коронка на импланте",sku="QA-CLAR",unit="шт.",price="4700",
        material="Цирконий",journal_kind="single",implant_required=True))["id"]
    owner.request("production-template",dict(id=item,steps=[dict(name="Моделирование",minutes=12)]))
    f["item"]=item
    f["order"]=send(f,doctor,[dict(catalog_id=item,quantity=1,teeth="11"),dict(catalog_id=item,quantity=1,shade="B2",implant_system="QA 2")])
    return f


def exercise(f):
    owner,admin,doctor,tech=[sign_in(f[k],f["password"]) for k in ("email","administrator","doctor","technician")]
    oid=f["order"]
    def invite(name,profile="clinic"):
        client=Client()
        client.register(name,owner.request("invite",dict(id=f["clinic"],clinic_doctor_id=profile))["token"],f["password"])
        return client
    other=invite("Ким",f["doctors"][1])
    shared=invite("Клиника")
    another=invite("Второй вход врача",f["doctors"][0])
    def notices(client,kind):
        return [r for r in client.request("notifications",unread=1)["rows"] if r["type"]==kind and r["reference_id"]==oid]
    def details(): return admin.request("journal",id=oid)
    def intake(): return details()["intake"]
    def accept(): return dict(id=oid,status="accepted",intake_version=intake()["version"])
    def question():
        return dict(id=oid,recipient_id=doctor.session()["id"],question="Подтвердите параметры, пожалуйста.",intake_version=intake()["version"])
    rule=dict(kind="question",lead_id=admin.session()["id"],backup_id=owner.session()["id"],enabled=True,minutes=15,revision=0)
    admin.request("order-wait-rule",rule,expect=403)
    owner.request("order-wait-rule",dict(rule,lead_id=rule["backup_id"]),expect=422)
    owner.request("order-wait-rule",dict(rule,lead_id=doctor.session()["id"]),expect=422)
    owner.request("order-wait-rule",dict(rule,minutes=0),expect=422)
    assert owner.request("order-wait-rule",rule)["revision"]==1
    owner.request("order-wait-rule",rule,expect=409)
    assert owner.request("staff")["wait_rules"][0]["minutes"]==15
    info=intake()
    assert details()["command"]=="clarify"
    assert [r["fields"] for r in info["missing"]]==[["shade","implant_system"],["teeth"]]
    assert len(info["recipients"])==2 and all(r["personal"] for r in info["recipients"])
    assert "accepted" not in admin.request("order",id=oid)["next"]
    old=accept()
    admin.request("status",old,expect=409)
    bad=question()
    admin.request("order-clarify",dict(bad,recipient_id=other.session()["id"]),expect=403)
    admin.request("order-clarify",dict(bad,recipient_id=shared.session()["id"]),expect=403)
    tech.request("order-clarify",bad,expect=403)
    key=str(uuid.uuid4())
    asked=admin.request("order-clarify",bad,key=key)
    assert admin.request("journal-question-state",id=oid)=={"request_id":asked["id"]}
    doctor.request("journal-question-state",id=oid,expect=403)
    assert admin.request("order-clarify",bad,key=key)==asked
    owner.request("order-clarify",bad,expect=409)
    other.request("order",id=oid,expect=404)
    assert not shared.request("order",id=oid)["clarifications"] and not another.request("order",id=oid)["clarifications"]
    assert len(notices(doctor,"clarification_question"))==1
    wait,=details()["waits"]
    assert wait["kind"]=="question" and not wait["closed_at"] and not wait["overdue"]
    own=admin.request("journal",wait="mine",filter="attention")
    assert own["count"]==1 and own["has_waits"] and own["rows"][0]["command"]=="await-answer"
    assert own["rows"][0]["wait"]["kind"]=="question" and own["rows"][0]["wait"]["mine"]
    assert not owner.request("journal",wait="mine")["count"] and not owner.request("journal",wait="stock")["count"]
    assert admin.request("journal",wait="question",q="Смирнова")["count"]==1
    doctor.request("journal",wait="mine",expect=403)
    tech.request("journal",wait="active",expect=403)
    assert len(notices(admin,"wait_lead_question"))==1 and not notices(owner,"wait_backup_question")
    assert not notices(doctor,"wait_lead_question") and not notices(doctor,"wait_backup_question")
    assert not notices(another,"clarification_question") and not notices(shared,"clarification_question")
    doctor.request("message",dict(id=oid,body="Сейчас посмотрю"))
    doctor.request("order-catalog",dict(id=oid,items=[dict(catalog_id=f["item"],quantity=1)]),expect=409)
    assert details()["command"]=="await-answer" and intake()["pending"]
    row,=admin.request("journal",filter="attention")["rows"]
    assert row["waiting_since"] and row["command"]=="await-answer"
    owner.request("status",accept(),expect=409)
    ticket,=doctor.request("order",id=oid)["clarifications"]
    assert ticket["id"]==asked["id"] and ticket["question"]==bad["question"]
    a,b=ticket["required_fields"]
    first=dict(item_id=a["item_id"],implant_system="QA 1",shade="A2")
    second=dict(item_id=b["item_id"],teeth="12")
    reply=dict(id=oid,request_id=asked["id"],answers=[first,second],comment="Параметры подтверждаю")
    for client in (another,shared,admin):
        client.request("order-clarification-answer",reply,expect=403)
    for wrong in ([first],[second,first],[dict(first,teeth="13"),second],
                  [first,dict(second,teeth="19")],[first,dict(second,teeth="11 11")]):
        doctor.request("order-clarification-answer",dict(reply,answers=wrong),expect=422)
    assert not details()["items"][0]["shade"]
    key=str(uuid.uuid4())
    sent=doctor.request("order-clarification-answer",reply,key=key)
    assert details()["waits"][0]["closed_reason"]=="ended" and not notices(admin,"wait_lead_question")
    assert not admin.request("journal",wait="mine")["count"]
    assert admin.request("journal-question-state",id=oid)=={"request_id":None}
    assert admin.request("journal-question-state",id=oid,watch=asked["id"])["answer"]["comment"]==reply["comment"]
    assert admin.request("journal-question-state",id=oid,watch=str(uuid.uuid4()))=={"request_id":None}
    assert doctor.request("order-clarification-answer",reply,key=key)==sent
    doctor.request("order-clarification-answer",reply,expect=409)
    assert len(notices(admin,"clarification_answer"))==1 and not notices(doctor,"clarification_question")
    assert not notices(owner,"clarification_answer")
    updated=details()
    assert updated["command"]=="accept" and updated["status"]=="new" and updated["answer_received"]
    assert [(i["teeth"],i["shade"],i["implant_system"]) for i in updated["items"]]==[("11","A2","QA 1"),("12","B2","QA 2")]
    assert not updated["planned_production"] and int(updated["total"])==940000
    admin.request("status",old,expect=409)
    admin.request("status",accept())
    order=owner.request("order",id=oid)
    assert len(order["tasks"])==2 and order["clarifications"][0]["state"]=="answered"
    print("U02 selected recipient, 2 positions, 3 fields, independent chat, stale and duplicate checks, 2 tasks after acceptance")

    ready=dict(catalog_id=f["item"],quantity=1,teeth="21",shade="A1",implant_system="QA 3")
    oid=send(f,doctor,[ready])
    assert details()["command"]=="accept" and details()["items"][0]["implant_system"]=="QA 3"
    admin.request("status",accept())
    oid=send(f,doctor,[dict(ready,shade="")])
    initial=question()
    asked=admin.request("order-clarify",initial)
    admin.request("order-clarification-withdraw",dict(id=oid,request_id=asked["id"],reason="Врач позвонил"))
    doctor.request("order-clarification-answer",dict(id=oid,request_id=asked["id"],comment="Поздно"),expect=409)
    owner.request("order-clarify",initial,expect=409)
    record=dict(id=oid,intake_version=intake()["version"],source="Врач, телефон",confirmed=True,
        answers=[dict(item_id=intake()["missing"][0]["item_id"],shade="A3")])
    admin.request("order-clarification-record",dict(record,confirmed=False),expect=422)
    admin.request("order-clarification-record",record)
    assert details()["command"]=="accept" and details()["items"][0]["shade"]=="A3"
    assert [r["state"] for r in admin.request("order",id=oid)["clarifications"]]==["recorded","withdrawn"]
    asked=admin.request("order-clarify",question())
    owner.request("status",dict(id=oid,status="canceled"))
    assert not notices(doctor,"clarification_question")
    doctor.request("order-clarification-answer",dict(id=oid,request_id=asked["id"],comment="Отмена"),expect=409)
    print("Complete application accepted in one step. Recall, manual receipt, cancellation and closed notices OK.")


if __name__=="__main__":
    f=setup()
    try:
        exercise(prepare(f))
    finally:
        toggle(f["lab"],False)
