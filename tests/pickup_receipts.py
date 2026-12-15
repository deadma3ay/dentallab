"""Private Telegram/MAX event envelopes and a local transport double. No network."""
import os
import json
import subprocess
import uuid
from pathlib import Path
from datetime import datetime,timedelta
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from pickup_bots import telegram, max_start, max_message
from smoke import Client, ORIGIN, owner_token
from supply_roles import sign_in


def send(channel,updates,mode="normal"):
    assert ORIGIN=="https://dental.invalid" and os.environ["PGHOST"].startswith("/tmp/dental-check-")
    return json.loads(subprocess.check_output(["php8.5","tests/pickup_reply_fixture.php"],
        input=json.dumps(dict(channel=channel,updates=updates,mode=mode)).encode()))


def prepare():
    assert ORIGIN=="https://dental.invalid" and os.environ["PGHOST"].startswith("/tmp/dental-check-")
    f=setup()
    # Valid shape for generating one-time links. The handler never invokes curl.
    conf={k:dict(token="12345:dummy",username="test_dental",webhook_secret=uuid.uuid4().hex)
        for k in ("telegram","max")}
    Path("server/private/pickup-bots.json").write_text(json.dumps(conf))
    owner=sign_in(f["email"],f["password"])
    admin=sign_in(f["administrator"],f["password"])
    doctor,other=Client(),Client()
    for person,member in zip([doctor,other],f["doctors"]):
        person.register("Врач",owner.request("invite",dict(id=f["clinic"],clinic_doctor_id=member))["token"],f["password"])
    f["contact"]=dict(clinic=f["clinic"],name="Боковой",address="Тестовая 2",contact="Стойка",
        opens_at="10:00",closes_at="12:00")
    f["second"]=owner.request("clinic-branch",f["contact"])["id"]
    assert doctor.session()["standalone_pickup"]
    for row in doctor.request("pickup-bot-settings"):
        assert not row["linked"] and row["enabled"]
        channel=row["channel"]
        code=doctor.request("pickup-bot-connect",dict(channel=channel))["url"].split("?start=")[1]
        event=telegram(421,1,"/start "+code) if channel=="telegram" else max_start(421,1,code)
        assert "подключён" in send(channel,[event])[0]["reply"]
    return f,owner,admin,doctor,other


def request(channel,number,mode="normal",hold=False):
    message=telegram if channel=="telegram" else max_message
    turns=["/pickup","1","12.01.2038","1","1","2"]
    prompts=send(channel,[message(421,number+i,value) for i,value in enumerate(turns)])
    assert "Боковой" in prompts[0]["reply"] and "Центральный" in prompts[0]["reply"]
    assert "Тестовая 2" in prompts[1]["reply"] and "10:00" in prompts[2]["reply"]
    assert "Смирнова" in prompts[-1]["reply"] and "Отправлений: 2" in prompts[-1]["reply"]
    assert "«Адрес»" not in prompts[-1]["reply"]
    confirm=message(421,number+6,"Подтвердить")
    return confirm if hold else (send(channel,[confirm],mode)[0],confirm)


def browser_fixture():
    f,owner,admin,doctor,other=prepare()
    clinic=owner.request("clinic",dict(name="Один филиал"))["id"]
    owner.request("clinic-branch",dict(clinic=clinic,name="Кабинет",address="Тестовая 3",contact="Стойка 3",
        opens_at="09:00",closes_at="17:00"))
    for n,(channel,mode) in enumerate([("telegram","unknown"),("max","offline"),("max","retry")]):
        request(channel,10+n*10,mode)
    return dict(email=owner,administrator=admin,doctor=doctor,other=other)


def exercise():
    f,owner,admin,doctor,other=prepare()
    lab=f["lab"]
    status="pickup-receipts"
    resolve="pickup-receipt-review"
    foreign=Client()
    foreign.register("Вторая лаборатория",owner_token(),f["password"])
    for person in [doctor,other]:
        person.request(status,expect=403)
        person.request(resolve,{},expect=403)
    assert foreign.request(status)["summary"]["total"]==0
    assert owner.request(status)["summary"]["total"]==0
    def queue():
        return admin.request(status)
    def review(row,decision="informed"):
        return dict(request_id=row["request_id"],status=row["status"],attempt=row["attempt"],decision=decision,confirmed=True)
    for n,(channel,mode,calls,expected) in enumerate([
        ("telegram","unknown",1,"unknown"),("max","retry",2,"sent"),("max","offline",2,"failed"),
        ("telegram","error",1,"unknown"),("max","disabled",1,"failed"),("telegram","stalled",0,"stalled")]):
        result,confirm=request(channel,10+n*10,mode)
        assert result["calls"]==calls and "создана" in result["reply"],result
        assert send(channel,[confirm])[0]["calls"]==0
        row=doctor.request("logistics-item",id=result["receipt"])
        assert row["requested_doctor_id"]==f["doctors"][0] and row["address"]=="Тестовая 2"
        other.request("logistics-item",id=result["receipt"],expect=404)
        details=queue()
        assert details["summary"]["total"]==n+1
        assert not any(word in json.dumps(details) for word in ["event_key","reply_context","external","contact","phone","address","dummy"])
        if expected=="sent":
            assert details["summary"]["last_sent"] and details["summary"]["review"]==0
            continue
        pending,=details["rows"]
        assert pending["status"]==expected and pending["request_id"]==row["id"]
        payload=review(pending,"informed" if expected=="failed" else "received")
        foreign.request(resolve,payload,expect=409)
        admin.request(resolve,dict(payload,confirmed=False),expect=422)
        admin.request(resolve,dict(payload,attempt=0),expect=409)
        if expected=="failed":
            admin.request(resolve,review(pending,"received"),expect=422)
        key=str(uuid.uuid4())
        answer=admin.request(resolve,payload,key=key)
        assert answer==admin.request(resolve,payload,key=key)
        owner.request(resolve,payload,expect=409)
        assert not queue()["rows"]
        assert send(channel,[confirm])[0]["calls"]==0
    history=owner.request(status,mode="history")
    assert len(history["rows"])==6 and history["summary"]["review"]==0
    assert len(doctor.request("logistics"))==6 and not other.request("logistics")
    assert all(r["reviewer"] for r in history["rows"] if r["status"]!="sent")
    print("PASS Telegram/MAX doctor pickup, two branches, two places, no duplicate, isolated clinician, no content in queue, bounded retry, uncertain and stalled, tenant review, history")
    # Change contact without changing the address. Old confirmation must fail.
    confirm=request("max",81,hold=True)
    owner.request("clinic-branch",dict(f["contact"],revision=1,id=f["second"],contact="Новая стойка"))
    assert "изменились" in send("max",[confirm])[0]["reply"]
    assert len(doctor.request("logistics"))==6
    delayed,event=request("telegram",100,"skip")
    doctor.request("pickup-bot-disconnect",dict(channel="telegram"))
    assert send("telegram",[event])[0]["calls"]==0
    assert queue()["rows"][0]["issue"]=="obsolete"
    old,event=request("max",115,"old")
    assert old["calls"]==0 and send("max",[event])[0]["calls"]==0
    turns=["/pickup","1","завтра 21","завтра 2","Окно","10:30–11:45","Контакт","Встречает врач","Места","3"]
    before=send("max",[max_message(421,n,value) for n,value in enumerate(turns,160)])
    tomorrow=(datetime.now(ZoneInfo("Asia/Yekaterinburg")).date()+timedelta(days=1)).isoformat()
    assert "завтра 2" in before[1]["reply"] and "Проверьте" in before[2]["reply"]
    assert "Отправлений: 2" in before[3]["reply"] and datetime.fromisoformat(tomorrow).strftime("%d.%m.%Y") in before[3]["reply"]
    assert "Новая стойка" in before[3]["reply"]
    assert "10:30–11:45" in before[-1]["reply"] and "Встречает врач" in before[-1]["reply"] and "Отправлений: 3" in before[-1]["reply"]
    assert "Подготовьте все отправления к 10:30" in before[-1]["reply"]
    assert len(doctor.request("logistics"))==8
    confirm=max_message(421,170,"Подтвердить")
    one,replay,again=send("max",[confirm,confirm,max_message(421,171,"Подтвердить")])
    assert replay["calls"]==0 and one["receipt"]==replay["receipt"] and "уже создана" in again["reply"]
    row=doctor.request("logistics-item",id=one["receipt"])
    assert row["contact"]=="Встречает врач" and row["visit_date"]==tomorrow
    assert row["window_from"][:5]=="10:30" and row["window_to"][:5]=="11:45" and len(row["shipments"])==3
    assert "готовность всех мест к забору с 10:30" in row["events"][0]["note"]
    print("PASS quick tomorrow syntax, limit, window/contact/count edits, explicit confirmation, duplicate and second confirmation, three places")
    confirm=request("max",130,hold=True)
    members=lambda:owner.request("clinic-workspace-members",id=f["clinic"])["members"]
    person=next(row for row in members() if row["clinic_doctor_id"]==f["doctors"][0])
    owner.request("clinic-workspace-revoke",dict(clinic=f["clinic"],id=person["id"],version=person["version"]))
    assert "Нет активного" in send("max",[confirm])[0]["reply"]
    assert len(owner.request("logistics"))==9 and not other.request("logistics")
    print("PASS contact revision, disconnect before transport, pre-upgrade pending blocked, access revoked before confirmation")
    portal_review(f,owner,admin,other)
    manual_address(f,owner)
    toggle(lab,False)


def manual_address(f,owner):
    clinic=owner.request("clinic",dict(name="Новая клиника без адреса"))["id"]
    clerk=Client()
    clerk.register("Регистратор",owner.request("invite",dict(id=clinic,clinic_doctor_id="clinic"))["token"],f["password"])
    for channel,message in (("telegram",telegram),("max",max_message)):
        code=clerk.request("pickup-bot-connect",dict(channel=channel))["url"].split("?start=")[1]
        start=telegram(722,1,"/start "+code) if channel=="telegram" else max_start(722,1,code)
        assert "подключён" in send(channel,[start])[0]["reply"]
        turns=["Вызвать курьера","Подтвердить","1","Тестовая, 6","завтра","10:00–12:00",
               "Регистратура 101","2","Адрес","Подтвердить","Тестовая, 7","Время","11:30–12:00","Количество","1"]
        answers=send(channel,[message(722,n,value) for n,value in enumerate(turns,2)])
        assert not any(a["receipt"] for a in answers)
        replies=[a["reply"] for a in answers]
        assert all("Напишите адрес" in replies[n] for n in (0,1,2,8,9)),replies
        assert "«завтра»" in replies[3] and "коробок или пакетов" in replies[6]
        assert "«Адрес»" in replies[7] and "Тестовая, 6" in replies[7]
        assert all(s in replies[-1] for s in ("Тестовая, 7","11:30–12:00","Регистратура 101","Отправлений: 1"))
        assert not any(v["pickup_channel"]==channel for v in clerk.request("logistics"))
        confirm=message(722,30,"Подтвердить")
        one,replay=send(channel,[confirm,confirm])
        assert one["receipt"] and one["receipt"]==replay["receipt"] and not replay["calls"]
        visit,=[v for v in clerk.request("logistics") if v["pickup_channel"]==channel]
        assert visit["id"]==one["receipt"] and visit["address"]=="Тестовая, 7" and int(visit["shipment_count"])==1
    print("PASS T25 Telegram and MAX simulations, missing address, premature confirmation, corrections and replay")


def portal_review(f,owner,admin,doctor):
    day="2038-01-13"
    review={"ready":True,"date":day,"from":"10:30","to":"11:45","count":2,"branch":f["second"],"revision":2}
    payload=dict(kind="pickup",address="Тестовая 2",branch=f["second"],visit_date=day,window_from="10:30",window_to="11:45",
        contact="Встречает врач",shipment_contents=["Слепок","Модель"],shipment_count="2",pickup_review=review)
    for changed in [dict(count=3),dict(to="12:00"),dict(date="2038-01-14"),dict(branch=f["branch"]),dict(revision=1)]:
        doctor.request("logistics-new",dict(payload,pickup_review=dict(review,**changed)),expect=409)
    doctor.request("logistics-new",dict(payload,pickup_review=dict(review,ready=False)),expect=422)
    doctor.request("logistics-new",dict(payload,address="Другой адрес"),expect=409)
    doctor.request("logistics-new",dict(payload,visit_date="2020-01-01",pickup_review=dict(review,date="2020-01-01")),expect=409)
    assert not doctor.request("logistics")
    key=str(uuid.uuid4())
    receipt=doctor.request("logistics-new",payload,key=key)
    owner.request("clinic-branch",dict(f["contact"],revision=2,id=f["second"],contact="После согласования"))
    assert receipt==doctor.request("logistics-new",payload,key=key)
    admin.request("logistics-new",dict(payload,clinic=f["clinic"]),expect=409)
    assert len(doctor.request("logistics"))==1
    item=admin.request("logistics-item",id=receipt["id"])
    assert len(item["events"])==1 and item["events"][0]["note"].endswith("с 10:30 13.01.2038.")
    assert len(item["shipments"])==2 and item["contact"]==payload["contact"]
    client=owner.request("clinic",dict(name="Без филиалов"))["id"]
    manual=dict(payload,clinic=client,branch=None,pickup_review=dict(review,branch=None,revision=None))
    visit=admin.request("logistics-new",manual)["id"]
    assert admin.request("logistics-item",id=visit)["address"]=="Тестовая 2"
    doctor.request("logistics-item",id=visit,expect=404)
    # An order keeps its agreed branch, even if the directory changes afterwards.
    scope=dict(clinic=f["clinic"],doctor_id=f["doctors"][1],catalog_id=f["catalog"])
    quote=admin.request("journal-quote",**scope)
    due=(datetime.now(ZoneInfo("Asia/Yekaterinburg")).date()+timedelta(days=2)).isoformat()
    order=admin.request("journal-create",dict(scope,branch=f["second"],teeth=["11"],shade="A2",due_on=due,
        kind="single",source="digital",handover_mode="self",version=quote["version"]))["id"]
    owner.request("clinic-branch",dict(f["contact"],revision=3,id=f["second"],address="Новый адрес"))
    agreed=dict(payload,order_id=order,pickup_review=dict(review,revision=None))
    doctor.request("logistics-new",dict(agreed,address="Новый адрес"),expect=409)
    visit=doctor.request("logistics-new",agreed)["id"]
    result=admin.request("logistics-item",id=visit)
    assert result["order_id"]==order and result["address"]==payload["address"]
    print("PASS portal review, expired window, count, branch revision, address, readiness, replay after edit, no branch, other clinic and frozen order point")


if __name__=="__main__":
    exercise()
