"""One clinic owner can revoke and restore only their own membership."""
import json
import uuid
from journal_shift import setup, toggle
from smoke import Client, owner_token
from supply_roles import sign_in


def exercise(f):
    owner=sign_in(f["email"],f["password"])
    admin=sign_in(f["administrator"],f["password"])
    clinic=f["clinic"]
    first,second=f["doctors"]
    other=Client()
    other.register("Вторая лаборатория",owner_token(),f["password"])
    away=other.request("clinic",dict(name="Вторая клиника"))["id"]
    standalone=Client()
    scope=dict(id=clinic,clinic_doctor_id=first)
    join="clinic-workspace-invite"
    cancel="clinic-workspace-invite-revoke"
    grant="clinic-workspace-profile"
    revoke="clinic-workspace-revoke"
    restore="clinic-workspace-restore"
    def listing(c=owner,cid=clinic):
        return c.request("clinic-workspace-members",id=cid)
    def row(c=owner,cid=clinic):
        return listing(c,cid)["members"][0]
    def ref(member,cid=clinic):
        return dict(id=member["id"],clinic=cid,version=member["version"])

    for value in [{},{"clinic_doctor_id":None},{"clinic_doctor_id":""},{"clinic_doctor_id":" "}]:
        owner.request("invite",dict(value,id=clinic),expect=422)
        owner.request(join,dict(value,clinic=clinic,email="test@example.test"),expect=422)
    key=str(uuid.uuid4())
    one_time=owner.request("invite",scope,key=key)["token"]
    owner.request("invite",scope,key=key,expect=409)
    invites=listing()["pending"]
    assert len(invites)==1 and invites[0]["kind"]=="register" and one_time not in json.dumps(invites)
    remove=dict(id=invites[0]["id"],kind="register",clinic=clinic)
    other.request(cancel,dict(remove,clinic=away),expect=404)
    owner.request(cancel,remove)
    standalone.session()
    standalone.request("register",dict(token=one_time,name="Отменено",email="gone@example.test",password=f["password"]),expect=403)
    assert not listing()["pending"]
    person=Client()
    login=person.register("Сотрудник клиники",owner.request("invite",scope)["token"],f["password"])
    root=person.session()
    draft=dict(title="Наряд",source="digital",priority="normal",due_on="2031-02-01",
               items=[dict(name="Коронка",price="2500",quantity=1)])
    main=person.request("new-order",dict(draft,branch=f["branch"]))["id"]
    hidden=owner.request("new-order",dict(draft,clinic=clinic,branch=f["branch"],doctor_id=second))["id"]
    person.request("order",id=hidden,expect=404)
    original=ref(row())
    for action in [revoke,restore,grant]:
        for client in (admin,person):
            client.request(action,original,expect=403)
        other.request(action,dict(original,clinic=away),expect=404)
    owner.request(grant,dict(original,clinic_doctor_id=""),expect=422)
    owner.request(grant,dict(original,clinic_doctor_id="clinic"))
    assert person.session()["clinic_doctor_id"] is None
    person.request("order",id=hidden)
    owner.request(revoke,original,expect=409)
    owner.request(grant,dict(ref(row()),clinic_doctor_id=first))
    assert person.session()["clinic_doctor_id"]==first
    person.request("order",id=hidden,expect=404)

    key=str(uuid.uuid4())
    invitation=dict(clinic=away,email=login,clinic_doctor_id="clinic")
    token=other.request(join,invitation,key=key)["token"]
    other.request(join,invitation,key=key,expect=409)
    assert len(listing(other,away)["pending"])==1
    invitation=person.request("workspace-invite",dict(token=token))
    assert invitation["clinic_id"]==away and invitation["clinic_doctor_id"] is None
    person.request("workspace-accept",dict(token=token))
    peer=person.session()
    assert peer["lab_id"]!=root["lab_id"]
    peer_order=person.request("new-order",draft)["id"]
    before=sign_in(login,f["password"])
    stale=sign_in(login,f["password"])
    key=str(uuid.uuid4())
    removal=ref(row())
    owner.request(revoke,dict(clinic=clinic,id=root["id"]),expect=409)
    saved=owner.request(revoke,removal,key=key)
    assert saved==owner.request(revoke,removal,key=key)
    assert row()["disabled_at"] is not None
    before.request("order",id=main,expect=409)
    assert before.session()["id"]==peer["id"]
    assert person.session()["id"]==peer["id"]
    assert [w["id"] for w in person.request("session")["workspaces"]]==[peer["id"]]
    person.request("workspace-select",dict(id=root["id"]),expect=404)
    person.request("order",id=peer_order)
    person.request("order",id=main,expect=404)
    assert sign_in(login,f["password"]).session()["id"]==peer["id"]
    inactive=ref(row())
    owner.request(restore,inactive,expect=422)
    owner.request(restore,dict(removal,clinic_doctor_id=first),expect=409)
    owner.request(restore,dict(inactive,clinic_doctor_id=first))
    assert row()["disabled_at"] is None
    stale.request("orders",expect=401)
    assert stale.session() is None
    assert person.session()["id"]==peer["id"]
    person.request("workspace-select",dict(id=root["id"]))
    assert person.session()["id"]==root["id"]
    person.request("order",id=main)
    person.request("order",id=hidden,expect=404)
    owner.request(restore,dict(inactive,clinic_doctor_id="clinic"),expect=409)

    oldpeer=sign_in(login,f["password"])
    oldpeer.request("workspace-select",dict(id=peer["id"]))
    oldpeer.session()
    other.request(revoke,ref(row(other,away),away))
    assert person.session()["id"]==root["id"]
    other.request(restore,dict(ref(row(other,away),away),clinic_doctor_id="clinic"))
    oldpeer.request("orders",expect=401)
    assert oldpeer.session() is None
    other.request(revoke,ref(row(other,away),away))
    owner.request(revoke,ref(row()))
    assert person.session() is None
    person.request("login",dict(email=login,password=f["password"]),expect=401)
    owner.request(restore,dict(ref(row()),clinic_doctor_id=first))
    restored=sign_in(login,f["password"])
    assert restored.session()["id"]==root["id"]
    assert [v["id"] for v in restored.request("orders")["rows"]]==[main]
    restored.request("order",id=peer_order,expect=404)
    print("Clinic access OK. Explicit pilot profiles, registration cancellation, invite replays, stale editor, two labs, "
          "primary and linked revocation, stale sessions, restored personal scope, last login off/on.")


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
