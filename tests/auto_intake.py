"""Only on the disposable PostgreSQL cluster. Actual HTTP handlers and no real mail."""
import io
import json
import os
import uuid
import zipfile
from concurrent.futures import ThreadPoolExecutor
from journal_shift import setup, toggle
from portal_pricing import configure
from smoke import Client, ORIGIN, owner_token
from supply_roles import sign_in


def isolated():
    assert ORIGIN=="https://dental.invalid" and os.environ["PGHOST"].startswith("/tmp/dental-check-")


def exercise(f):
    isolated()
    configure(f)
    owner,admin,doctor,shared,tech=[sign_in(f[k],f["password"]) for k in ("email","administrator","doctor","shared","technician")]
    clinic=f["clinic"]
    action="journal-auto-intake"
    policy=dict(clinic=clinic,mode="delivery",confirmed=True,revision=0,accrual=1,partial=False)
    directory=lambda: owner.request("clinic-directory",dict(q="",page=1))["rows"][0]
    assert directory()["intake_rule"] is None
    other=Client()
    other.register("Other lab",owner_token(),f["password"])
    toggle(other.session()["lab_id"],True)
    other.request(action,policy,expect=404)
    for client in (admin,doctor,tech):
        client.request(action,policy,expect=403)
    owner.request(action,policy,expect=409)
    owner.request("journal-accrual",dict(clinic=clinic,revision=0,basis="handoff",confirmed=True))
    policy["partial"]=directory()["allow_partial_handoff"]
    owner.request(action,dict(policy,confirmed=False),expect=422)
    view=lambda oid: owner.request("order",id=oid)
    card=lambda oid: admin.request("journal",id=oid)
    line=dict(catalog_id=f["P-ZR"],quantity=2,teeth="11 12",shade="A2")
    preview=lambda client,sku: client.request("catalog",basket=sku)["version"]
    base=dict(title="Пара коронок",priority="normal",source="digital",branch=f["branch"],due_on=f["due"],
              items=[line],basket_version=preview(doctor,f["P-ZR"]+":2"))
    collection=dict(visit_date=f["due"],window_from="10:00",window_to="11:00",contact="Регистратура",shipment_count=2)
    physical=dict(base,source="physical",collection=collection)
    submit=lambda client,body: client.request("new-order",body)["id"]
    before=submit(doctor,base)
    assert view(before)["status"]=="new" and not view(before)["intake_decision"]
    assert owner.request(action,policy)==dict(revision=1)
    owner.request(action,policy,expect=409)
    assert directory()["intake_rule"]["mode"]=="delivery"
    assert "intake_rule" not in admin.request("clinic-directory",dict(q="",page=1))["rows"][0]
    doctor.request("status",dict(id=before,status="accepted"),expect=403)
    doctor.request("new-order",dict(base,basket_version="wrong"),expect=409)
    doctor.request("new-order",dict(base,collection=collection),expect=422)
    doctor.request("new-order",dict(physical,collection=dict(collection,window_to="09:00")),expect=422)
    key=str(uuid.uuid4())
    repeat=lambda _: doctor.request("new-order",dict(base,case_code="CL-1",handover_mode="self"),key=key)["id"]
    with ThreadPoolExecutor(max_workers=2) as pool:
        a,b=pool.map(repeat,range(2))
    assert a==b
    digital=view(a)
    assert digital["status"]=="accepted" and digital["handover_mode"]=="delivery"
    assert digital["intake_decision"]["outcome"]=="accepted" and digital["intake_decision"]["revision"]==1
    assert len(digital["tasks"])==2 and len(digital["history"])==2 and int(digital["total"])==840000
    assert digital["history"][0]["author"]=="Автоприём · правило № 1"
    for member in (owner,admin,doctor):
        events=member.request("notifications")["rows"]
        assert [e["type"] for e in events if e["reference_id"]==a and e["type"].startswith("order_")]==["order_accepted"]
        if member!=doctor:
            assert [e["type"] for e in events if e["reference_id"]==before and e["type"].startswith("order_")]==["order_new"]
    assert "intake_decision" not in doctor.request("order",id=a)
    tech.request("production-finish",dict(id=digital["tasks"][0]["id"],order_id=a,minutes=1),expect=409)
    print("Digital: scoped doctor, personal price, two tasks and one concurrent replay. Scan still required.")
    p=submit(doctor,dict(physical,collection=dict(collection,mode="here",shipment_ids=[a])))
    picked=card(p)
    assert picked["status"]=="accepted" and len(picked["samples"])==2
    assert len(set(r["request_id"] for r in picked["samples"]))==1
    assert all(r["address"]=="Тестовая, 1" and r["status"]=="new" and not r["local_intake"] and not r["checked_at"] for r in picked["samples"])
    assert all(i["missing_sample"] for i in picked["items"])
    tech.request("production-finish",dict(id=view(p)["tasks"][0]["id"],order_id=p,minutes=1),expect=409)
    print("Physical: one collection, two packages, no forged local receipt. Production blocked.")
    def pending(body,reason,client=doctor):
        oid=submit(client,body)
        row=view(oid)
        assert row["status"]=="new" and not row.get("tasks") and not row["handover_mode"],reason
        assert row["intake_decision"]["outcome"]==reason,(reason,row["intake_decision"])
        assert not card(oid)["samples"]
        return oid
    pending(dict(base,case_code="cl-1"),"duplicate")
    pending(dict(base,priority="urgent"),"deadline")
    pending(dict(base,items=[dict(line,shade="")]),"parameters")
    pending(dict(base,source="physical"),"collection")
    pending({k:v for k,v in base.items() if k!="basket_version"},"price")
    pending(dict(base,basket_version=preview(shared,f["P-ZR"]+":2")),"personal",shared)
    missing=owner.request("catalog-item",dict(name="Без маршрута",sku="NONE",unit="шт.",price="500",journal_kind="single"))["id"]
    pending(dict(base,items=[dict(line,catalog_id=missing)],basket_version=preview(doctor,missing+":2")),"plan")
    code=owner.request("piecework-code",dict(code="PREP",title="Подготовка",basis="order",dispatch="scan"))["id"]
    for i,sku in enumerate((f["P-VE"],missing)):
        owner.request("production-template",dict(id=sku,steps=[dict(work_code_id=code,name="Подготовка",minutes=5+i),dict(name="Обработка",minutes=10)]))
    conflict=dict(physical,items=[dict(line,catalog_id=f["P-VE"]),dict(line,catalog_id=missing,teeth="13 14")],
        basket_version=preview(doctor,f["P-VE"]+":2,"+missing+":2"))
    pending(conflict,"review")
    owner.request("journal-accrual",dict(clinic=clinic,revision=1,basis="ready",confirmed=True))
    pending(physical,"terms")
    owner.request(action,dict(policy,revision=1),expect=409)
    owner.request(action,dict(policy,revision=1,accrual=2,mode="self"))
    assert view(submit(doctor,base))["handover_mode"]=="self"
    owner.request(action,dict(clinic=clinic,revision=2,mode="manual"))
    oid=pending(physical,"manual")
    current=card(oid)
    assert current["intake"]["collection"]==collection
    admin.request("status",dict(id=oid,status="accepted",handover_mode="self",intake_version=current["intake"]["version"]))
    assert len(card(oid)["samples"])==2 and len(view(oid)["tasks"])==2
    assert view(before)["status"]=="new" and view(a)["intake_decision"]==digital["intake_decision"]
    with owner.http.open(ORIGIN+"/api.php?action=lab-export",timeout=30) as res:
        with zipfile.ZipFile(io.BytesIO(res.read())) as archive:
            saved=lambda name: list(map(json.loads,archive.read("data/"+name+".jsonl").splitlines()))
            assert len(saved("clinic_intake_rules"))==3
            assert len([r for r in saved("portal_intake_decisions") if r["outcome"]=="accepted"])==3
            assert len(saved("logistics_requests"))==2 and not saved("order_charges")
    print("PASS auto intake: disabled, clinic and role scope, contract change, late plan rollback, manual pickup, export, zero charges.")


if __name__=="__main__":
    isolated()
    data=setup()
    try:
        exercise(data)
    finally:
        toggle(data["lab"],False)
