"""Run on a new synthetic journal lab. No existing customer records."""
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo
import uuid
from journal_shift import setup, toggle
from smoke import Client
from supply_roles import sign_in


def configure(f):
    owner=sign_in(f["email"],f["password"])
    assert owner.session()["lab_id"]==f["lab"] and owner.session()["journal"] and f["email"].endswith("@example.test")
    assert owner.request("journal",filter="all")["count"]==0
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date()
    f.update(day=str(day),due=str(day+timedelta(days=3)))
    tech_id=sign_in(f["technician"],f["password"]).session()["id"]
    for kind,name,sku,price in [("single","Коронка из циркония","P-ZR","4500"),("bridge","Мост","P-BR","4000"),
                                ("single","Винир","P-VE","100.05"),("model","Модель","P-MO","600")]:
        ident=owner.request("catalog-item",dict(name=name,sku=sku,price=price,unit="шт.",journal_kind=kind))["id"]
        owner.request("production-template",dict(id=ident,steps=[dict(name="Обработка",minutes=10,technician_id=tech_id)]))
        f[sku]=ident
    for name,profile in [("doctor",f["doctors"][1]),("shared","clinic")]:
        f[name]=Client().register(name,owner.request("invite",dict(id=f["clinic"],clinic_doctor_id=profile))["token"],f["password"])
    owner.request("clinic-catalog-price",dict(clinic=f["clinic"],item=f["P-ZR"],price="4400"))
    owner.request("journal-rate",dict(clinic=f["clinic"],doctor_id=f["doctors"][1],catalog_id=f["P-ZR"],
        valid_from=f["day"],price="4200",revision=0))
    return f


def exercise(f):
    owner,admin,doctor,shared=[sign_in(f[k],f["password"]) for k in ("email","administrator","doctor","shared")]
    clinic=f["clinic"]
    first,second=f["doctors"]
    crown,bridge,veneer,model=[f[k] for k in ("P-ZR","P-BR","P-VE","P-MO")]
    def preview(client,sku,qty=1,**kw):
        return client.request("catalog",basket=sku+":"+str(qty),**kw)
    def create(item,teeth="11 12",qty=2,**kw):
        return dict(title="Две работы",priority="normal",source="digital",branch=f["branch"],due_on=f["due"],
            items=[dict(catalog_id=item,teeth=teeth,quantity=qty,shade="A2",price="0")],**kw)
    def view(oid): return owner.request("order",id=oid)
    def intake(oid): return admin.request("journal",id=oid)["intake"]["version"]
    def accept(oid): return admin.request("status",dict(id=oid,status="accepted",intake_version=intake(oid)))
    def quoteRate(doctor_id,item): return owner.request("journal-quote",clinic=clinic,doctor_id=doctor_id,catalog_id=item)
    assert doctor.session()["portal_pricing"]
    for d,expected in [(first,440000),(second,420000)]:
        quote=preview(shared,crown,2,doctor_id=d)
        assert quote["total"]==2*expected==quoteRate(d,crown)["price"]*2
        item,=shared.request("catalog",doctor_id=d,q="P-ZR")["rows"]
        assert item["price"]==expected and "list_price" not in item and "clinic_price" not in item
    assert doctor.request("catalog",q="P-ZR")["rows"][0]["price"]==420000
    doctor.request("catalog",doctor_id=first,expect=403)
    preview(doctor,crown,doctor_id=first,expect=403)
    preview(shared,crown,doctor_id=str(uuid.uuid4()),expect=404)
    personal=preview(doctor,crown,2)
    doctor.request("new-order",create(crown,basket_version=preview(shared,crown,2,doctor_id=first)["version"]),expect=409)
    doctor.request("new-order",create(crown,doctor_id=first),expect=403)
    request=create(crown,basket_version=personal["version"])
    key=str(uuid.uuid4())
    oid=doctor.request("new-order",request,key=key)["id"]
    assert doctor.request("new-order",request,key=key)["id"]==oid
    assert view(oid)["total"]==840000 and [i["teeth"] for i in view(oid)["items"]]==["11","12"]
    assert all(i["price_source"]=="doctor" and i["quantity"]==1 for i in view(oid)["items"])
    accept(oid)
    assert len(view(oid)["tasks"])==2 and admin.request("journal",id=oid)["total"]==840000
    change=dict(doctor_id=second,clinic=clinic,catalog_id=crown,valid_from=f["day"],revision=1)
    owner.request("journal-rate",dict(change,price="4300"))
    owner.request("journal-rate",dict(change,price="4200",revision=2))
    doctor.request("new-order",request,expect=409)
    assert view(oid)["total"]==840000
    owner.request("journal-rate",dict(change,price="4300",revision=3,valid_from=f["due"]))
    assert preview(doctor,crown,2)["total"]==880000
    assert view(oid)["total"]==840000
    print("Doctor pricing OK. Personal and shared catalog, own doctor only, 8800 vs 8400, two tasks, same amount stale revision, future price.")
    doctor.request("new-order",create(crown,"11,11"),expect=422)
    doctor.request("new-order",create(model,"14",1),expect=422)
    doctor.request("new-order",create(bridge,"14",1),expect=422)
    doctor.request("new-order",create(crown,"",21),expect=422)
    b=doctor.request("new-order",create(bridge,"14, 15, 16",1))["id"]
    accept(b)
    assert view(b)["total"]==1200000 and len(view(b)["tasks"])==1 and view(b)["items"][0]["quantity"]==3
    owner.request("clinic-discount",dict(clinic=clinic,discount="10"))
    est=preview(doctor,veneer,2)
    assert est["total"]==18009 and est["rows"][0]["adjustment"]==-2001
    assert quoteRate(second,veneer)["price"]==9004==est["rows"][0]["price"]
    assert owner.request("catalog",id=veneer,clinic=clinic)["price"]==9004
    base=doctor.request("new-order",create(veneer,"11",1))["id"]
    assert view(base)["total"]==9004
    extra=preview(doctor,veneer,extend=base)
    assert extra["change"]==9005 and extra["total"]==18009
    append=dict(id=base,basket_version=extra["version"],items=create(veneer,"12",1)["items"])
    doctor.request("order-catalog",dict(append,items=create(veneer,"11",1)["items"]),expect=422)
    doctor.request("order-catalog",append)
    doctor.request("order-catalog",dict(append,items=create(veneer,"13",1)["items"]),expect=409)
    assert [i["price_adjustment"] for i in view(base)["items"]]==[-1001,-1000]
    assert view(base)["total"]==18009
    owner.request("order-price-override",dict(id=base,prices=["100.05","80"],intake_version=intake(base),reason="Согласована цена"))
    assert [i["price_adjustment"] for i in view(base)["items"]]==[-1001,0] and view(base)["total"]==17004
    accept(base)
    assert view(base)["total"]==17004
    pair=doctor.request("new-order",create(veneer,basket_version=est["version"]))["id"]
    owner.request("journal-accrual",dict(clinic=clinic,revision=0,basis="handoff",confirmed=True))
    owner.request("journal-policy",dict(clinic=clinic,allow_partial_handoff=True))
    admin.request("status",dict(id=pair,status="accepted",handover_mode="self",intake_version=intake(pair)))
    assert view(pair)["total"]==18009 and [i["price_adjustment"] for i in view(pair)["items"]]==[-1001,-1000]
    print("Portal composition OK. One bridge of three links, duplicate and limit, 9004+9005, append, manual override and no double discount.")
    tech=sign_in(f["technician"],f["password"])
    owner.request("production-source",dict(order_id=pair,reference="QA-PORTAL-001"))
    for task in view(pair)["tasks"]:
        tech.request("production-finish",dict(id=task["id"],order_id=pair,minutes=10))
    owner.request("production-quality",dict(order_id=pair,checked=True))
    card=lambda: owner.request("journal",id=pair)
    for item,cents in zip(card()["items"],[9004,9005],strict=True):
        body=dict(id=pair,item_ids=[item["id"]],handed_on=f["day"],recipient="Тест")
        key=str(uuid.uuid4())
        receipt=owner.request("journal-handoff",body,key=key)
        assert receipt["charged"]==cents and owner.request("journal-handoff",body,key=key)==receipt
    assert card()["balance"]==18009
    draft=owner.request("document-preview",id=pair,kind="invoice")
    bill=owner.request("issue",dict(id=pair,kind="invoice",preview_hash=draft["preview_hash"]))["id"]
    doc=owner.request("document",id=bill)
    assert int(doc["total"])==18009 and [i["price_adjustment"] for i in doc["snapshot"]["items"]]==[-1001,-1000]
    owner.request("payment",dict(id=bill,amount="90.04",reference="QA-PORTAL-1"))
    assert card()["balance"]==9005
    print("Portal to invoice OK. Two QC items, delivered separately, invoice 180.09, payment 90.04, balance 90.05.")
    stale=preview(doctor,crown,2)
    old=owner.request("catalog",id=crown,clinic=clinic)
    terms=dict(clinic=clinic,item=crown,price="4100",tariff_revision=old["tariff_revision"],
               pricing_revision=old["pricing_revision"],contract_revision=old["contract_revision"])
    owner.request("clinic-catalog-price",terms)
    owner.request("clinic-catalog-price",dict(terms,price="4444"),expect=409)
    owner.request("clinic-catalog-price",dict(terms,remove=True),expect=409)
    assert preview(doctor,crown,2)["total"]==820000
    owner.request("clinic-catalog-price",dict(terms,contract_revision=2,remove=True))
    assert preview(doctor,crown,2)["total"]==810000
    owner.request("clinic-catalog-price",dict(terms,contract_revision=3,price="4400"))
    assert preview(doctor,crown,2)["total"]==stale["total"]
    doctor.request("new-order",create(crown,basket_version=stale["version"]),expect=409)
    change=dict(id=veneer,name="Винир",price="250",sku="P-VE",unit="шт.",tariff_revision=0)
    owner.request("catalog-item",change)
    owner.request("catalog-item",dict(change,price="300"),expect=409)
    owner.request("catalog-active",dict(id=veneer,active=False,tariff_revision=0),expect=409)
    owner.request("catalog-item",dict(change,tariff_revision=1,price="100.05"))
    doctor.request("new-order",create(veneer,basket_version=est["version"]),expect=409)
    assert card()["balance"]==9005 and view(pair)["total"]==18009
    print("OR13 price revisions OK. Price change, removal and reinstatement, stale edit and archive, equal-price revisions, invoice unchanged.")


if __name__=="__main__":
    f=setup()
    try:
        exercise(configure(f))
    finally:
        toggle(f["lab"],False)
