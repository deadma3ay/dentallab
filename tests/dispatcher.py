"""An ordinary dispatcher can run the day without an owner's session or external services."""
import secrets
import uuid
from urllib.parse import urlencode
from smoke import ORIGIN
from routing_scope import setup_day,simulate
from routing_morning import setup_morning,add_visit
from supply_roles import invite


def setup_dispatcher():
    owner,courier,f=setup_morning()
    planner,account=invite(owner,"dispatcher",secrets.token_urlsafe(27),uuid.uuid4().hex)
    f["planner"]=account["id"]
    f["extra"]=add_visit(owner,f)
    return owner,courier,planner,f


def exercise():
    owner,courier,planner,f=setup_dispatcher()
    day=dict(date=f["date"])
    scope=dict(day,courier=f["driver"])
    for action in ("staff","logistics","logistics-item","clinics","documents","stock","journal","cad-files",
                   "order","dashboard","finance-clinics","courier-reviews","trial-stock","production-queue"):
        planner.request(action,expect=403,id=f["visit"])
    for action in ("staff-access","invite-staff","workspace-admin","logistics-status","logistics-shipment-dispatch",
                   "logistics-shipment-accept","courier-action","routing-reconcile","routing-depot","routing-day-save",
                   "production-quality","courier-review-close","payment","order-price-override"):
        planner.request(action,dict(id=f["visit"],status="scheduled",courier_id=f["driver"]),expect=403)
    dispatch_day=planner.request("routing-inputs",**day)
    assert "morning" not in dispatch_day
    assert dispatch_day["labels"][f["visit"]]["clinic"]=="Северная клиника"
    assert len(planner.request("couriers"))==2
    assert len([r for r in planner.request("notifications")["rows"] if r["type"]=="logistics_new"])==1
    owner.request("routing-day-save",dict(enabled=True,revision=0,calendar_revision=1))
    planner.request("routing-inputs",**day)
    assert len([r for r in planner.request("notifications")["rows"] if r["type"]=="route_morning"])==1
    def visit():
        return planner.request("dispatch-visit",id=f["visit"])
    def edit(row,**data):
        return dict(id=row["id"],dispatch_version=row["dispatch_version"],**data)
    def shift():
        return dict(scope,capacity=4,fingerprint=planner.request("routing-inputs",**scope)["fingerprint"],
                    **{"from":"08:00","to":"18:00"})
    change=shift()
    planner.request("routing-shift",change)
    planner.request("routing-shift",dict(change,capacity=2),expect=409)
    v=visit()
    assert v["places"]==2 and v["can_assign"] and not set(v).intersection(["order_id","price","positions","shipments","events"])
    planner.request("routing-visit",edit(v,latitude="56.8",longitude="60.6",minutes=11,urgent=True))
    planner.request("dispatch-assign",edit(v,courier_id=f["driver"]),expect=409)
    planner.request("logistics-reschedule",edit(visit(),visit_date=f["date"],window_from="11:00",
                    window_to="15:00",note="Согласовано с регистратурой"))
    assignment=edit(visit(),courier_id=f["driver"])
    courier.request("dispatch-assign",assignment,expect=403)
    key=str(uuid.uuid4())
    for _ in range(2):
        planner.request("dispatch-assign",assignment,key=key)
    row=visit()
    assert row["courier_id"]==f["driver"] and row["window_from"].startswith("11:00") and row["route_urgent"]
    assert row["status"]=="scheduled"
    ready=planner.request("courier-route",**scope)
    assert len(ready["points"])==1 and not courier.request("courier-route",**day)["points"]
    def publication(plan):
        return dict(scope,points=[f["visit"]],validator=plan["validator"])
    planner.request("courier-publish",dict(publication(ready),validator="0"*64),expect=409)
    planner.request("routing-shift",dict(shift(),**{"from":"14:55","to":"18:00"}))
    planner.request("courier-publish",publication(planner.request("courier-route",**scope)),expect=409)
    assert not courier.request("courier-route",**day)["points"]
    planner.request("routing-shift",shift())
    ready=planner.request("courier-route",**scope)
    key=str(uuid.uuid4())
    for _ in range(2):
        assert planner.request("courier-publish",publication(ready),key=key)["revision"]==1
    assert courier.request("courier-route",**day)["points"][0]["id"]==f["visit"]
    assert not visit()["can_assign"]
    planner.request("dispatch-assign",edit(visit(),courier_id=f["alternate"]),expect=409)
    owner.request("clinic-branch",dict(id=f["branch"],clinic=f["clinic"],revision=1,name="Главный",
                  address="Улица Мира, 22",contact="Новая регистратура",latitude="56.86",longitude="60.56"))
    changed=visit()
    assert changed["branch_check"] and changed["branch_change"]["published"]==1
    assert any(r["type"]=="branch_check" for r in planner.request("notifications")["rows"])
    decision=edit(changed,decision="update",contact="Регистратура",reason="Сверено с клиникой",
                  version=changed["branch_change"]["version"])
    planner.request("logistics-branch-review",dict(decision,version="0"*64),expect=409)
    planner.request("logistics-branch-review",decision)
    assert visit()["address"]=="Улица Мира, 22" and not visit()["branch_check"]
    for rev in (1,2):
        url=ORIGIN+"/api.php?"+urlencode(dict(action="courier-route-pdf",**scope,version=rev))
        with planner.http.open(url) as response:
            assert response.headers["Content-Type"]=="application/pdf" and response.read().startswith(b"%PDF-")
    print("PASS branch warning, stale address rejected, dispatcher resolved visit, first and revised courier PDFs.")
    print("PASS invitation, least privilege, notifications, stale shift, visit and route, impossible window blocked, dispatch once, no reassignment after publication.")

    peer,dual,other=setup_day()
    planner.request("dispatch-visit",id=other["missing"],expect=404)
    planner.request("dispatch-assign",dict(assignment,id=other["pickup"]),expect=404)
    peer.request("staff-access",dict(id=f["planner"],enabled=False),expect=404)
    member=peer.request("staff-role-add",dict(id=other["driver"],role="dispatcher"))["id"]
    # Independent account and an additional role are both supported.
    dual.request("workspace-select",dict(id=member))
    assert dual.session()["role"]=="dispatcher"
    next_day=dict(date=other["date"])
    def enqueue():
        inputs=dual.request("routing-inputs",**next_day)
        return dual.request("routing-calculate",dict(next_day,partial=True,fingerprint=inputs["fingerprint"]))["id"]
    job=enqueue()
    simulate(peer,other)
    ready=dual.request("routing-calculation",**next_day)
    assert ready["calculation"]["result"]["comparison"] and not ready["submissions"] and not ready["calculation"]["usage"]
    assert dual.request("routing-publish",dict(id=job))["revisions"]==[dict(courier_id=other["driver"],revision=1)]
    dual.request("workspace-select",dict(id=other["driver"]))
    assert dual.session()["role"]=="courier"
    assert len(dual.request("courier-route",**next_day)["points"])==2
    dual.request("routing-calculation",**next_day,expect=403)
    dual.request("workspace-select",dict(id=member))
    assert dual.session()["role"]=="dispatcher"
    dual.request("routing-calculate",dict(next_day,courier=other["driver"]))
    peer.request("staff-access",dict(id=member,enabled=False))
    dual.request("routing-inputs",**next_day,expect=409)
    assert peer.request("routing-calculation",**next_day,courier=other["driver"])["calculation"]["state"]=="stale"
    owner.request("staff-access",dict(id=f["planner"],enabled=False))
    planner.request("couriers",expect=401)
    final=courier.request("courier-route",**day)
    assert final["published"]["revision"]==2 and final["points"][0]["address"]=="Улица Мира, 22"
    print("PASS lab isolation, role switch, partial proposal compared and published, revocation invalidates draft and preserves published routes.")
    return f


if __name__=="__main__":
    exercise()
