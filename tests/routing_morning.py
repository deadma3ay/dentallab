"""Verify local preparation, no outbound requests. All data is in the temporary cluster."""
import subprocess
import uuid
from datetime import datetime, timedelta, timezone
from routing_scope import setup_day


def calendar(owner,revision,closures=None):
    return owner.request("journal-calendar-save",dict(revision=revision,enabled=False,closures=closures or [],
        weekly=[dict(tech="",start="00:00",end="23:59",days=list(range(1,8)))]))


def add_visit(owner,f):
    return owner.request("logistics-new",dict(visit_date=f["date"],kind="pickup",shipment_count=2,clinic=f["clinic"],
        branch=f["branch"],window_from="10:00",window_to="16:00"))["id"]


def setup_morning(prepare=True):
    owner,courier,f=setup_day()
    today=datetime.now(timezone(timedelta(hours=5))).date().isoformat()
    f["date"]=today
    f["clinic"]=owner.request("clinic",dict(name="Северная клиника"))["id"]
    f["branch"]=owner.request("clinic-branch",dict(clinic=f["clinic"],name="Главный",address="Улица Мира, 2",
        contact="Учебная регистратура",latitude="56.82",longitude="60.56"))["id"]
    if prepare:
        calendar(owner,0)
        f["visit"]=add_visit(owner,f)
    return owner,courier,f


def exercise():
    owner,courier,f=setup_morning(False)
    day=dict(date=f["date"])
    def change(revision,enabled,cal=1,status=200,who=None,key=None):
        return (who or owner).request("routing-day-save",dict(enabled=enabled,revision=revision,calendar_revision=cal),expect=status,key=key)
    def inspect():
        return owner.request("routing-inputs",**day)["morning"]
    def read():
        return owner.request("routing-calculation",**day)["calculation"]
    def notices(client):
        return [r for r in client.request("notifications")["rows"] if r["type"]=="route_morning"]
    def shift():
        return owner.request("routing-shift",dict(day,courier=f["driver"],capacity=4,**{"from":"08:00","to":"18:00"}))
    assert inspect()["window"]["state"]=="unconfigured" and read() is None
    change(0,True,0,409)
    calendar(owner,0,[dict(tech="",**{"from":f["date"],"until":f["date"]})])
    change(0,True,0,409)
    change(0,True,1,403,courier)
    change(0,"true",1,422)
    key=str(uuid.uuid4())
    for _ in range(2):
        assert change(0,True,1,key=key)["schedule"]["last"]["state"]=="closed"
    assert inspect()["last"]["state"]=="closed" and read() is None
    calendar(owner,1)
    assert inspect()["last"]["state"]=="empty" and read() is None
    target=add_visit(owner,f)
    assert inspect()["last"]["state"]=="needs_input"
    blocked=read()
    assert blocked["state"]=="needs_input" and blocked["replan_reasons"]==["morning"]
    assert inspect()["last"]["id"]==blocked["id"]
    assert len(notices(owner))==1 and not notices(courier)
    shift()
    prepared=inspect()["last"]
    assert prepared["state"]=="queued" and prepared["eligible"]==prepared["pending"]==prepared["shifts"]==1,prepared
    assert prepared["id"]!=blocked["id"] and read()["id"]==prepared["id"]
    change(0,False,2,409)
    assert change(1,False,2)["schedule"]["enabled"] is False
    assert read()["state"]=="stale"
    assert change(2,True,2)["schedule"]["last"]["state"]=="queued"
    assert len(notices(owner))==1 and read()["id"]!=prepared["id"]
    assert not courier.request("courier-route",**day)["points"]
    owner.request("routing-visit",dict(id=target,minutes=12,urgent=True))
    updated=inspect()["last"]
    assert updated["id"]==read()["id"] and updated["state"]=="queued"
    print("PASS calendar required, private role, closure, empty day, late visit, missing shift, fresh plan, opt-out, stale save, one notice.")
    subprocess.run(["php8.5","tests/routing_morning_clock.php",f["lab"]],check=True)
    assert read()["state"]=="provider_waiting"
    change(3,False,2)
    assert read()["state"]=="provider_waiting"
    assert not courier.request("courier-route",**day)["points"]

    peer,_,data=setup_morning()
    assert not peer.request("routing-inputs",**day)["morning"]["enabled"]
    assert not notices(peer)
    peer.request("routing-shift",dict(day,courier=data["driver"],capacity=5,**{"from":"08:00","to":"18:00"}))
    current=peer.request("routing-calculate",day)["id"]
    for enabled in (True,False):
        answer=change(0 if enabled else 1,enabled,1,who=peer)["schedule"]
        if enabled:
            assert answer["last"]["state"]=="manual"
        assert peer.request("routing-calculation",**day)["calculation"]["id"]==current
        assert peer.request("routing-calculation",**day)["calculation"]["state"]=="queued"
    assert not notices(peer)
    peer.request("logistics-status",dict(id=data["visit"],status="scheduled",courier_id=data["driver"]))
    scope=dict(day,courier=data["driver"])
    single=peer.request("routing-calculate",scope)["id"]
    assert change(2,True,1,who=peer)["schedule"]["last"]["state"]=="individual"
    assert not notices(peer)
    peer.request("routing-visit",dict(id=data["visit"],minutes=15,urgent=True))
    revised=peer.request("routing-inputs",**day)["morning"]["last"]
    assert revised["state"]=="queued" and revised["id"] not in (single,current)
    assert len(notices(peer))==1
    print("PASS current individual job protected, obsolete courier snapshot does not block the rest of the day.")
    print("PASS no duplicate of a manual request. One isolated receipt kept on opt-out, no publication or provider traffic.")
    return f


if __name__=="__main__":
    exercise()
