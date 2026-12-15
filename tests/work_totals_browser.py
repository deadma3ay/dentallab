"""UX-04. Only with the disposable --work-totals peer."""
import json
import os
import re
import uuid


def check(data,due,billed,advance):
    row=data["work_totals"]
    assert [row[k] for k in ("outstanding","billed","unbilled","available")]==[due,billed,due-billed,advance],row


def fixture(f):
    from datetime import datetime
    from zoneinfo import ZoneInfo
    from supply_roles import sign_in,invite
    from smoke import Client,ORIGIN,owner_token
    assert ORIGIN=="https://dental.invalid" and os.environ["PGHOST"].startswith("/tmp/dental-check-")
    users={k:sign_in(f[k],f["password"]) for k in ("email","administrator","technician")}
    owner=users["email"]
    users["accountant"],_=invite(owner,"accountant",f["password"],uuid.uuid4().hex[:8])
    clinic=f["clinic"]
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    owner.request("journal-policy",dict(clinic=clinic,allow_partial_handoff=True))
    scope=dict(clinic=clinic,catalog_id=f["catalog"],doctor_id=f["doctors"][0])
    quote=owner.request("journal-quote",**scope)
    order=owner.request("journal-create",dict(scope,version=quote["version"],kind="single",teeth=["11","12"],
        branch=f["branch"],shade="A2",due_on=day,handover_mode="self",source="digital"))["id"]
    owner.request("production-source",dict(order_id=order,reference="UX04"))
    for task in owner.request("order",id=order)["tasks"]:
        owner.request("production-finish",dict(order_id=order,id=task["id"],minutes="10"))
    items=owner.request("journal",id=order)["items"]
    for item in items:
        owner.request("production-quality",dict(order_id=order,checked=True,item_id=item["id"]))
    for n,item in enumerate(items,1):
        owner.request("journal-handoff",dict(id=order,item_ids=[item["id"]],handed_on=day,recipient="Получатель"))
        check(owner.request("clinic-overview",clinic=clinic),450000*n,0,0)
    receipt=dict(clinic=clinic,amount="3000",method="bank",reference="UX04-1",received_on=day,auto=True)
    plan=owner.request("receipt-plan",receipt)
    owner.request("receipt-confirm",dict(receipt,version=plan["version"]))
    assert owner.request("journal",id=order)["balance"]==600000
    check(owner.request("documents",finance=1),600000,0,0)
    credit=owner.request("advance-receive",dict(clinic=clinic,amount="1000",reference="UX04-2"))["id"]
    check(owner.request("clinic-overview",clinic=clinic),600000,0,100000)
    owner.request("advance-refund",dict(clinic=clinic,advance=credit,amount="100",reference="UX04-3",reason="Возврат"))
    check(users["accountant"].request("documents",finance=1,clinic=clinic),600000,0,90000)
    assert "work_totals" not in users["administrator"].request("clinic-overview",clinic=clinic)
    assert "work_totals" not in owner.request("documents",clinic=clinic)
    for role in ("administrator","technician"):
        users[role].request("documents",finance=1,clinic=clinic,expect=403)
    other=Client()
    other.register("Отдельная лаборатория",owner_token(),f["password"])
    other.request("documents",finance=1,clinic=clinic,expect=404)
    check(other.request("documents",finance=1),0,0,0)
    return users,dict(f,day=day,order=order)


def bill(users,f):
    from finance_shift import delivered
    owner,clinic,day=users["email"],f["clinic"],f["day"]
    job=dict(id=f["order"],kind="invoice")
    draft=owner.request("document-preview",**job)
    owner.request("issue",dict(job,preview_hash=draft["preview_hash"]))
    check(owner.request("clinic-overview",clinic=clinic),600000,600000,90000)
    filtered=owner.request("documents",finance=1,clinic=clinic,q="missing-ux04")
    check(filtered,600000,600000,90000)
    assert int(filtered["totals"]["due"])==0 and filtered["count"]==0
    orders=[delivered(f,owner,users["technician"],day) for _ in range(2)]
    check(owner.request("documents",finance=1),2400000,600000,90000)
    group=dict(mode="handoff",period=day[:7],orders=",".join(orders),clinic=clinic,use_credit="0")
    draft=owner.request("period-document-preview",**group)
    owner.request("period-document-issue",dict(group,preview_hash=draft["preview_hash"]))
    check(owner.request("documents",finance=1),2400000,2400000,90000)
    check(owner.request("clinic-overview",clinic=clinic),2400000,2400000,90000)
    other=owner.request("clinic",dict(name="Другой заказчик"))["id"]
    owner.request("advance-receive",dict(clinic=other,amount="200",reference="UX04-4"))
    check(owner.request("documents",finance=1),2400000,2400000,110000)
    check(owner.request("documents",finance=1,clinic=other),0,0,20000)


def run(pw,peer,folder):
    from isolated_browser_client import session,expect,read_peer
    f,visit,_,errors,browser=session(pw,peer)
    try:
        path="clinics/"+f["clinic"]
        for role,route in (("email",path),("email",path+"?mode=finance"),("accountant","finance")):
            page=visit(role,route)
            panel=page.get_by_role("region",name="Остатки за всё время")
            expect(panel).to_be_visible()
            for label,number in zip(("К получению по работам","Из них по счетам","Без счёта","Свободный аванс"),
                                    (r"6\s*000","0",r"6\s*000","900")):
                dt=panel.get_by_text(label,exact=True)
                expect(dt.locator("..").locator("dd")).to_have_text(re.compile("^"+number+r",00\s*₽$"))
            for width in (1366,390,320):
                page.set_viewport_size(dict(width=width,height=840))
                assert page.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),(route,width)
                assert panel.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),(route,width)
                if route==path:
                    panel.screenshot(path=folder/f"Dental-UX04-{width}.png",animations="disabled")
            if route==path:
                panel.get_by_role("link",name="Сверить по работам").click()
                expect(page.get_by_role("region",name="Расчёты по работам")).to_contain_text(re.compile(r"6\s*000,00"))
            page.context.close()
        print(json.dumps({"simulation":"bill"}),file=peer.stdin,flush=True)
        assert read_peer(peer)["billed"]
        page=visit("email",path+"?mode=finance")
        panel=page.get_by_role("region",name="Остатки за всё время")
        expect(panel.get_by_text("Из них по счетам",exact=True).locator("..")).to_contain_text(re.compile(r"24\s*000,00"))
        expect(panel.get_by_text("Без счёта",exact=True).locator("..").locator("dd")).to_have_text(re.compile(r"^0,00\s*₽$"))
        assert not errors,errors
        print("PASS UX-04: partial handoff, 9000 – 3000, invoice, grouped invoice, filters, credit, refund, grants, 3 widths")
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
