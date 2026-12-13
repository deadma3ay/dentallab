"""First launch and a production day in separate synthetic laboratories."""
import json
import os
import subprocess
import uuid
from datetime import datetime
from zoneinfo import ZoneInfo
from finance_shift import delivered
from journal_shift import setup
from owner_start import empty
from smoke import Client, ORIGIN
import secrets
from supply_roles import sign_in


def command(state,zone):
    return dict(name=state["name"],initial_name=state["name"],timezone=zone,zone_revision=state["zone_revision"])


def fixture():
    assert ORIGIN=="https://dental.invalid" and os.environ["PGHOST"].startswith("/tmp/dental-check-")
    f=setup()
    owner,tech,admin=(sign_in(f[k],f["password"]) for k in ("email","technician","administrator"))
    state=owner.request("journal-start")
    assert not state["zone_lock"] and state["zone_revision"]==0 and len(state["zones"])==11
    zone="Asia/Kamchatka"
    body=command(state,zone)
    admin.request("settings-start",body,expect=403)
    owner.request("settings-start",command(state,"Invalid/Region"),expect=422)
    key=str(uuid.uuid4())
    result=owner.request("settings-start",body,key=key)
    assert result==owner.request("settings-start",body,key=key) and result["zone_revision"]==1
    owner.request("settings-start",command(state,"Europe/Moscow"),expect=409)
    assert owner.session()["time_zone"]==tech.session()["time_zone"]==admin.session()["time_zone"]==zone
    owner.http.addheaders.append(("X-Dental-Clock","0"))
    owner.request("settings",dict(name="Старая вкладка"),expect=409)
    owner.http.addheaders.pop()
    assert owner.session()["lab_name"]==state["name"]
    day=datetime.now(ZoneInfo(zone)).date().isoformat()
    order=delivered(f,owner,tech,day)
    locked=owner.request("journal-start")
    assert locked["zone_lock"] and locked["timezone"]==zone
    owner.request("settings-start",command(locked,"Europe/Moscow"),expect=409)
    owner.request("settings-start",dict(command(locked,zone),name="Тестовая лаборатория Камчатки"))
    assert owner.session()["zone_revision"]==1 and owner.request("journal",id=order)["balance"]==900000
    report=owner.request("reconciliation",clinic=f["clinic"],to=day,**{"from":day})
    assert int(report["closing"])==900000
    return {"owner":owner,"fresh":empty()}


def exercise():
    users=fixture()
    fresh=users["fresh"]
    initial=fresh.request("journal-start")
    fresh.request("settings-start",command(initial,"Europe/Kaliningrad"))
    labs=[users[k].session()["lab_id"] for k in ("fresh","owner")]
    assert fresh.session()["zone_label"]=="Калининград"
    # One login can have two independent membership IDs even with identical zone revisions.
    person=Client()
    clinic=fresh.request("clinic",dict(name="Запад"))["id"]
    doctor=fresh.request("clinic-doctor",dict(clinic=clinic,name="Соколов"))["id"]
    invitation=fresh.request("invite",dict(id=clinic,clinic_doctor_id=doctor))
    login=person.register("Врач",invitation["token"],secrets.token_urlsafe(24))
    west=person.session()
    owner=users["owner"]
    other=owner.request("journal-start")["clinics"][0]["id"]
    east_id=owner.request("clinic-doctor",dict(clinic=other,name="Соколов"))["id"]
    token=owner.request("clinic-workspace-invite",dict(clinic=other,email=login,clinic_doctor_id=east_id))["token"]
    person.request("workspace-accept",dict(token=token))
    assert person.session()["time_zone"]=="Asia/Kamchatka"
    person.request("workspace-select",dict(id=west["id"]))
    assert person.session()["time_zone"]=="Europe/Kaliningrad"
    print("PASS one doctor, two laboratories, local session clock follows workspace in both directions")
    rows=json.loads(subprocess.check_output(["php8.5","-r",r"""
        require_once "server/core.php";
        require_once "server/route-day.php";
        $cfg=require "server/private/database.php";
        if (!str_contains($cfg["dsn"],"/tmp/dental-check-")) exit(2);
        $db=new PDO($cfg["dsn"],$cfg["user"],$cfg["password"]);
        $now=new DateTimeImmutable("2026-12-31T16:30:00Z");
        $result=[];
        foreach(array_slice($argv,1) as $lab) {
            $zone=LabClock::forLab($db,$lab);
            $window=routingDayWindow(["revision"=>0,"weekly"=>[],"closures"=>[]],$now,$zone);
            $row=query($db,"SELECT (?::timestamptz AT TIME ZONE dental_zone(l.id))::date AS local_day,
                (SELECT count(*) FROM lab_zone_changes WHERE lab_id=l.id) AS revisions,
                (SELECT min(to_char(deliver_at AT TIME ZONE l.time_zone,'HH24:MI')) FROM notifications
                    WHERE lab_id=l.id AND type='due') AS due FROM labs l WHERE id=?",[$now->format(DATE_ATOM),$lab])->fetch(PDO::FETCH_ASSOC);
            $result[]=$row+["window"=>$window["date"]];
        }
        echo json_encode($result);
    """,*labs]))
    assert all(r["revisions"]==1 and r["local_day"]==r["window"] for r in rows),rows
    assert [r["window"] for r in rows]==["2026-12-31","2027-01-01"] and rows[1]["due"]=="09:00",rows
    print("PASS 11 zones, stale tab, owner only, replay, two labs on different New Year days, local reminder, 9000 on handoff, locked after first order")


if __name__=="__main__":
    exercise()
