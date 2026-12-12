"""Repeat only checked values, keep the old order immutable and reprice at acceptance."""
import uuid
from datetime import datetime
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from smoke import Client, owner_token
from supply_roles import sign_in


def seed(f):
    owner=sign_in(f["email"],f["password"])
    today=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    scope=dict(clinic=f["clinic"],doctor_id=f["doctors"][0],catalog_id=f["catalog"])
    quote=owner.request("journal-quote",**scope)
    work=dict(catalog_id=f["catalog"],kind="single",teeth=["11","12"],shade="A2",material="Керамика",
              implant_system="QA 01",input_kinds=["digital","digital"],version=quote["version"],note="Только первый случай")
    form=dict(clinic=f["clinic"],doctor_id=scope["doctor_id"],branch=f["branch"],due_on=today,
              handover_mode="self",works=[work])
    source=owner.request("journal-create",form)
    f["order"]=source["id"]
    owner.request("clinic-catalog-price",dict(clinic=f["clinic"],item=f["catalog"],price="5200"))
    return owner,scope,form,source


def exercise(f):
    owner,scope,form,source=seed(f)
    admin,tech=[sign_in(f[k],f["password"]) for k in ("administrator","technician")]
    source_id=source["id"]
    foreign=Client()
    foreign.register("Другая лаборатория",owner_token(),f["password"])
    lab=foreign.session()["lab_id"]
    toggle(lab,True)
    try:
        for actor,code in [(foreign,404),(tech,403)]:
            actor.request("journal-repeat-preview",id=source_id,expect=code)
            actor.request("journal-repeat",dict(id=source_id),expect=code)
    finally:
        toggle(lab,False)

    def review():
        return admin.request("journal-repeat-preview",id=source_id)
    before=owner.request("journal",id=source_id)
    original=review()
    assert original["doctor"]["active"] and original["branch"]["active"]
    assert "Только первый случай" not in str(original) and source["case_code"] not in str(original)
    first,second=[i["id"] for i in original["items"]]
    action="journal-repeat"
    data=dict(id=source_id,item_ids=[second,first],version=original["version"],keep_doctor=False,
              parameters={first:["shade","material"],second:["implant_system"]})
    for bad in [{first:[]},{first:["note"],second:[]},{first:["shade","shade"],second:[]},{first:[],second:["price"]}]:
        admin.request(action,dict(data,parameters=bad),expect=422)
    admin.request(action,dict(data,version="old"),expect=409)
    admin.request(action,dict(data,version=owner.request("journal-repeat-preview",id=source_id)["version"]),expect=409)
    assert not admin.request("journal-draft")["body"]
    key=str(uuid.uuid4())
    draft=admin.request(action,data,key=key)
    assert admin.request(action,data,key=key)==draft
    admin.request(action,data,expect=409)
    body=admin.request("journal-draft")["body"]
    assert set(body)=={"clinic","branch","works","plan"} and not body["plan"] and body["branch"]==f["branch"]
    a,b=body["works"]
    assert [a["teeth"],b["teeth"]]==[["11"],["12"]]
    assert (a["shade"],a["implant_system"],a["material"])==("A2","","Керамика")
    assert (b["shade"],b["implant_system"],b["material"])==("","QA 01","")
    assert all(not set(w)&{"note","price","technical_note","version","sample_ids","source_snapshot"} for w in [a,b])
    admin.request("journal-draft-clear",dict(revision=draft["revision"]))
    current=dict(id=f["catalog"],sku="ZR-CROWN",name="Коронка новая",unit="шт.",price="4500",material="Цирконий")
    owner.request("catalog-item",dict(current,journal_kind="bridge"))
    assert all(x["reason"] for x in review()["items"])
    admin.request(action,data,expect=409)
    admin.request(action,dict(data,version=review()["version"]),expect=409)
    owner.request("catalog-item",dict(current,journal_kind="single",tariff_revision=1))
    data.update(version=review()["version"],keep_doctor=True)
    admin.request(action,data,expect=422)
    data["parameters"]={first:["shade"],second:["shade"]}
    draft=admin.request(action,data)
    body=admin.request("journal-draft")["body"]
    w,=body["works"]
    assert w["teeth"]==["11","12"] and not w["material"] and w["item"]["material"]=="Цирконий"
    assert body["doctor"]==scope["doctor_id"]
    form["draft_revision"]=draft["revision"]
    admin.request("journal-create",form,expect=409)
    assert admin.request("journal-draft")["body"]==body
    quote=admin.request("journal-quote",**scope)
    assert quote["price"]==520000
    form["works"]=[dict(catalog_id=w["item"]["id"],kind=w["kind"],teeth=w["teeth"],shade=w["shade"],
                        input_kinds=[w["input"]]*2,version=quote["version"])]
    accepted=admin.request("journal-create",form)
    assert accepted["case_code"]!=source["case_code"]
    assert not admin.request("journal-draft")["body"]
    assert before["items"]==owner.request("journal",id=source_id)["items"]
    assert [r["unit_price"] for r in before["items"]]==[450000,450000]
    after=admin.request("journal",id=accepted["id"])["items"]
    assert all(r["unit_price"]==520000 and not r["technical_note"] and r["material"]=="Цирконий" for r in after)
    doctor=scope["doctor_id"]
    archived=owner.request("clinic-doctor-review",clinic=f["clinic"],id=doctor)
    owner.request("clinic-doctor-active",dict(clinic=f["clinic"],id=doctor,active=False,version=archived["version"],
                  review_work=True,review_access=True))
    admin.request(action,data,expect=409)
    suggestions=admin.request("journal-suggestions")
    assert not suggestions["doctors"] and suggestions["clinics"][0]["id"]==f["clinic"]
    changed=review()
    assert not changed["doctor"]["active"]
    admin.request(action,dict(data,version=changed["version"],keep_doctor=False))
    assert "doctor" not in admin.request("journal-draft")["body"]
    print("OK repeat review, item-specific choices, current catalog, stale doctor and price, new code, 9000 -> 10400, role and lab isolation")


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
