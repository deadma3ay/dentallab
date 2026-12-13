"""Synthetic lab, through the actual API, only on the disposable database."""
import os
import subprocess
import uuid
from journal_shift import setup, toggle
from portal_pricing import configure
from smoke import Client, ORIGIN, owner_token
from supply_roles import sign_in


def exercise(f):
    owner,admin,doctor,tech=[sign_in(f[k],f["password"]) for k in ("email","administrator","doctor","technician")]
    clinic=f["clinic"]
    a,b,c,m=[f[k] for k in ("P-ZR","P-BR","P-VE","P-MO")]
    def catalog(ident):
        return owner.request("catalog",id=ident)
    def rule(first,second,allow=True):
        row=catalog(first)
        return dict(id=first,peer=second,allow=allow,tariff_revision=row["tariff_revision"],
                    peer_revision=catalog(second)["tariff_revision"],tooth_revision=row["tooth_revision"])
    action="journal-tooth-pair"
    initial=rule(a,b)
    for client in (admin,doctor,tech):
        client.request(action,initial,expect=403)
    other=Client()
    other.register("Лаборатория",owner_token(),f["password"])
    foreign=other.request("catalog-item",dict(name="Другой артикул",sku="OUT",unit="шт.",price="500",journal_kind="single"))["id"]
    owner.request(action,dict(initial,peer=foreign),expect=404)
    owner.request(action,dict(initial,peer=a),expect=422)
    owner.request(action,dict(initial,peer=m),expect=422)
    owner.request(action,dict(initial,peer_revision=78),expect=409)
    def line(ident,teeth="14"):
        return dict(catalog_id=ident,teeth=teeth,quantity=len(teeth.split()) or 1,shade="B1")
    one,two,three=line(a),line(b,"14 15 16"),line(c)
    def preview(*rows,**kw):
        return doctor.request("catalog",basket=",".join(r["catalog_id"]+":"+str(r["quantity"]) for r in rows),**kw)
    def send(*rows,version=None,expect=200):
        return doctor.request("new-order",dict(title="Тест совместимости",priority="normal",source="digital",
            branch=f["branch"],due_on=f["due"],items=list(rows),
            basket_version=version or preview(*rows)["version"]),expect=expect)
    before=preview(one,two)
    send(one,two,expect=422)
    key=str(uuid.uuid4())
    allowed=owner.request(action,initial,key=key)
    assert owner.request(action,initial,key=key)==allowed
    assert [r["id"] for r in catalog(a)["tooth_pairs"]]==[b] and catalog(b)["tooth_pairs"][0]["id"]==a
    owner.request(action,initial,expect=409)
    owner.request("catalog-active",dict(id=b,active=False,tariff_revision=0),expect=409)
    owner.request("catalog-item",dict(id=a,name="Тест",sku="P-ZR",unit="шт.",price="4500",journal_kind="model",tariff_revision=0),expect=409)
    send(one,two,version=before["version"],expect=409)
    send(one,one,expect=422)
    send(line(a,"14 14"),expect=422)
    send(line(b,"14 14"),expect=422)
    owner.request(action,rule(c,b))
    send(one,two,three,expect=422)
    assert preview(one,two)["together"]=={a:[b],b:[a]}
    owner.request(action,rule(a,c))
    full=send(two,one,three)["id"]
    assert owner.request("order",id=full)["total"]==1630005
    print("Pair grants OK. Role, lab, stale peer, replay, shape, archive, intra-work duplicates, explicit triangle.")
    def intake(order):
        return admin.request("journal",id=order)["intake"]
    def decision(order):
        return dict(id=order,status="accepted",handover_mode="self",intake_version=intake(order)["version"])
    stale=decision(full)
    base=send(one)["id"]
    extra=preview(two,extend=base)
    assert extra["together"]=={a:[b],b:[a]}
    doctor.request("order-catalog",dict(id=base,items=[two],basket_version=extra["version"]))
    admin.request("status",decision(base))
    def card(order):
        return owner.request("order",id=order)
    assert len(card(base)["tasks"])==2 and card(base)["total"]==1620000
    question=send(two,line(a,""))["id"]
    info=intake(question)
    q=admin.request("order-clarify",dict(id=question,recipient_id=doctor.session()["id"],
        question="Уточните номер",intake_version=info["version"]))
    reply=dict(id=question,request_id=q["id"],answers=[dict(item_id=info["missing"][0]["item_id"],teeth="14")],
        comment="Уточнение")
    owner.request(action,rule(b,a,False))
    doctor.request("order-clarification-answer",reply,expect=422)
    assert intake(question)["pending"] and "14" in intake(full)["tooth_conflict"]
    admin.request("status",stale,expect=409)
    admin.request("status",decision(full),expect=409)
    assert "accepted" not in card(full)["next"] and card(full)["status"]=="new"
    assert subprocess.check_output(["psql","-d","test_tooth_pairs","-Atc",
        f"SELECT count(*) FROM production_tasks WHERE order_id='{uuid.UUID(full)}'"],text=True).strip()=="0"
    assert len(card(base)["tasks"])==2 and card(base)["total"]==1620000
    owner.request(action,rule(a,b))
    doctor.request("order-clarification-answer",reply)
    admin.request("status",decision(question))
    assert len(card(question)["tasks"])==2
    print("Pending and accepted OK. Revoke both ways, hold pending acceptance, atomic clarification, two independent tasks intact.")
    scope=dict(doctor_id=f["doctors"][1],clinic=clinic)
    def quote():
        return admin.request("journal-quote",**scope,catalog_ids=",".join([a,b,c]))
    def journal(data,*rows,expect=200):
        works=[dict(catalog_id=r["catalog_id"],teeth=r["teeth"].split(),input_kinds=["digital"],shade=r["shade"],
                    version=data[r["catalog_id"]]["version"],kind="bridge" if r["catalog_id"]==b else "single") for r in rows]
        return admin.request("journal-create",dict(**scope,works=works,branch=f["branch"],handover_mode="self",
            due_on=f["due"]),expect=expect)
    old=quote()
    assert set(old[a]["together"])=={b,c}
    owner.request(action,rule(c,a,False))
    journal(old,one,two,expect=409)
    fresh=quote()
    journal(fresh,one,one,expect=422)
    journal(fresh,one,two,three,expect=422)
    oid=journal(fresh,two,one)["id"]
    assert len(card(oid)["tasks"])==2 and [i["quantity"] for i in card(oid)["items"]]==[3,1]
    owner.request(action,rule(b,a,False))
    owner.request("production-source",dict(order_id=oid,reference="QA-PAIR-01"))
    for task in card(oid)["tasks"]:
        tech.request("production-finish",dict(id=task["id"],order_id=oid,minutes=10))
    owner.request("production-quality",dict(order_id=oid,checked=True))
    delivered=owner.request("journal-handoff",dict(id=oid,item_ids=[str(i["id"]) for i in card(oid)["items"]],
        handed_on=f["day"],recipient="Тест"))
    assert delivered["charged"]==1620000 and owner.request("journal",id=oid)["balance"]==1620000
    print("Journal OK. Same tooth, 3-link bridge 12000 plus one item 4200, 2 tasks, QC and 16200 due after rule removal.")


if __name__=="__main__":
    assert ORIGIN=="https://dental.invalid" and os.environ["PGHOST"].startswith("/tmp/dental-check-")
    f=setup()
    try:
        exercise(configure(f))
    finally:
        toggle(f["lab"],False)
