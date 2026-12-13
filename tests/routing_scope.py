"""One day with a valid combined stop and three distinct holds. No provider traffic."""
import os
import secrets
from journal_shift import toggle
from smoke import Client, ORIGIN, owner_token
from routing_inputs import calculation_fixture, transport_fixture


def setup_day():
    assert ORIGIN=="https://dental.invalid" and os.environ["PGHOST"].startswith("/tmp/dental-check-")
    owner,courier,other=Client(),Client(),Client()
    password=secrets.token_urlsafe(27)
    owner.register("QA маршрутизация",owner_token(),password)
    lab=owner.session()["lab_id"]
    toggle(lab,True)
    courier.register("Курьер смены",owner.request("invite-courier",{})["token"],password)
    other.register("Другой курьер",owner.request("invite-courier",{})["token"],password)
    driver=courier.session()["id"]
    alternate=other.session()["id"]
    date="2038-12-01"
    clinic=owner.request("clinic",dict(name="Учебная клиника"))["id"]
    point=dict(clinic=clinic,name="Центральный",address="Учебная улица, 4",contact="QA регистратура")
    branch=owner.request("clinic-branch",dict(point,latitude="56.84",longitude="60.63"))["id"]
    blank=owner.request("clinic-branch",dict(point,name="Приёмная",address="Новый проезд, 2"))["id"]
    def new(kind,start,end,place=branch,assigned=None):
        data=dict(kind=kind,clinic=clinic,branch=place,visit_date=date,window_from=start,window_to=end)
        if kind=="delivery":
            data.update(shipment_count=1,shipment_contents=["QA место"])
        uid=owner.request("logistics-new",data)["id"]
        if assigned:
            owner.request("logistics-status",dict(id=uid,status="scheduled",courier_id=assigned))
        return uid
    pickup=new("pickup","15:00","17:00",assigned=driver)
    delivery=new("delivery","14:00","16:00",assigned=driver)
    missing=new("pickup","11:00","12:00",blank)
    shift=new("pickup","09:00","11:00",assigned=alternate)
    early=new("pickup","07:00","08:00")
    scope=dict(date=date)
    assert "partial" not in owner.request("routing-inputs",**scope)
    owner.request("routing-depot",dict(latitude="56.83",longitude="60.62",minutes=10))
    assert "partial" not in owner.request("routing-inputs",**scope)
    owner.request("routing-shift",dict(scope,courier=driver,**{"from":"09:00","to":"18:00"}))
    return owner,courier,dict(lab=lab,date=date,driver=driver,pickup=pickup,delivery=delivery,missing=missing,
                             shift=shift,early=early,alternate=alternate)


def simulate(owner,f):
    day=dict(date=f["date"])
    job=owner.request("routing-calculation",**day)["calculation"]
    assert job["state"]=="queued" and job["held_count"]==3
    stop=owner.request("routing-inputs",**day)["partial"]["stops"][0]["id"]
    calculation_fixture(job["id"],"claim")
    answer=dict(routes=[dict(courier_id=f["driver"],stops=[dict(stop=stop,arrival_seconds=55200)])],excluded=[])
    calculation_fixture(job["id"],"finish",answer)
    assert owner.request("routing-calculation",**day)["calculation"]["state"]=="ready"


def exercise():
    owner,courier,f=setup_day()
    day=dict(date=f["date"])
    driver=f["driver"]
    single=dict(day,courier=driver)
    def inputs():
        return owner.request("routing-inputs",**day)
    def read():
        return owner.request("routing-calculation",**day)["calculation"]
    def publish(job,status=200):
        return owner.request("routing-publish",dict(id=job),expect=status)
    def change(visit,minutes):
        owner.request("routing-visit",dict(id=visit,minutes=minutes))
    def enqueue():
        return owner.request("routing-calculate",dict(day,partial=True,fingerprint=inputs()["fingerprint"]))["id"]
    plan=inputs()
    valid={f["delivery"],f["pickup"]}
    part=plan["partial"]
    assert set(part["included"])==valid and len(part["stops"])==1
    assert {row["visit_ids"][0]:row["issues"] for row in part["excluded"]}=={
        f["missing"]:["coordinates_missing"],f["shift"]:["shift_missing"],f["early"]:["outside_shift"]}
    assert not plan["ready"] and owner.request("routing-inputs",**single)["ready"]
    body=dict(day,partial=True,fingerprint=plan["fingerprint"])
    owner.request("routing-calculate",day,expect=409)
    owner.request("routing-calculate",dict(day,partial=True),expect=409)
    owner.request("routing-calculate",dict(body,partial="1"),expect=422)
    courier.request("routing-calculate",body,expect=403)
    owner.request("routing-calculate",dict(single,partial=True,fingerprint=plan["fingerprint"]),expect=409)
    owner.request("routing-calculate",dict(day,partial=True,fingerprint="0"*64),expect=409)
    job=enqueue()
    assert job==enqueue() and read()["held_count"]==3
    calculation_fixture(job,"claim")
    def answer(key,eta):
        return dict(routes=[dict(courier_id=driver,stops=[dict(stop=key,arrival_seconds=eta)])],excluded=[])
    # An untrusted solution must not bring a held action back.
    calculation_fixture(job,"finish",answer(f["missing"],55200))
    assert read()["state"]=="failed"
    job=enqueue()
    calculation_fixture(job,"claim")
    stop=part["stops"][0]["id"]
    calculation_fixture(job,"finish",answer(stop,57000))
    assert "Обслуживание" in read()["result"]["publication_issue"]
    publish(job,409)
    assert not courier.request("courier-route",**day)["points"]
    change(f["early"],11)
    assert read()["state"]=="stale"
    owner.request("routing-calculate",body,expect=409)
    job=enqueue()
    calculation_fixture(job,"claim")
    change(f["early"],12)
    calculation_fixture(job,"finish",answer(stop,55200))
    assert read()["state"]=="stale" and read()["result"] is None
    publish(job,409)
    print("Blocked: no depot or shifts, incorrect scope, changed hold, foreign stop, arrival 15:50; driver unchanged.")
    job=enqueue()
    ref="00000000-9999-8888-7777-000000000000"
    expected=dict(id="visit-1",time_window="15:00:00-16:00:00",service_duration_s=1200,required_tags=["courier-1"])
    point=dict(node=dict(value={"id":"visit-1"}),arrival_time_s=55200)
    response=dict(id=ref,result=dict(routes=[dict(vehicle_id="courier-1",route=[point])],dropped_locations=[]))
    transport_fixture(job,2,[
        dict(path="/add/mvrp",payload=True,expected_visit_count=1,expected_locations=[expected],reply=[202,dict(id=ref)]),
        dict(path="/result/mvrp/"+ref,reply=[200,response])],"ready")
    result=read()["result"]
    assert len(result["excluded"])==3 and all(i["reason"]=="input" for i in result["excluded"])
    assert not result.get("publication_issue") and not result["published_exclusions"]
    assert set(result["routes"][0]["stops"][0]["visit_ids"])==valid
    first=publish(job)
    assert first==publish(job) and first["revisions"]==[dict(courier_id=driver,revision=1)]
    points=courier.request("courier-route",**day)["points"]
    assert {r["id"] for r in points}==valid and all(r["eta_seconds"]==55200 and r["route_stop_id"] for r in points)
    assert owner.request("logistics-item",id=f["missing"])["status"]=="new"
    assert owner.request("logistics-item",id=f["shift"])["courier_id"]==f["alternate"]
    print("PASS partial. Two actions at 15:20, one coded provider stop, three holds, one publication; no provider network.")
    change(f["early"],13)
    assert read()["state"]=="needs_input"
    next_job=enqueue()
    assert next_job!=job and read()["held_count"]==3 and read()["state"]=="queued" and read()["replan_reasons"]
    assert enqueue()==next_job
    before=owner.request("courier-route",**single)
    owner.request("routing-shift",dict(single,**{"from":"15:50","to":"18:00"}))
    assert not owner.request("courier-route",**single)["stop_suggestions"]
    manual=dict(single,validator=before["validator"],points=[r["id"] for r in points],groups=[[r["id"] for r in points]])
    owner.request("courier-publish",manual,expect=409)
    manual["validator"]=owner.request("courier-route",**single)["validator"]
    owner.request("courier-publish",manual,expect=409)
    owner.request("routing-visit",dict(id=f["missing"],latitude="56.84",longitude="60.61",minutes=10))
    owner.request("routing-shift",dict(day,courier=f["alternate"],**{"from":"09:00","to":"18:00"}))
    current=inputs()
    assert not current["ready"] and "partial" not in current
    owner.request("routing-calculate",dict(day,partial=True,fingerprint=current["fingerprint"]),expect=409)
    assert courier.request("courier-route",**day)["published"]["revision"]==1
    print("PASS held published stop blocks replacement. Automatic replan preserved, shift shortened, manual conflict refused.")


if __name__=="__main__":
    exercise()
