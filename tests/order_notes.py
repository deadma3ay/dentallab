"""Private order notes do not enter clinic messages, inbox, notifications or another lab."""
from uuid import uuid4
import quality_checks as qc
from smoke import Client,owner_token


def exercise(f):
    owner,admin,tech=qc.prepare(f)
    order=qc.create(f,owner,tech,["11"],False)
    doctor,other,clinic,foreign=Client(),Client(),Client(),Client()
    for actor,link in zip([doctor,other,clinic],[*f["doctors"][:2],"clinic"]):
        token=owner.request("invite",dict(clinic_doctor_id=link,id=f["clinic"]))["token"]
        actor.register("Тест",token,f["password"])
    foreign.register("Другая лаборатория",owner_token(),f["password"])
    note="Внутренняя запись "+uuid4().hex
    data=dict(id=order,note=note)
    for actor in [tech,doctor,other,clinic]:
        actor.request("order-notes",id=order,expect=403)
        actor.request("order-note",data,expect=403)
    foreign.request("order-notes",id=order,expect=404)
    foreign.request("order-note",data,expect=404)
    other.request("order-chat",id=order,expect=404)
    admin.request("message",dict(data,body="Wrong channel"),expect=422)
    admin.request("order-note",dict(id=order,body=note),expect=422)
    for body in ["   ","т"*3001]:
        admin.request("order-note",dict(id=order,note=body),expect=422)
    before=clinic.request("notifications",summary="1")["unread"]
    request=str(uuid4())
    result=admin.request("order-note",data,key=request)
    assert admin.request("order-note",data,key=request)==result
    private=owner.request("order-notes",id=order)["rows"]
    assert len(private)==1 and private[0]["body"]==note and private[0]["id"]==result["id"]
    assert before==clinic.request("notifications",summary="1")["unread"]
    for actor in (owner,admin,doctor,clinic):
        assert not actor.request("order-chat",id=order)["rows"]
        assert note not in str(actor.request("order",id=order))
        assert note not in str(actor.request("inbox"))
        assert note not in str(actor.request("notifications"))
    print("Private OK. Staff only, other doctor and lab denied, retry created one note, no client notification or leak.")
    owner.request("message",dict(id=order,body="Срок подтверждён"))
    assert clinic.request("notifications",summary="1")["unread"]==before+1
    doctor.request("message",dict(id=order,body="Спасибо"))
    chat=admin.request("order-chat",id=order)
    assert [r["body"] for r in chat["rows"]]==["Спасибо","Срок подтверждён"]
    assert clinic.request("order-chat",id=order)==chat==doctor.request("order-chat",id=order)
    assert not chat["older"] and len(doctor.request("order",id=order)["messages"])==2
    assert len(admin.request("order-notes",id=order)["rows"])==1
    for i in range(50):
        owner.request("order-note",dict(id=order,note="Тест "+str(i)))
    page=admin.request("order-notes",id=order)
    assert len(page["rows"])==50 and page["rows"][0]["body"]=="Тест 49"
    tail=admin.request("order-notes",id=order,before=page["older"])
    assert tail["rows"]==private and not tail["older"]
    admin.request("order-notes",id=order,before="-1",expect=422)
    assert clinic.request("order-chat",id=order)==chat
    print("Chat OK. One notice, doctor reply, two public messages. 51 private notes on two pages with no repeats.")


if __name__=="__main__":
    f=qc.setup()
    try:
        exercise(f)
    finally:
        qc.toggle(f["lab"],False)
