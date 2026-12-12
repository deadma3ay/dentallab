"""An explicit controller workspace sees only finished units due for inspection."""
from uuid import uuid4
import quality_checks as qc
from supply_roles import invite,sign_in


def prepare(f):
    owner,admin,tech=qc.prepare(f)
    owner.request("production-template",qc.template(f,owner,f["checks"]))
    uid=admin.session()["id"]
    member=owner.request("staff-role-add",dict(role="controller",id=uid))["id"]
    f["member"]=member
    f["order"]=qc.create(f,owner,tech,["11","12"])
    return owner,admin,tech


def select(client,member):
    client.request("workspace-select",dict(id=member))
    profile=client.session()
    assert profile["role"]=="controller" and profile["id"]==member


def request(item):
    return dict(qc.proof(item["order_id"],[item]),item_id=item["id"])


def exercise(f):
    owner,admin,tech=prepare(f)
    queue="quality-queue"
    order=f["order"]
    detail=lambda unit:admin.request(queue,item=unit["id"])
    query=lambda **kwargs:admin.request(queue,**kwargs)
    card=lambda:owner.request("journal",id=order)
    check="production-quality"
    role=f["member"]
    for client in (owner,admin,tech):
        client.request(queue,expect=403)
    admin.request("staff-role-add",dict(role="controller",id=admin.session()["id"]),expect=403)
    select(admin,role)
    for action in ("order","journal","staff","production-queue","stock","documents","finance-clinics","cad-files","catalog"):
        admin.request(action,id=order,expect=403)
    for action in ("production-finish","production-template","production-source","production-plan","staff-role-add","status","payment"):
        admin.request(action,dict(order_id=order),expect=403)
    rows=query()
    assert rows["total"]==2
    a,b=map(detail,rows["rows"])
    assert [a["teeth"],b["teeth"]]==["11","12"]
    assert a["review_source"]["checks"]==f["checks"]
    def keys(x):
        if isinstance(x,dict):
            return set(x).union(*(keys(y) for y in x.values()))
        if isinstance(x,list):
            return set().union(*(keys(y) for y in x))
        return set()
    assert not keys([rows,a,b])&{"unit_price","price","billing_rate","total_price","labor_cost_hour","balance","email","clinic","doctor","clinic_id","discount"}
    assert query(q="№ "+str(a["number"]))["total"]==2 and query(q="11")["total"]==1
    assert query(q="%")["total"]==0 and query(page=9999)["page"]==1
    admin.request(check,qc.proof(order,[a,b]),expect=422)
    admin.request(check,dict(request(a),review_versions={}),expect=409)
    key=str(uuid4())
    done=admin.request(check,request(a),key=key)
    assert done==admin.request(check,request(a),key=key) and set(done)=={"id"}
    admin.request(queue,item=a["id"],expect=404)
    assert query()["total"]==1 and card()["status"]=="quality"
    assert card()["items"][0]["quality_history"][0]["author_id"]==role
    step=b["review_steps"][0]
    change=dict(order_id=order,item_id=b["id"],review_task=b["review_task"],checked_at=None,
        review_version=b["review_version"],step_id=step["id"],minutes=4,reason="Исправить маркировку")
    repair=admin.request("production-rework",change)
    assert query()["total"]==0
    tech.request("production-finish",dict(id=repair["id"],order_id=order,minutes=4))
    admin.request(check,request(b),expect=409)
    current=detail(b)
    assert current["review_repeat"] and current["quality_history"][0]["author_id"]==role
    owner.request("staff-access",dict(id=role,enabled=False))
    admin.request(check,request(current),expect=409)
    admin.request(check,request(a),expect=409,key=key)
    assert admin.session()["role"]=="administrator"
    assert admin.request("journal",id=order)["status"]=="quality"
    admin.request(queue,expect=403)
    owner.request("staff-access",dict(id=role,enabled=True))
    select(admin,role)
    admin.request(check,request(current))
    assert card()["status"]=="ready" and card()["total"]==900000 and not query()["rows"]
    print("Controller scope, search, partial decision, stale approval, rework, grant removal, replay, restoration and total 9000 OK.")
    controller,user=invite(owner,"controller",f["password"],str(uuid4())[:8])
    assert not controller.request(queue)["rows"]
    other=qc.setup()
    try:
        second,_,t=qc.prepare(other)
        foreign=qc.create(other,second,t,["13"])
        i=second.request("journal",id=foreign)["items"][0]
        controller.request(queue,item=i["id"],expect=404)
        controller.request(check,dict(qc.proof(foreign,[i]),item_id=i["id"]),expect=409)
        assert not controller.request(queue)["rows"]
    finally:
        qc.toggle(other["lab"],False)
    pending=qc.create(f,owner,tech,["14"],False)
    assert not controller.request(queue)["rows"]
    task,=tech.request("production-queue",order=pending)
    tech.request("production-finish",dict(id=task["id"],order_id=pending,minutes=8))
    assert controller.request(queue)["total"]==1
    owner.request("staff-access",dict(id=user["id"],enabled=False))
    controller.request(queue,expect=401)
    print("Separate controller invitation, isolation, unfinished task hidden, active session revoked OK.")


if __name__=="__main__":
    f=qc.setup()
    try:
        exercise(f)
    finally:
        qc.toggle(f["lab"],False)
