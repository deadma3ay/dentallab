"""An archive is scoped to one doctor and requires current work and access checks."""
import uuid
from journal_shift import setup, toggle
from smoke import Client, owner_token
from supply_roles import sign_in


def seed(f):
    owner=sign_in(f["email"],f["password"])
    clinic=f["clinic"]
    first,second=f["doctors"]
    portal=Client()
    invitation=owner.request("invite",dict(id=clinic,clinic_doctor_id=first))["token"]
    email=portal.register("Личный кабинет",invitation,f["password"])
    draft=dict(title="Заказ для проверки архива",branch=f["branch"],source="digital",priority="normal",due_on="2031-02-01",
               items=[dict(name="Коронка",price="2500",quantity=1)])
    order=portal.request("new-order",draft)["id"]
    other=owner.request("new-order",dict(draft,clinic=clinic,doctor_id=second))["id"]
    return owner,portal,email,draft,order,other


def exercise(f):
    owner,portal,email,draft,order,other=seed(f)
    admin=sign_in(f["administrator"],f["password"])
    tech=sign_in(f["technician"],f["password"])
    clinic=f["clinic"]
    first,second=f["doctors"]
    scope=dict(clinic=clinic,id=first)
    def review(c=owner,doctor=first):
        return c.request("clinic-doctor-review",clinic=clinic,id=doctor)
    def confirm(data):
        return dict(clinic=clinic,id=data["doctor"]["id"],active=not data["doctor"]["active"],
                    version=data["version"],review_work=True,review_access=True)
    change="clinic-doctor-active"
    for c in [portal,tech]:
        c.request("clinic-doctor-review",expect=403,**scope)
    foreign=Client()
    foreign.register("Другая лаборатория",owner_token(),f["password"])
    foreign.request("clinic-doctor-review",expect=404,**scope)
    admin_review=review(admin)
    assert admin_review["accounts"]==[] and email not in str(admin_review) and admin_review["account_count"]==1
    admin.request(change,confirm(admin_review),expect=403)
    before=review()
    assert [r["id"] for r in before["orders"]]==[order] and before["accounts"][0]["email"]==email
    owner.request(change,dict(confirm(before),review_access=False),expect=409)
    owner.request(change,dict(confirm(before),review_work=False),expect=409)
    admin_second=review(admin,second)
    admin.request(change,dict(clinic=clinic,id=second,active=False),expect=409)
    assert admin.request(change,confirm(admin_second))["open_count"]==1
    assert owner.request("order",id=other)["doctor_id"]==second
    admin.request(change,confirm(review(admin,second)))
    added=owner.request("new-order",dict(draft,clinic=clinic,doctor_id=first))["id"]
    owner.request(change,confirm(before),expect=409)
    before=review()
    assert set(r["id"] for r in before["orders"])=={order,added}
    link=owner.request("invite",dict(id=clinic,clinic_doctor_id=first))["token"]
    owner.request(change,confirm(before),expect=409)
    peer_clinic=owner.request("clinic",dict(name="Вторая клиника"))["id"]
    invite=lambda clinic,email,doctor:owner.request("clinic-workspace-invite",
        dict(clinic=clinic,email=email,clinic_doctor_id=doctor))["token"]
    own_id=portal.session()["id"]
    pending=invite(clinic,"pending@example.test",first)
    guest=Client()
    guest_email=guest.register("Гость",owner.request("invite",dict(id=peer_clinic,clinic_doctor_id="clinic"))["token"],f["password"])
    home=guest.session()["id"]
    guest.request("workspace-accept",dict(token=invite(clinic,guest_email,first)))
    personal=guest.session()["id"]
    portal.request("workspace-accept",dict(token=invite(peer_clinic,email,"clinic")))
    alt=portal.session()["id"]
    portal.request("workspace-select",dict(id=own_id))
    assert portal.session()["clinic_doctor_id"]==first
    separate=Client()
    separate_email=separate.register("Только врач",owner.request("invite",dict(id=clinic,clinic_doctor_id=first))["token"],f["password"])
    shared=Client()
    shared.register("Общий доступ",owner.request("invite",dict(id=clinic,clinic_doctor_id="clinic"))["token"],f["password"])
    current=review()
    assert current["account_count"]==3 and current["invitations"]==2
    assert pending not in str(current) and link not in str(current)
    key=str(uuid.uuid4())
    result=owner.request(change,confirm(current),key=key)
    assert result==owner.request(change,confirm(current),key=key)
    assert result["expired_invitations"]==2
    separate.request("orders",expect=401)
    assert separate.session() is None
    separate.request("login",dict(email=separate_email,password=f["password"]),expect=401)
    for client,retained,removed in [(portal,alt,own_id),(guest,home,personal)]:
        client.request("orders",expect=409)
        assert client.session()["id"]==retained
        assert [row["id"] for row in client.request("session")["workspaces"]]==[retained]
        client.request("order",id=order,expect=404)
        client.request("workspace-select",dict(id=removed),expect=404)
    assert sign_in(email,f["password"]).session()["id"]==alt
    assert shared.request("order",id=order)["doctor"]=="Смирнова"
    shared.request("new-order",dict(draft,doctor_id=first),expect=404)
    assert owner.request("order",id=order)["doctor_id"]==first
    after=review()
    assert after["invitations"]==0 and after["open_count"]==2 and not after["doctor"]["active"]
    admin.request(change,confirm(review(admin)),expect=403)
    owner.request(change,dict(confirm(after),review_access=False),expect=409)
    owner.request(change,confirm(after))
    assert sign_in(separate_email,f["password"]).request("order",id=order)["doctor_id"]==first
    assert set(r["id"] for r in guest.request("session")["workspaces"])=={home,personal}
    assert [i for i in owner.request("clinic-workspace-members",id=clinic)["pending"] if i["clinic_doctor_id"]==first]==[]
    expired=Client()
    expired.session()
    expired.request("register",dict(token=link,name="Новый вход",email="expired@example.test",password=f["password"]),expect=403)
    print("Doctor archive OK. Stale work and invitations, admin redaction, 2 orders, 3 accounts, 2 expired invitations, "
          "single and linked profiles, both peer workspaces, replay, history and explicit restore.")


if __name__=="__main__":
    fixture=setup()
    try:
        exercise(fixture)
    finally:
        toggle(fixture["lab"],False)
