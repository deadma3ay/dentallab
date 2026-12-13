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
    assert "Смирнова" in prompts[-1]["reply"] and "Мест: 2" in prompts[-1]["reply"]
    confirm=message(421,number+6,"Подтвердить")
    return confirm if hold else (send(channel,[confirm],mode)[0],confirm)


def browser_fixture():
    f,owner,admin,doctor,other=prepare()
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
    assert "Мест: 2" in before[3]["reply"] and tomorrow in before[3]["reply"] and "Новая стойка" in before[3]["reply"]
    assert "10:30–11:45" in before[-1]["reply"] and "Встречает врач" in before[-1]["reply"] and "Мест: 3" in before[-1]["reply"]
    assert len(doctor.request("logistics"))==8
    confirm=max_message(421,170,"Подтвердить")
    one,replay,again=send("max",[confirm,confirm,max_message(421,171,"Подтвердить")])
    assert replay["calls"]==0 and one["receipt"]==replay["receipt"] and "уже создана" in again["reply"]
    row=doctor.request("logistics-item",id=one["receipt"])
    assert row["contact"]=="Встречает врач" and row["visit_date"]==tomorrow
    assert row["window_from"][:5]=="10:30" and row["window_to"][:5]=="11:45" and len(row["shipments"])==3
    print("PASS quick tomorrow syntax, limit, window/contact/count edits, explicit confirmation, duplicate and second confirmation, three places")
    confirm=request("max",130,hold=True)
    members=lambda:owner.request("clinic-workspace-members",id=f["clinic"])["members"]
    person=next(row for row in members() if row["clinic_doctor_id"]==f["doctors"][0])
    owner.request("clinic-workspace-revoke",dict(clinic=f["clinic"],id=person["id"],version=person["version"]))
    assert "Нет активного" in send("max",[confirm])[0]["reply"]
    assert len(owner.request("logistics"))==9 and not other.request("logistics")
    print("PASS contact revision, disconnect before transport, pre-upgrade pending blocked, access revoked before confirmation")
    toggle(lab,False)


if __name__=="__main__":
    exercise()
