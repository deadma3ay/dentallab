"""Synthetic dispatcher, courier on the road and same-day change. No external API."""
import secrets
import uuid
from routing_load import setup_load
from supply_roles import invite


def fixture():
    owner,courier,f=setup_load()
    planner,_=invite(owner,"dispatcher",secrets.token_urlsafe(27),uuid.uuid4().hex)
    scope=dict(date=f["date"],courier=f["courier"])
    plan=owner.request("courier-route",**scope)
    owner.request("courier-publish",dict(scope,points=[f["pickup"],f["delivery"]],groups=[],validator=plan["validator"]))
    courier.request("courier-action",dict(id=f["pickup"],step="depart",route_revision=1))
    return dict(email=owner,courier=courier,planner=planner),f


def exercise():
    users,f=fixture()
    owner,courier,planner=users.values()
    scope=dict(date=f["date"],courier=f["courier"])
    plan=lambda: planner.request("courier-route",**scope,suggest="1")
    original=plan()
    courier.request("routing-pickup-options",expect=403)
    assert "suggestion" not in courier.request("courier-route",date=f["date"],suggest="1")
    option=next(row for row in planner.request("routing-pickup-options") if row["office"]=="Центральный")
    data=dict(scope,validator=original["validator"],clinic=option["clinic"],branch=option["branch"],revision=option["revision"],
              address=option["address"],contact=option["contact"],contents="Материалы",count=1,ready=True,**{"from":"09:20","to":"09:55"})
    courier.request("routing-pickup",data,expect=403)
    planner.request("routing-pickup",dict(data,ready=False),expect=422)
    planner.request("routing-pickup",dict(data,revision=-1),expect=409)
    assert plan()["validator"]==original["validator"]
    new=planner.request("routing-pickup",data)["id"]
    planner.request("routing-pickup",data,expect=409)
    updated=plan()
    s=updated["suggestion"]
    assert s["points"]==[f["pickup"],new,f["delivery"]] and s["start"]["anchor"]==f["pickup"],s
    assert s["start"]["in_transit"] and s["start"]["at"]>=33000
    assert s["times"][new]>=33600 and s["times"][new]<=35100
    assert len(courier.request("courier-route",date=f["date"])["points"])==2
    publish=dict(scope,points=s["points"],groups=s["groups"],validator=updated["validator"],suggestion=s["fingerprint"])
    planner.request("courier-publish",dict(publish,points=s["points"][::-1]),expect=409)
    assert planner.request("courier-publish",publish)["revision"]==2
    planner.request("courier-publish",publish,expect=409)
    visible=courier.request("courier-route",date=f["date"])
    assert [row["id"] for row in visible["points"]]==s["points"] and visible["points"][0]["status"]=="on_way"
    assert visible["points"][1]["shipments"][0]["contents"]=="Материалы"
    print("PASS dispatcher pickup, readiness, stale address, replay, pinned stop, insertion before delivery, explicit publication.",flush=True)
    inputs=owner.request("routing-inputs",**scope)
    planner.request("routing-optimize",dict(scope,fingerprint="changed"),expect=409)
    job=planner.request("routing-optimize",dict(scope,fingerprint=inputs["fingerprint"]))["id"]
    result=owner.request("routing-calculation",**scope)["calculation"]
    assert result["id"]==job and result["state"]=="ready" and result["usage"] is None
    assert result["result"]["local"] and len(result["result"]["routes"][0]["stops"])==2
    courier.request("courier-action",dict(id=f["pickup"],step="arrive",route_revision=2))
    planner.request("routing-publish",dict(id=job),expect=409)
    extra=owner.request("logistics-new",dict(visit_date=f["date"],window_from="12:00",window_to="15:00",
        clinic=option["clinic"],branch=option["branch"],kind="pickup"))["id"]
    day=dict(date=f["date"])
    inputs=owner.request("routing-inputs",**day)
    job=planner.request("routing-optimize",dict(day,fingerprint=inputs["fingerprint"]))["id"]
    result=owner.request("routing-calculation",**day)["calculation"]
    assert any(extra in stop["visit_ids"] for row in result["result"]["routes"] for stop in row["stops"]),result
    planner.request("routing-publish",dict(id=job))
    assert len(courier.request("courier-route",**day)["points"])==4
    print("PASS local assigned and unassigned pickup, no metered requests, stale driver update blocks old forecast.",flush=True)


if __name__=="__main__":
    exercise()
