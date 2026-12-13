"""One run. Two parcels out, two specimens back. Use an isolated cluster and fake transport."""
from routing_scope import setup_day
from routing_inputs import transport_fixture
from smoke import ORIGIN
from urllib.parse import urlencode


def setup_load():
    owner,courier,base=setup_day()
    day="2038-12-02"
    driver=base["driver"]
    scope=dict(date=day,courier=driver)
    owner.request("routing-shift",dict(scope,**{"from":"08:00","to":"18:00"}))
    clinic=owner.request("clinic",dict(name="Северная клиника"))["id"]
    def create(kind,address,lat,start):
        branch=owner.request("clinic-branch",dict(clinic=clinic,name=address,address=address,
            contact="Учебный контакт",latitude=lat,longitude="60.6"))["id"]
        visit=owner.request("logistics-new",dict(visit_date=day,window_from=start,window_to="16:00",
            clinic=clinic,branch=branch,kind=kind,shipment_count=2))["id"]
        owner.request("logistics-status",dict(id=visit,status="scheduled",courier_id=driver))
        return visit
    pickup=create("pickup","Улица Мира, 10","56.84","09:00")
    delivery=create("delivery","Улица Науки, 15","56.86","10:00")
    return owner,courier,dict(scope,pickup=pickup,delivery=delivery,lab=base["lab"])


def exercise(output=None):
    owner,courier,f=setup_load()
    driver=f["courier"]
    scope=dict(date=f["date"],courier=driver)
    pick,give=f["pickup"],f["delivery"]
    def plan():
        return owner.request("courier-route",**scope)
    def shift(n,status=200):
        return owner.request("routing-shift",dict(scope,**{"from":"08:00","to":"18:00"},capacity=n),expect=status)
    def manual(sequence,status=200,previous=None):
        data=dict(scope,points=sequence,validator=(previous or plan())["validator"],groups=[])
        return owner.request("courier-publish",data,expect=status)
    def inputs():
        return owner.request("routing-inputs",**scope)
    def solve(limit,order):
        job=owner.request("routing-calculate",dict(scope,fingerprint=inputs()["fingerprint"]))["id"]
        points=[dict(node=dict(value={"id":"visit-"+str(code)}),arrival_time_s=37800+i*2700) for i,code in enumerate(order)]
        ref="routing-capacity-"+str(limit)
        response=dict(id=ref,result=dict(routes=[dict(vehicle_id="courier-1",route=points)]))
        transport_fixture(job,2,[
            dict(path="/add/svrp",payload=True,expected_capacity=limit,expected_units=[2,2],reply=[202,dict(id=ref)]),
            dict(path="/result/svrp/"+ref,reply=[200,response])],"ready")
        return job,owner.request("routing-calculation",**scope)["calculation"]["result"]
    original=plan()
    assert original["load"]==dict(capacity=None,carrying=0)
    assert [r["id"] for r in original["points"]]==[pick,give]
    for bad in [0,-1,"1.5",True,1000000]:
        shift(bad,422)
    courier.request("routing-shift",dict(scope,capacity=2),expect=403)
    shift(1)
    assert {row["visit_id"] for row in inputs()["issues"] if row["code"]=="capacity"}=={pick,give}
    owner.request("routing-calculate",scope,expect=409)
    manual([give,pick],409)
    shift(2)
    owner.request("routing-shift",dict(scope,**{"from":"08:00","to":"18:00"}))
    assert inputs()["vehicles"][0]["capacity"]==2
    manual([give,pick],409,original)
    job,proposal=solve(2,[1,2])
    assert "остановки" in proposal["publication_issue"]
    profile=proposal["routes"][0]["load"]
    assert (profile["start"],profile["peak"],profile["finish"])==(2,4,2)
    assert [s["after"] for s in profile["stops"]]==[4,2]
    owner.request("routing-publish",dict(id=job),expect=409)
    manual([pick,give],409)
    assert plan()["published"] is None
    shift(3)
    owner.request("routing-publish",dict(id=job),expect=409)
    good,proposal=solve(3,[2,1])
    assert not proposal.get("publication_issue") and proposal["routes"][0]["load"]["peak"]==2
    shift(2)
    owner.request("routing-publish",dict(id=good),expect=409)
    assert manual([give,pick])["revision"]==1
    print("PASS capacity. Two units each, provider limit and shipment sizes, 2/4/2 blocked, 2/0/2 fits, stale proposal blocked.")

    def items(visit):
        return next(v["shipments"] for v in plan()["points"] if v["id"]==visit)
    def ids(visit):
        return [s["id"] for s in items(visit)]
    before=plan()
    job,proposal=solve(2,[1,2])
    assert not proposal.get("publication_issue")
    owner.request("logistics-shipment-dispatch",dict(id=give,courier_id=driver,courier=plan()["courier"]["name"],shipment_ids=ids(give)))
    manual([give,pick],409,before)
    owner.request("routing-publish",dict(id=job),expect=409)
    assert plan()["load"]==dict(capacity=2,carrying=2)
    assert manual([give,pick])["revision"]==2  # dispatched items must not count twice
    shift(1,409)
    def action(visit,step,status=200,**extra):
        courier.request("courier-action",dict(id=visit,step=step,route_revision=2,**extra),expect=status)
    for visit in [pick,give]:
        action(visit,"depart")
        action(visit,"arrive")
    action(pick,"collect",409,shipment_ids=ids(pick))
    assert {s["state"] for s in items(pick)}=={"origin"}
    action(give,"deliver",shipment_ids=ids(give)[:1])
    action(pick,"collect",409,shipment_ids=ids(pick))
    assert plan()["load"]["carrying"]==1
    action(pick,"collect",shipment_ids=ids(pick)[:1])
    assert plan()["load"]["carrying"]==2
    action(give,"deliver",shipment_ids=ids(give)[1:])
    action(pick,"collect",shipment_ids=ids(pick)[1:])
    assert courier.request("courier-route",date=f["date"])["load"]==dict(capacity=2,carrying=2)
    assert owner.request("courier-route",date="2038-12-03",courier=driver)["load"]["carrying"]==2
    owner.request("logistics-status",dict(id=pick,status="completed",shipment_ids=ids(pick)))
    assert plan()["load"]["carrying"]==0
    shift("")
    assert plan()["load"]["capacity"] is None
    for rev in (1,2):
        url=ORIGIN+"/api.php?"+urlencode(dict(action="courier-route-pdf",**scope,version=rev))
        with owner.http.open(url) as response:
            data=response.read()
            assert response.headers["Content-Type"]=="application/pdf" and data.startswith(b"%PDF-")
            if output is not None and rev==2:
                output.write_bytes(data)
    print("PASS custody. Dispatched once, real pickup blocked at capacity, partial transfer, cross-day hold, actual receipt, limit removed.")

    initial=dict(date="2038-12-01",courier=driver)
    owner.request("routing-shift",dict(initial,capacity=1,**{"from":"09:00","to":"18:00"}))
    merged=owner.request("courier-route",**initial)
    visits=[r["id"] for r in merged["points"]]
    assert len(visits)==2
    owner.request("courier-publish",dict(initial,validator=merged["validator"],points=visits,groups=[visits]))
    assert owner.request("courier-route",**initial)["published"]["revision"]==1
    with courier.http.open(ORIGIN+"/api.php?"+urlencode(dict(action="courier-route-pdf",date=initial["date"]))) as response:
        assert response.read().startswith(b"%PDF-")
    print("PASS combined visit. One delivery plus one pickup with capacity one.")
    print("PASS two archived route PDFs after removing limit and current courier sheet.")
    return f


if __name__=="__main__":
    exercise()
