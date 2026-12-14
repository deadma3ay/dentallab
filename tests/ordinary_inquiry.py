"""An ordinary lab can request parameters from just the responsible clinic account."""
import secrets
import uuid
from smoke import Client, owner_token
from supply_roles import invite
from portal_intake import send


def fixture():
    secret=secrets.token_urlsafe(24)
    owner=Client()
    owner.register("Проверочная лаборатория",owner_token(),secret)
    assert not owner.session().get("journal")
    admin,_=invite(owner,"administrator",secret,uuid.uuid4().hex[:8])
    clinic=owner.request("clinic",dict(name="Клиника «Орион»"))["id"]
    branch=owner.request("clinic-branch",dict(clinic=clinic,name="Центральный",address="Тестовая, 1"))["id"]
    person=owner.request("clinic-doctor",dict(clinic=clinic,name="Орлова Анна"))["id"]
    doctor=Client()
    doctor.register("Орлова Анна",owner.request("invite",dict(id=clinic,clinic_doctor_id=person))["token"],secret)
    sku=owner.request("catalog-item",dict(name="Коронка",sku="DEMO-CASE",price="4800",unit="шт.",
        journal_kind="single",material_rule="required"))["id"]
    owner.request("production-template",dict(id=sku,steps=[dict(name="Моделирование",minutes=12)]))
    f=dict(clinic=clinic,branch=branch,sku=sku,person=person)
    f["order"]=send(f,doctor,[dict(catalog_id=sku,quantity=1)])
    return dict(email=owner,administrator=admin,doctor=doctor),f


def browser_fixture():
    users,f=fixture()
    owner=users["email"]
    shared=Client()
    shared.register("Клиника «Орион»",owner.request("invite",dict(id=f["clinic"]))["token"],secrets.token_urlsafe(24))
    users["shared"]=shared
    data=dict(clinic=f["clinic"],branch=f["branch"],priority="normal",source="digital",due_on="2031-02-01")
    other=owner.request("clinic-doctor",dict(clinic=f["clinic"],name="Другой врач"))["id"]
    f["offline"]=owner.request("new-order",dict(data,title="Уточнение",doctor_id=other,
        items=[dict(catalog_id=f["sku"],quantity=1,teeth="14",shade="A2")]))["id"]
    f["waiting"]=owner.request("new-order",dict(data,title="Ждём файл",
        items=[dict(name="Работа",quantity=1,price="300")]))["id"]
    owner.request("status",dict(id=f["waiting"],status="waiting"))
    return users,f


def exercise():
    users,f=fixture()
    owner,admin,doctor=users.values()
    oid=f["order"]
    def card(who=admin):
        return who.request("order",id=oid)
    def row(who):
        return next(r for r in who.request("orders")["rows"] if r["id"]==oid)
    def action(who):
        action=next((r["office_action"] for r in who.request("orders",status="attention")["rows"] if r["id"]==oid),None)
        assert row(who)["office_action"]==action
        return action
    assert action(admin)==action(owner)=="intake"
    admin.request("journal",expect=403)
    assert row(admin)["missing_fields"]==1 and "missing_fields" not in row(doctor)
    inquiry=card()["inquiry"]
    required,=inquiry["missing"]
    assert required["fields"]==["teeth","shade","material"] and not card()["intake"]
    assert "accepted" not in card()["next"] and "inquiry" not in card(doctor)
    admin.request("status",dict(id=oid,status="accepted"),expect=409)
    person=doctor.session()["id"]
    question=dict(id=oid,recipient_id=person,intake_version=inquiry["version"],question="Уточните параметры коронки")
    admin.request("order-clarify",dict(question,recipient_id=admin.session()["id"]),expect=403)
    admin.request("order-clarify",dict(question,intake_version="0"*64),expect=409)
    key=str(uuid.uuid4())
    sent=admin.request("order-clarify",question,key=key)
    assert admin.request("order-clarify",question,key=key)==sent
    owner.request("order-clarify",question,expect=409)
    assert row(doctor)["reply_requested"] and row(admin)["waiting_since"]
    assert action(owner) is None and action(admin) is None
    assert admin.request("journal-question-state",id=oid)["request_id"]==sent["id"]
    doctor.request("journal-question-state",id=oid,expect=403)
    assert card(doctor)["clarifications"][0]["question"]==question["question"]
    assert "accepted" not in card()["next"]
    owner.request("status",dict(id=oid,status="accepted"),expect=409)
    answer=dict(item_id=required["item_id"],teeth="21",shade="A2",material="Диоксид циркония")
    reply=dict(id=oid,request_id=sent["id"],answers=[answer],comment="Параметры подтверждены")
    shared=Client()
    shared.register("Общий кабинет",owner.request("invite",dict(id=f["clinic"]))["token"],secrets.token_urlsafe(24))
    assert not row(shared)["reply_requested"] and not card(shared)["clarifications"]
    shared.request("order-clarification-answer",reply,expect=403)
    doctor.request("order-clarification-answer",dict(reply,answers=[dict(answer,teeth="19")]),expect=422)
    doctor.request("order-clarification-answer",dict(reply,answers=[dict(answer,price=10)]),expect=422)
    doctor.request("order-clarification-answer",reply)
    doctor.request("order-clarification-answer",reply,expect=409)
    assert not row(doctor)["reply_requested"] and row(admin)["answer_received"]
    assert action(admin)=="intake"
    assert admin.request("journal-question-state",id=oid,watch=sent["id"])["answer"]["comment"]==reply["comment"]
    checked=card()
    assert checked["status"]=="new" and not checked["inquiry"]["missing"] and checked["total"]==480000
    assert all(checked["items"][0][k]==answer[k] for k in ("teeth","shade","material"))
    admin.request("order-clarify",question,expect=409)
    admin.request("status",dict(id=oid,status="accepted",inquiry_version=inquiry["version"]),expect=409)
    admin.request("status",dict(id=oid,status="accepted"),expect=409)
    admin.request("status",dict(id=oid,status="accepted",inquiry_version=checked["inquiry"]["version"]))
    job=card(owner)
    assert job["planned_production"] and len(job["tasks"])==1 and not job["tasks"][0]["source_ready"]
    assert action(admin) is None and action(owner)=="source"
    assert job["clarifications"][0]["state"]=="answered"
    print("Ordinary intake OK. One recipient, missing fields, no duplicate, validated reply, payment and scan gates.")

    # A named doctor without access must not be silently replaced by the shared account.
    other=owner.request("clinic-doctor",dict(clinic=f["clinic"],name="Другой врач"))["id"]
    order=owner.request("new-order",dict(title="Уточнение",source="physical",clinic=f["clinic"],branch=f["branch"],
        doctor_id=other,due_on="2031-02-01",priority="normal",items=[dict(catalog_id=f["sku"],quantity=1)]))["id"]
    info=owner.request("order",id=order)["inquiry"]
    assert info["recipients"]==[]
    answer["item_id"]=info["missing"][0]["item_id"]
    record=dict(id=order,intake_version=info["version"],answers=[answer],source="Врач, по телефону",confirmed=True)
    owner.request("order-clarification-record",dict(record,confirmed=False),expect=422)
    owner.request("order-clarification-record",record)
    assert owner.request("order",id=order)["clarifications"][0]["state"]=="recorded"
    print("Manual receipt OK. No unintended recipients, source and confirmation required.")

    # Older orders can already be waiting, with no pending question and no missing fields.
    older=owner.request("new-order",dict(title="Ждём файл",source="digital",clinic=f["clinic"],branch=f["branch"],
        due_on="2031-02-01",priority="normal",items=[dict(name="Работа",quantity=1,price="300")]))["id"]
    admin.request("status",dict(id=older,status="waiting"))
    before=admin.request("order",id=older)["inquiry"]
    assert not before["missing"] and [u["id"] for u in before["recipients"]]==[shared.session()["id"]]
    request=dict(id=older,recipient_id=shared.session()["id"],intake_version=before["version"],question="Когда будет скан?")
    asked=admin.request("order-clarify",request)["id"]
    reply=dict(id=older,request_id=asked,answers=[],comment="Завтра")
    shared.request("order-clarification-answer",dict(reply,comment=""),expect=422)
    admin.request("order-clarification-withdraw",dict(id=older,request_id=asked,reason="Получили другой файл"))
    shared.request("order-clarification-answer",reply,expect=409)
    again=admin.request("order",id=older)["inquiry"]
    request["intake_version"]=again["version"]
    reply["request_id"]=admin.request("order-clarify",request)["id"]
    shared.request("order-clarification-answer",reply)
    latest=owner.request("order",id=older)
    assert latest["status"]=="new" and latest["clarifications"][0]["comment"]=="Завтра"
    admin.request("status",dict(id=older,status="accepted",inquiry_version=again["version"]),expect=409)
    print("Existing waiting order OK. Shared account, recall, reply, stale acceptance refused.")


if __name__=="__main__":
    exercise()
