"""Use a disposable lab, no purchase email, no external integrations."""
from datetime import datetime, timedelta
import json
from zoneinfo import ZoneInfo


def fixture(f):
    from journal_shift import toggle
    from smoke import Client, ORIGIN
    from supply_roles import sign_in
    assert ORIGIN=="https://dental.invalid"
    toggle(f["lab"],False)
    users={k:sign_in(f[k],f["password"]) for k in ("email","administrator","technician")}
    owner,admin,tech=users.values()
    clinic=Client()
    clinic.register("Клиника",owner.request("invite",dict(id=f["clinic"]))["token"],f["password"])
    today=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date()
    due=today+timedelta(days=2)
    expected=due+timedelta(days=1)
    material=owner.request("material",dict(name="Цирконий для фрезеровки",sku="ZR-HT",unit="г",minimum="0",target="0"))["id"]
    supplier=owner.request("supplier",dict(name="Учебный поставщик",email="lab@example.test"))["id"]
    owner.request("supplier-material",dict(supplier_id=supplier,material_id=material,supplier_sku="HT",
        preferred=True,unit_price="100"))
    owner.request("stock-receipt",dict(material=material,quantity="3",unit_cost="100",lot="А",note="Учебный приход"))
    owner.request("production-template",dict(id=f["catalog"],steps=[dict(name="Фрезеровка",minutes=12,
        technician_id=tech.session()["id"],material_id=material,quantity="2")]))
    def create(name,teeth,priority):
        order=owner.request("new-order",dict(title=name,clinic=f["clinic"],branch=f["branch"],
            doctor_id=f["doctors"][0],source="digital",priority=priority,due_on=due.isoformat(),
            items=[dict(catalog_id=f["catalog"],quantity=1,teeth=t,shade="A2") for t in teeth]))["id"]
        owner.request("status",dict(id=order,status="accepted"))
        owner.request("production-source",dict(order_id=order,reference="SCAN-"+teeth[0]))
        return order
    normal=create("Две коронки",["11","12"],"normal")
    urgent=create("Срочная коронка",["21"],"urgent")
    def gaps(user,oid):
        row,=user.request("orders",q="две" if oid==normal else "срочная")["rows"]
        return [s for t in row["team"] for s in t.get("supply_gaps",[])]
    assert not admin.request("orders",status="attention")["count"]
    assert len(gaps(owner,normal))==1 and gaps(owner,normal)[0]["missing"]==1000
    po=owner.request("purchase-prepare",dict(supplier_id=supplier))["id"]
    assert gaps(admin,normal)[0]["expected_on"] is None
    line,=owner.request("purchase-batch",id=po)["items"]
    assert int(line["quantity"])==3000
    owner.request("purchase-sent",dict(id=po))
    owner.request("supplier-invoice",dict(id=po,invoice_number="Т-1",invoice_date=today.isoformat(),invoice_amount="300"))
    owner.request("purchase-paid",dict(id=po,paid_on=today.isoformat(),payment_reference="УЧ-1"))
    owner.request("purchase-arrival",dict(id=po,revision=0,expected_on=expected.isoformat(),note="Ответ поставщика"))
    assert gaps(admin,normal)==[dict(need_by=due.isoformat(),expected_on=expected.isoformat())]
    assert gaps(owner,urgent)[0]["scheduled"]==2000
    for data in (clinic.request("orders"),clinic.request("order",id=normal)):
        assert all(key not in str(data) for key in ["supply_gaps",material,po,"ZR-HT"])
    for data in (admin.request("orders"),admin.request("order",id=normal)):
        assert all(key not in str(data) for key in [material,po,"ZR-HT","Цирконий для фрезеровки","Учебный поставщик"])
    print("PASS per-tooth gap, no ETA from draft, admin sees timing only, clinic has no stock data",flush=True)
    return users,dict(normal=normal,urgent=urgent,material=material,po=po,line=line["id"],day=today.isoformat(),
        date=expected.strftime("%d.%m.%Y"),due=due.strftime("%d.%m.%Y"))


def receive(users,f,phase):
    owner=users["email"]
    qty="2.5" if phase=="part" else "0.5"
    owner.request("purchase-check",dict(id=f["po"],checked=True,quantities={f["line"]:qty},
        waybill_number="Т-"+phase,waybill_date=f["day"]))
    assert not any(t.get("supply_gaps") for t in owner.request("order",id=f["urgent"])["team"])
    gaps=[s for t in owner.request("order",id=f["normal"])["team"] for s in t.get("supply_gaps",[])]
    if phase=="part":
        assert len(gaps)==1 and gaps[0]["missing"]==500 and gaps[0]["expected_on"] is None
    else:
        assert not gaps and not owner.request("orders",status="attention")["count"]
        task=next(t for t in users["technician"].request("production-queue",order=f["normal"]) if t["item_teeth"]=="12")
        users["technician"].request("production-start",dict(order_id=f["normal"],id=task["id"]))


def run(pw,peer,folder):
    from isolated_browser_client import button,check,expect,read_peer,session
    f,visit,_,errors,browser=session(pw,peer)
    def deliver(phase):
        print(json.dumps({"simulation":phase}),file=peer.stdin,flush=True)
        assert read_peer(peer)["ready"]
    def row(page):
        return page.get_by_role("row").filter(has_text="Две коронки")
    try:
        admin=visit("administrator","orders")
        print("UI",admin.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        notice=row(admin).get_by_text("Ожидает материал · Ждём "+f["date"]+" · позже срока "+f["due"],exact=True)
        expect(notice.locator("..")).to_contain_text("Фрезеровка · 12")
        expect(notice.locator("..")).not_to_contain_text("Фрезеровка · 11")
        expect(row(admin)).not_to_contain_text("Цирконий для фрезеровки")
        expect(row(admin).get_by_role("link",name="Проверить материалы")).to_have_count(0)
        check(admin,admin.get_by_role("region",name="Реестр заказов"),folder,"office","supply")
        p=visit("email","orders?status=attention")
        row(p).get_by_role("link",name="Проверить материалы").click()
        panel=p.get_by_role("region",name="Резерв по заданиям")
        expect(panel).to_be_visible()
        expect(p.get_by_role("combobox",name="Действие")).to_have_count(0)
        short=panel.get_by_role("listitem").filter(has_text="Не хватает")
        expect(short).to_have_count(1)
        expect(short).to_contain_text("12 · Фрезеровка")
        expect(short).to_contain_text("Не хватает 1 г")
        expect(short).to_contain_text("позже срока "+f["due"])
        expect(short.locator('a[href="#/purchases/'+f["po"]+'"]')).to_contain_text("1 г")
        expect(short.locator('a[href="#/stock/'+f["material"]+'"]')).to_contain_text("ZR-HT")
        check(p,panel,folder,"owner","supply")
        button(short,"Проверить замену").click()
        expect(p.get_by_role("dialog",name="План материала")).to_contain_text("12")
        p.keyboard.press("Escape")
        deliver("part")
        p.reload()
        expect(short).to_contain_text("Не хватает 0,5 г")
        expect(short).to_contain_text("Дата поставки не подтверждена")
        expect(short.get_by_role("link",name="Проверить закупки")).to_be_visible()
        check(p,panel,folder,"part","supply")
        deliver("rest")
        p.reload()
        expect(panel.get_by_text("Весь объём в резерве",exact=True)).to_have_count(2)
        expect(short).to_have_count(0)
        check(p,panel,folder,"ready","supply")
        admin.reload()
        expect(row(admin)).to_contain_text("В работе · Фрезеровка · 12")
        expect(row(admin)).not_to_contain_text("Ожидает материал")
        assert not errors,errors
        print("PASS urgent order first, 0.5 g left, previous date gone, last receipt clears warning, technician started",flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
