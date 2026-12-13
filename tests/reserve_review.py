"""Exercise production reserves, separate senior approval and assignment changes in a temporary lab."""
import os
import uuid
from journal_shift import setup, toggle
from order_leads import prepare
from smoke import Client, ORIGIN, owner_token, has_notification
from supply_roles import sign_in


def exercise(f):
    assert ORIGIN=="https://dental.invalid" and os.environ["PGHOST"].startswith("/tmp/dental-check-")
    owner,admin,tech,lead,create=prepare(f)
    other=Client()
    other.register("Other lab",owner_token(),f["password"])
    foreign=Client()
    foreign.register("Foreign",other.request("invite-technician",{})["token"],f["password"])
    alternate=Client()
    alternate.register("Second reviewer",owner.request("invite-technician",{})["token"],f["password"])
    alt_id=alternate.session()["id"]
    senior_id=f["lead_id"]
    worker_id=f["tech_id"]
    def supply(sku,count):
        m=owner.request("material",dict(name="Материал "+sku,sku=sku,unit="г"))["id"]
        owner.request("stock-receipt",dict(material=m,quantity=count,unit_cost="100",note="Synthetic"))
        return m
    main=supply("Zr","2.5")
    extra=supply("Extra","2")
    template=dict(name="Обработка",technician_id=worker_id,minutes=5,material_id=main,quantity="2",
        extra_materials=[dict(material_id=extra,quantity="1")])
    owner.request("production-template",dict(id=f["catalog"],steps=[template],
        production_revision=owner.request("catalog",id=f["catalog"])["production_revision"]))
    new_version=owner.request("journal-quote",clinic=f["clinic"],catalog_id=f["catalog"],doctor_id=f["doctors"][0])["version"]
    order=admin.request("journal-create",dict(create,version=new_version,teeth=["11"],lead_id=alt_id))["id"]
    owner.request("production-source",dict(order_id=order,reference="Synthetic"))
    current=lambda:owner.request("order",id=order)
    task=lambda:current()["tasks"][0]
    work=dict(order_id=order,id=task()["id"])
    tech.request("production-start",work)
    get=lambda:owner.request("settings")["reserve_rule"]
    grant="production-reserve-allowance"
    post="production-reserve-senior"
    rule=lambda who,revision,n=25:dict(revision=revision,reviewer_id=who,allowance=n)
    assert get()["reviewer_id"] is None
    assert {u["id"] for u in get()["options"]}=={alt_id,senior_id,worker_id}
    for ref in [foreign.session()["id"],admin.session()["id"]]:
        owner.request(grant,rule(ref,0),expect=404)
    admin.request(grant,rule(senior_id,0),expect=403)
    lead.request(grant,rule(senior_id,0),expect=403)
    owner.request(grant,rule(None,0))
    def ask(m,amount,reason="Дополнительная обработка"):
        return tech.request("production-reserve-request",dict(work,material_id=m,quantity=amount,reason=reason,
            material_revision=task()["material_revision"]))
    def inbox(client,**kwargs):
        return client.request("production-coordination",**kwargs).get("reserve_inbox",{}).get("rows",[])
    def decide(row,action="approved",note="Проверено"):
        return dict(request_id=row["request_id"],material_revision=row["material_revision"],
            rule_revision=row["rule_revision"],decision=action,note=note)
    def notified(client):
        return has_notification(client,"reserve_review",order)
    assert ask(main,"0.3")["status"]==ask(main,"0.2")["status"]=="approved"
    assert task()["reserved_quantity"]==2500 and not inbox(lead)
    pending=ask(main,"0.4")
    assert pending["status"]=="pending" and not inbox(lead) and not inbox(alternate)
    assert has_notification(owner,"task_reserve_requested",order)
    changed=owner.request(grant,rule(senior_id,1,10))["reserve_rule"]
    assert changed["allowance"]==10 and changed["revision"]==2 and changed["reviewer_id"]==senior_id
    assert changed["history"][0]["reviewer"]=="Главный смены"
    owner.request(grant,rule(alt_id,1),expect=409)
    owner.request(grant,dict(allowance=75),expect=409)
    row,=inbox(lead,order=order)
    assert not inbox(lead,order=str(uuid.uuid4())) and not inbox(tech) and not inbox(alternate)
    assert notified(lead) and not notified(alternate)
    assert row["norm"]==2000 and row["required_quantity"]==2500 and row["quantity"]==400 and row["allowance_at_request"]==25
    assert not {"order_id","task_id","material_id","rate","price","amount","clinic","case_code","patient","cost","file"} & row.keys()
    assert not lead.request("production-queue",order=order)
    lead.request("order",id=order,expect=403)
    for client in (tech,alternate,other,foreign,admin):
        client.request(post,decide(row),expect=403)
    owner.request("production-pause",dict(id=order,reason="Пауза на проверку"))
    assert inbox(lead)[0]["paused"]
    lead.request(post,decide(row),expect=409)
    owner.request("production-resume",dict(id=order))
    print("PASS 25% cumulative boundary, snapshot, assignment of an existing request, three roles, no orders or pay, pause")
    owner.request(grant,rule(alt_id,2))
    assert not notified(lead) and notified(alternate)
    lead.request(post,decide(row),expect=403)
    owner.request(grant,rule(senior_id,3))
    lead.request(post,decide(row),expect=409)
    row,=inbox(lead)
    req=decide(row)
    key=str(uuid.uuid4())
    ok=lead.request(post,req,key=key)
    assert ok["status"]=="approved" and ok==lead.request(post,req,key=key)
    lead.request(post,dict(req,note="Иначе"),key=key,expect=409)
    lead.request(post,req,expect=409)
    assert not notified(lead) and not has_notification(owner,"task_reserve_requested",order)
    assert has_notification(tech,"task_reserve_approved",order)
    assert task()["reserved_quantity"]==2500 and task()["required_quantity"]==2900
    owner.request("stock-receipt",dict(material=main,quantity="0.4",unit_cost="100",note="Synthetic"))
    assert task()["reserved_quantity"]==2900
    hist=next(i for i in current()["reserve_request_history"] if i["id"]==pending["id"])
    assert hist["reviewer"]=="Главный смены" and hist["reviewed_under"]==4 and hist["required_at_request"]==2500
    owner.request(grant,rule(worker_id,4))
    lead.request(post,req,key=key,expect=403)
    print("PASS stale assignment, one decision and reserve, request replay after revocation denied, shortage and replenishment")
    own=ask(extra,"0.3")
    assert own["status"]=="pending" and not inbox(tech) and not notified(tech)
    tech.request(post,dict(req,request_id=own["id"],rule_revision=5),expect=409)
    owner.request(grant,rule(senior_id,5))
    row,=inbox(lead)
    assert row["sku"]=="Extra" and row["norm"]==1000
    lead.request(post,decide(row,"rejected",""),expect=422)
    lead.request(post,decide(row,"rejected","Сначала проверьте остаток"))
    assert task()["extra_materials"][0]["reserved_quantity"]==1000
    assert has_notification(tech,"task_reserve_rejected",order)
    ask(extra,"0.3")
    lead.request(post,decide(inbox(lead)[0]))
    assert task()["extra_materials"][0]["reserved_quantity"]==1300
    final=ask(extra,"0.1")
    old=decide(inbox(lead)[0])
    owner.request("staff-access",dict(id=senior_id,enabled=False))
    owner.request("staff-access",dict(id=senior_id,enabled=True))
    lead=sign_in(f["lead"],f["password"])
    assert not inbox(lead) and not notified(lead) and not get()["reviewer_id"]
    assert get()["revision"]==7
    owner.request(grant,rule(senior_id,6),expect=409)
    lead.request(post,old,expect=403)
    owner.request("production-reserve-review",dict(work,material_id=extra,material_revision=task()["material_revision"],
        request_id=final["id"],decision="approved"))
    assert task()["extra_materials"][0]["reserved_quantity"]==1400 and not has_notification(owner,"task_reserve_requested",order)
    assert task()["reserved_quantity"]==2900
    print("PASS self-approval blocked, extra SKU approve/reject, disabled account cannot regain authority, owner fallback")


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
